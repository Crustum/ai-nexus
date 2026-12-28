<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Cake\Collection\Collection;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\Message;
use Crustum\Ai\Messages\ToolResultMessage;
use Crustum\Ai\Messages\UserMessage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;
use Crustum\AiNexus\Model\Table\AiNexusMessagesTable;
use RuntimeException;

use function Cake\Database\Expression\{in, lessThan};

/**
 * Rebuilds SDK message threads from AiNexus rows.
 */
class MessageHistory
{
    /**
     * Matches the SDK default for the newest messages of a conversation.
     */
    public const int LIMIT = 100;

    /**
     * Wire history with message rows and attachment rehydration.
     *
     * @param \Crustum\AiNexus\Model\Table\AiNexusMessagesTable $messages Messages table.
     * @param \Crustum\AiNexus\Chat\AttachmentStore $attachments Attachment rehydration.
     */
    public function __construct(
        protected AiNexusMessagesTable $messages,
        protected AttachmentStore $attachments,
    ) {
    }

    /**
     * Newest messages of the conversation, oldest first.
     *
     * @param string $conversationId Conversation id.
     * @param int $limit Newest rows to consider.
     * @return array<int, \Crustum\Ai\Messages\Message>
     */
    public function for(string $conversationId, int $limit = self::LIMIT): array
    {
        $rows = $this->messages->find()
            ->where(['conversation_id' => $conversationId, 'role' => in(['user', 'assistant'])])
            ->orderBy(['id' => 'DESC'])
            ->limit($limit)
            ->all()
            ->toList();

        $rows = array_reverse($rows);

        $history = [];

        foreach ($rows as $row) {
            foreach ($this->toMessages($row) as $message) {
                $history[] = $message;
            }
        }

        return $history;
    }

    /**
     * History for resuming a paused approval checkpoint.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $paused Paused assistant message.
     * @param bool $conversational Whether the agent keeps conversation history.
     * @return array<int, \Crustum\Ai\Messages\Message>
     */
    public function forApproval(AiNexusMessage $paused, bool $conversational): array
    {
        $conversationId = (string)$paused->get('conversation_id');
        $pausedId = (string)$paused->get('id');

        $user = $this->messages->find()
            ->where(['conversation_id' => $conversationId, 'role' => 'user', 'id' => lessThan($pausedId)])
            ->orderBy(['id' => 'DESC'])
            ->first();

        if (!$user instanceof AiNexusMessage) {
            throw new RuntimeException('Paused approval has no user message.');
        }

        $query = $this->messages->find()
            ->where(['conversation_id' => $conversationId, 'role' => in(['user', 'assistant']), 'id' => lessThan($pausedId)]);

        if (!$conversational) {
            $query->where(['id' => (string)$user->get('id')]);
        }

        $rows = $query->orderBy(['id' => 'DESC'])->limit(self::LIMIT)->all()->toList();
        $history = [];

        foreach (array_reverse($rows) as $row) {
            foreach ($this->toMessages($row) as $message) {
                $history[] = $message;
            }
        }

        $approval = is_array($paused->get('approval')) ? $paused->get('approval') : [];
        $provider = (string)($approval['provider'] ?? '');

        foreach (is_array($paused->get('steps')) ? $paused->get('steps') : [] as $step) {
            if (!is_array($step)) {
                continue;
            }

            /** @var array<int, \Crustum\Ai\Responses\Data\ToolCall> $calls */
            $calls = [];

            foreach (is_array($step['tool_calls'] ?? null) ? $step['tool_calls'] : [] as $call) {
                if (is_array($call)) {
                    $calls[] = ToolCall::fromArray($call);
                }
            }

            $history[] = new AssistantMessage(
                (string)($step['text'] ?? ''),
                new Collection($calls),
                is_array($step['replay_blocks'] ?? null) ? $step['replay_blocks'] : [],
                $provider !== '' ? $provider : null,
            );

            /** @var array<int, \Crustum\Ai\Responses\Data\ToolResult> $results */
            $results = [];

            foreach (is_array($step['tool_results'] ?? null) ? $step['tool_results'] : [] as $result) {
                if (is_array($result)) {
                    $results[] = ToolResult::fromArray($result);
                }
            }

            if ($results !== []) {
                $history[] = new ToolResultMessage(new Collection($results));
            }
        }

        return $history;
    }

