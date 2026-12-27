<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Cake\I18n\DateTime;
use Cake\Utility\Text;
use Crustum\Ai\Exception\StreamErrorException;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Step;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\Ai\Utility\Uuid;
use Crustum\AiNexus\Model\Entity\AiNexusConversation;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;
use Crustum\AiNexus\Model\Table\AiNexusConversationsTable;
use Crustum\AiNexus\Model\Table\AiNexusMessagesTable;
use Throwable;

/**
 * Owns every write a chat turn makes.
 *
 * The user row is written before the agent is invoked, so a crash mid-stream
 * still leaves a readable thread rather than a question that vanished.
 */
class ConversationWriter
{
    /**
     * Longest a derived conversation title may be.
     */
    protected const int TITLE_LENGTH = 80;

    /**
     * Wire the writer with the tables chat turns persist to.
     *
     * @param \Crustum\AiNexus\Model\Table\AiNexusConversationsTable $conversations Conversations table.
     * @param \Crustum\AiNexus\Model\Table\AiNexusMessagesTable $messages Messages table.
     */
    public function __construct(
        protected AiNexusConversationsTable $conversations,
        protected AiNexusMessagesTable $messages,
        protected ?ToolApprovals $approvals = null,
    ) {
    }

    /**
     * Find the conversation for this turn, creating one when needed.
     *
     * @param ?string $conversationId Conversation id, if the turn continues one.
     * @param string $agentClass Agent class the turn runs against.
     * @param string $firstMessage The turn's message, used to title a new thread.
     * @return \Crustum\AiNexus\Model\Entity\AiNexusConversation
     */
    public function conversation(
        ?string $conversationId,
        string $agentClass,
        string $firstMessage,
    ): AiNexusConversation {
        if ($conversationId !== null) {
            $existing = $this->conversations->find()
                ->where(['id' => $conversationId])
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        $conversation = $this->conversations->newEntity([
            'agent_class' => $agentClass,
            'title' => Text::truncate($firstMessage, self::TITLE_LENGTH, ['ellipsis' => '...', 'exact' => true]),
        ]);
        $conversation->set('id', Uuid::v7());

        return $this->conversations->saveOrFail($conversation);
    }

    /**
     * Store the message the developer just sent.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusConversation $conversation Conversation the turn belongs to.
     * @param string $content Message text.
     * @param array<int, array<string, mixed>> $attachments SDK file serializations.
     * @return \Crustum\AiNexus\Model\Entity\AiNexusMessage
     */
    public function storeUserMessage(
        AiNexusConversation $conversation,
        string $content,
        array $attachments = [],
    ): AiNexusMessage {
        $this->approvals?->assertCanSend((string)$conversation->get('id'));

        $paused = $this->messages->find()
            ->where(['conversation_id' => $conversation->get('id'), 'role' => 'assistant', 'status' => 'paused'])
            ->all()
            ->toList();

        foreach ($paused as $row) {
            $steps = $row->get('steps');
            $stripped = [];

            foreach (is_array($steps) ? $steps : [] as $step) {
                $stripped[] = is_array($step) ? [...$step, 'replay_blocks' => []] : $step;
            }

            $row->set('steps', $stripped);
            $this->messages->saveOrFail($row);
        }

        return $this->store($conversation, 'user', content: $content, attachments: $attachments);
    }

    /**
     * Store an assistant turn, including useful output from a failed run.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusConversation $conversation Conversation the turn belongs to.
     * @param \Crustum\Ai\Responses\AgentResponse $response Completed turn.
     * @param int $durationMs Wall time the turn took.
     * @param array<int, mixed> $parts Ordered display transcript.
     * @param string $status Turn status.
     * @param ?array<string, mixed> $structured Parsed structured payload, if any.
     * @param ?array<string, mixed> $approval Approval checkpoint, if the turn paused.
     * @param ?\Crustum\AiNexus\Model\Entity\AiNexusMessage $existing Paused message to resume.
     * @param ?\Crustum\Ai\Responses\Data\FinishReason $finishReason Terminal reason to persist.
     * @param array<int, mixed> $stepObservations Inspector observations for the new steps.
     * @return \Crustum\AiNexus\Model\Entity\AiNexusMessage
     */
    public function storeAssistantMessage(
        AiNexusConversation $conversation,
        AgentResponse $response,
        int $durationMs,
        array $parts = [],
        string $status = 'completed',
        ?array $structured = null,
        ?array $approval = null,
        ?AiNexusMessage $existing = null,
        ?FinishReason $finishReason = null,
        array $stepObservations = [],
    ): AiNexusMessage {
        $existingUsage = is_array($existing?->get('usage')) ? $existing->get('usage') : [];
        $hasUsage = $existingUsage !== [] || $status !== 'failed' || $response->steps->some(
            static fn(Step $step): bool => $step->finishReason !== FinishReason::Unknown,
        );

        $usage = TextUsage::fromArray($existingUsage)->add($response->usage);

        $mergedSteps = [
            ...(is_array($existing?->get('steps')) ? $existing->get('steps') : []),
            ...$response->steps->map(static fn(Step $step): array => $step->toArray())->toList(),
        ];

        $storedSteps = array_map(static function (array $step) use ($status): array {
            $decoded = json_decode((string)json_encode($step), true);
            $plain = is_array($decoded) ? $decoded : $step;

            return [...$plain, 'replay_blocks' => $status === 'paused' ? ($plain['replay_blocks'] ?? []) : []];
        }, $mergedSteps);

        $existingContent = is_string($existing?->get('content')) ? $existing->get('content') : null;
        $existingReasoning = is_array($existing?->get('meta')) ? ($existing->get('meta')['reasoning'] ?? null) : null;

        $contentParts = array_filter([$existingContent, $response->text], static fn(?string $text): bool => $text !== null && $text !== '');

        $reasoningParts = array_filter(
            [is_string($existingReasoning) ? $existingReasoning : null, $response->reasoning !== '' ? $response->reasoning : null],
        );

        $existingDuration = is_int($existing?->get('duration_ms')) ? $existing->get('duration_ms') : 0;

        $existingObservations = is_array($existing?->get('step_observations'))
            ? $existing->get('step_observations')
            : array_fill(0, count(is_array($existing?->get('steps')) ? $existing->get('steps') : []), []);

        return $this->store(
            $conversation,
            'assistant',
            content: implode("\n\n", $contentParts),
            steps: $storedSteps,
            stepObservations: [...$existingObservations, ...$stepObservations],
            parts: $parts,
            status: $status,
            usage: $hasUsage ? $usage->toArray() : [],
            inputTokens: $hasUsage ? $usage->inputTokens : null,
            outputTokens: $hasUsage ? $usage->outputTokens : null,
            durationMs: $existingDuration + $durationMs,
            meta: [...array_filter([
                ...$response->meta->toArray(),
                'citations' => CitationSources::merge(
                    $existing instanceof AiNexusMessage ? CitationSources::forMessage($existing) : [],
                    $response->meta->citations,
                ),
                'reasoning' => $reasoningParts !== [] ? implode("\n\n", $reasoningParts) : null,
                'structured' => $structured,
            ], static fn(mixed $value): bool => $value !== null), 'finish_reason' => $finishReason?->value],
            approval: $approval,
            existing: $existing,
        );
    }

    /**
     * Store an error that occurred while running the agent.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusConversation $conversation Conversation the turn belongs to.
     * @param \Throwable $e Failure that ended the turn.
     * @return \Crustum\AiNexus\Model\Entity\AiNexusMessage
     */
    public function storeError(AiNexusConversation $conversation, Throwable $e): AiNexusMessage
    {
        $detail = ProviderErrorDetail::for($e);

        return $this->store($conversation, 'error', content: $e->getMessage(), status: 'failed', metadata: [
            'exception_class' => $e::class,
            'stack_trace' => $e->getTraceAsString(),
            'response_status' => $detail['status'] ?? null,
            'response_body' => $detail['body'] ?? null,
            ...($e instanceof StreamErrorException && $e->error instanceof Error ? ['stream_error' => $e->error->toArray()] : []),
        ]);
    }

    /**
     * Insert a message row and mark the conversation as active.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusConversation $conversation Conversation the turn belongs to.
     * @param string $role Message role.
     * @param ?string $content Message text.
     * @param array<int, mixed> $attachments SDK file serializations.
     * @param array<int, mixed> $steps SDK step shapes.
     * @param array<int, mixed> $stepObservations Inspector observations for the new steps.
     * @param array<int, mixed> $parts Ordered display transcript.
     * @param string $status Turn status.
     * @param array<string, mixed> $usage SDK usage shape.
     * @param ?int $inputTokens Promoted input token count.
     * @param ?int $outputTokens Promoted output token count.
     * @param ?int $durationMs Wall time the turn took.
     * @param array<string, mixed> $meta Response meta plus reasoning/structured extras.
     * @param array<string, mixed> $metadata Error detail.
     * @param ?array<string, mixed> $approval Approval checkpoint, if the turn paused.
     * @param ?\Crustum\AiNexus\Model\Entity\AiNexusMessage $existing Paused message to resume.
     * @return \Crustum\AiNexus\Model\Entity\AiNexusMessage
     */
    protected function store(
        AiNexusConversation $conversation,
        string $role,
        ?string $content = null,
        array $attachments = [],
        array $steps = [],
        array $stepObservations = [],
        array $parts = [],
        string $status = 'completed',
        array $usage = [],
        ?int $inputTokens = null,
        ?int $outputTokens = null,
        ?int $durationMs = null,
        array $meta = [],
        array $metadata = [],
        ?array $approval = null,
        ?AiNexusMessage $existing = null,
    ): AiNexusMessage {
        if ($existing instanceof AiNexusMessage) {
            $existing->set('content', $content);
            $existing->set('attachments', $attachments);
            $existing->set('steps', $steps);
            $existing->set('step_observations', $stepObservations);
            $existing->set('parts', $parts);
            $existing->set('status', $status);
            $existing->set('usage', $usage);
            $existing->set('input_tokens', $inputTokens);
            $existing->set('output_tokens', $outputTokens);
            $existing->set('duration_ms', $durationMs);
            $existing->set('meta', $meta);
            $existing->set('metadata', $metadata);
            $existing->set('approval', $approval);
            $existing->set('approval_state', $approval === null ? null : 'pending');

            $stored = $this->messages->saveOrFail($existing);
        } else {
            $message = $this->messages->newEntity([
                'conversation_id' => $conversation->get('id'),
                'role' => $role,
                'content' => $content,
                'attachments' => $attachments,
                'steps' => $steps,
                'step_observations' => $stepObservations,
                'parts' => $parts,
                'status' => $status,
                'usage' => $usage,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'duration_ms' => $durationMs,
                'meta' => $meta,
                'metadata' => $metadata,
                'approval' => $approval,
                'approval_state' => $approval === null ? null : 'pending',
            ]);
            $message->set('id', Uuid::v7());

            $stored = $this->messages->saveOrFail($message);
        }

        $conversation->set('updated_at', DateTime::now());
        $this->conversations->saveOrFail($conversation);

        return $stored;
    }
}
