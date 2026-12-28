<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Cake\I18n\DateTime;
use Crustum\Ai\Approvals\Decision;
use Crustum\Ai\Approvals\Decisions;
use Crustum\Ai\Event\InvokingTool;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\ToolResultMessage;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\Ai\Tools\ToolNameResolver;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;
use Crustum\AiNexus\Model\Entity\AiNexusToolInvocation;
use Crustum\AiNexus\Model\Table\AiNexusMessagesTable;
use Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable;
use RuntimeException;

use function Cake\Collection\collection;

/**
 * Resumes a paused turn: reuses its tool rows and folds approved results in.
 */
class ApprovalContinuation
{
    /**
     * Approved requests still to consume, in request order.
     *
     * @var list<array<string, mixed>>
     */
    protected array $executions = [];

    /**
     * Paused tool rows keyed by model call id.
     *
     * @var array<string, \Crustum\AiNexus\Model\Entity\AiNexusToolInvocation>
     */
    protected array $observations = [];

    /**
     * Call ids still awaiting a settled result.
     *
     * @var array<string, true>
     */
    protected array $remaining = [];

    /**
     * Wire the continuation with its paused message and tables.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $message Paused assistant message.
     * @param \Crustum\AiNexus\Model\Table\AiNexusMessagesTable $messages Messages table.
     * @param \Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable $toolInvocations Tool invocations table.
     */
    public function __construct(
        public AiNexusMessage $message,
        protected AiNexusMessagesTable $messages,
        protected AiNexusToolInvocationsTable $toolInvocations,
    ) {
        $approval = is_array($message->get('approval')) ? $message->get('approval') : [];
        $requests = is_array($approval['requests'] ?? null) ? $approval['requests'] : [];
        $decisions = is_array($approval['decisions'] ?? null) ? $approval['decisions'] : [];

        foreach ($requests as $request) {
            if (!is_array($request) || !isset($request['id'])) {
                continue;
            }

            $this->remaining[(string)$request['id']] = true;

            if (($decisions[$request['id']] ?? null) === 'approve') {
                $this->executions[] = $request;
            }
        }

        $rows = $this->toolInvocations->find()
            ->where(['conversation_id' => $message->get('conversation_id'), 'status' => 'paused'])
            ->orderBy(['id' => 'ASC'])
            ->all()
            ->toList();

        foreach ($rows as $row) {
            $this->observations[(string)$row->get('tool_call_id')] = $row;
        }
    }

    /**
     * Decisions the client submitted, as the SDK expects them.
     *
     * @return \Crustum\Ai\Approvals\Decisions Approval decisions.
     */
    public function decisions(): Decisions
    {
        $approval = is_array($this->message->get('approval')) ? $this->message->get('approval') : [];
        $stored = is_array($approval['decisions'] ?? null) ? $approval['decisions'] : [];
        $mapped = [];

        foreach ($stored as $id => $decision) {
            $mapped[(string)$id] = $decision === 'approve'
                ? Decision::approve()
                : Decision::reject('The user declined this action.');
        }

        return Decisions::from($mapped);
    }

    /**
     * Reuse the paused row for the next approved tool execution.
     *
     * @param \Crustum\Ai\Event\InvokingTool $event Tool invocation event.
     * @return \Crustum\AiNexus\Model\Entity\AiNexusToolInvocation|null Paused row, or null for fresh calls.
     */
    public function invoking(InvokingTool $event): ?AiNexusToolInvocation
    {
        if ($this->remaining === [] || $this->executions === []) {
            return null;
        }

        $request = array_shift($this->executions);

        if (
            ($request['tool'] ?? null) !== ToolNameResolver::resolve($event->tool)
            || ($request['arguments'] ?? null) !== $event->arguments
        ) {
            throw new RuntimeException('The pending tool changed. Start a new conversation.');
        }

        return $this->observations[(string)($request['id'] ?? '')] ?? null;
    }

    /**
     * Fold already executed approval results into the paused turn.
     *
     * @param array<int, \Crustum\Ai\Messages\Message> $messages Step messages.
     */
    public function captureMessages(array $messages): void
    {
        foreach (array_reverse($messages) as $message) {
            if ($message instanceof AssistantMessage) {
                break;
            }

            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    $this->capture($result);
                }
            }
        }
    }

    /**
     * Mark every still-paused row as errored after a failed continuation.
     *
     * @return void
     */
    public function fail(): void
    {
        foreach ($this->observations as $row) {
            $fresh = $this->toolInvocations->find()->where(['id' => $row->get('id')])->first();

            if ($fresh instanceof AiNexusToolInvocation && $fresh->get('status') === 'paused') {
                $this->toolInvocations->saveOrFail($fresh
                    ->set('status', 'error')
                    ->set('error', 'The approval continuation stopped before this tool ran.')
                    ->set('finished_at', DateTime::now()));
            }
        }
    }

    /**
     * Fold one settled tool result into the paused turn.
     *
     * @param \Crustum\Ai\Responses\Data\ToolResult $result Settled tool result.
     * @return void
     */
    public function capture(ToolResult $result): void
    {
        if (!isset($this->remaining[$result->id])) {
            return;
        }

        $steps = is_array($this->message->get('steps')) ? $this->message->get('steps') : [];
        $index = array_key_last($steps);

        if ($index !== null && is_array($steps[$index] ?? null)) {
            $results = collection(is_array($steps[$index]['tool_results'] ?? null) ? $steps[$index]['tool_results'] : [])
                ->indexBy('id')
                ->toArray();
            $results[$result->id] = $result->toArray();
            $steps[$index]['tool_results'] = array_values($results);
            $this->message->set('steps', $steps);
            $this->messages->saveOrFail($this->message);
        }

        $this->toolInvocations->saveOrFail($this->observations[$result->id]
            ->set('result', $result->result)
            ->set('status', $result->denied ? 'denied' : ($result->successful() ? 'success' : 'error'))
            ->set('error', $result->error())
            ->set('finished_at', DateTime::now()));

        unset($this->remaining[$result->id]);
    }
}