    /**
     * SDK messages one stored row replays as.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $record Stored message row.
     * @return array<int, \Crustum\Ai\Messages\Message>
     */
    protected function toMessages(AiNexusMessage $record): array
    {
        if ($record->get('role') === 'user') {
            $stored = $record->get('attachments');
            $files = $this->attachments->rehydrate(is_array($stored) ? $stored : []);

            return $files === []
                ? [new Message('user', (string)($record->get('content') ?? ''))]
                : [new UserMessage((string)($record->get('content') ?? ''), $files)];
        }

        $steps = $record->get('steps');

        if (!is_array($steps) || $steps === []) {
            $content = (string)($record->get('content') ?? '');

            return $content !== '' ? [new AssistantMessage($content)] : [];
        }

        $messages = [];

        foreach ($steps as $step) {
            if (!is_array($step)) {
                continue;
            }

            $calls = $this->stepCalls($step, $record);
            $paired = $this->pairedResults($step, $calls);

            if ((string)($step['text'] ?? '') !== '' || $calls !== []) {
                $messages[] = new AssistantMessage((string)($step['text'] ?? ''), new Collection($calls));
            }

            if ($paired !== []) {
                $messages[] = new ToolResultMessage(new Collection($paired));
            }
        }

        return $messages;
    }

    /**
     * Tool calls of one step replayed as SDK values.
     *
     * @param array<array-key, mixed> $step Stored step shape.
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $record Stored message row.
     * @return array<int, \Crustum\Ai\Responses\Data\ToolCall>
     */
    protected function stepCalls(array $step, AiNexusMessage $record): array
    {
        $byId = $this->resultsById($step);
        $failed = $record->get('status') === 'failed' || ($step['finish_reason'] ?? null) === 'error';
        $calls = [];

        foreach (is_array($step['tool_calls'] ?? null) ? $step['tool_calls'] : [] as $call) {
            if (!is_array($call)) {
                continue;
            }

            $toolCall = ToolCall::fromArray($call);

            if ($failed || isset($byId[$toolCall->id])) {
                $calls[] = $toolCall;
            }
        }

        return $calls;
    }

    /**
     * Tool results of one step keyed by call id.
     *
     * @param array<array-key, mixed> $step Stored step shape.
     * @return array<string, \Crustum\Ai\Responses\Data\ToolResult>
     */
    protected function resultsById(array $step): array
    {
        $byId = [];

        foreach (is_array($step['tool_results'] ?? null) ? $step['tool_results'] : [] as $result) {
            if (!is_array($result) || !isset($result['id'])) {
                continue;
            }

            $toolResult = ToolResult::fromArray($result);
            $byId[$toolResult->id] = $toolResult;
        }

        return $byId;
    }

    /**
     * Settled results paired with their calls, synthesizing interrupted ones.
     *
     * @param array<array-key, mixed> $step Stored step shape.
     * @param array<int, \Crustum\Ai\Responses\Data\ToolCall> $calls Replayed calls.
     * @return array<int, \Crustum\Ai\Responses\Data\ToolResult>
     */
    protected function pairedResults(array $step, array $calls): array
    {
        $byId = $this->resultsById($step);
        $paired = [];

        foreach ($calls as $toolCall) {
            $paired[] = $byId[$toolCall->id] ?? new ToolResult(
                id: $toolCall->id,
                name: $toolCall->name,
                arguments: $toolCall->arguments,
                result: 'This tool call was interrupted before a result was recorded, so it may or may not have run.',
                resultId: $toolCall->resultId,
                failed: true,
            );
        }

        return $paired;
    }
}
