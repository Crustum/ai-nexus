<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\UnprocessableContentException;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Utility\Uuid;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;
use Crustum\AiNexus\Model\Table\AiNexusConversationsTable;
use Crustum\AiNexus\Model\Table\AiNexusMessagesTable;

use function Cake\Collection\collection;
use function Cake\Database\Expression\in;

/**
 * Owns tool approval checkpoints: storing the pending set, claiming a
 * decision batch, and guarding new sends while one is unresolved.
 */
class ToolApprovals
{
    /**
     * Wire approvals with the dashboard tables.
     *
     * @param \Crustum\AiNexus\Model\Table\AiNexusConversationsTable $conversations Conversations table.
     * @param \Crustum\AiNexus\Model\Table\AiNexusMessagesTable $messages Messages table.
     */
    public function __construct(
        protected AiNexusConversationsTable $conversations,
        protected AiNexusMessagesTable $messages,
    ) {
    }

    /**
     * Checkpoint the pending approval set of a paused response.
     *
     * @param \Crustum\Ai\Responses\AgentResponse $response Paused agent response.
     * @param \Crustum\AiNexus\Chat\AiNexusRecorder $recorder Turn recorder carrying provider and model.
     * @return array<string, mixed>|null Approval checkpoint, or null when nothing is pending.
     */
    public function checkpoint(AgentResponse $response, AiNexusRecorder $recorder): ?array
    {
        if (!$response->hasPendingApprovals()) {
            return null;
        }

        return [
            'revision' => Uuid::v7(),
            'requests' => collection($response->pendingApprovals->toList())
                ->map(static fn($approval): array => $approval->toArray())
                ->toList(),
            ...$recorder->providerAndModel(),
        ];
    }

    /**
     * Claim one decision per pending call and mark the checkpoint running.
     *
     * @param string $messageId Paused assistant message id.
     * @param string $agentClass Agent class the turn runs against.
     * @param string $revision Checkpoint revision the client accepted.
     * @param array<string, string> $decisions Decision per pending call id.
     * @return \Crustum\AiNexus\Model\Entity\AiNexusMessage Claimed message row.
     */
    public function claim(string $messageId, string $agentClass, string $revision, array $decisions): AiNexusMessage
    {
        $message = $this->messages->find()->where(['id' => $messageId])->first();

        if (!$message instanceof AiNexusMessage) {
            throw new NotFoundException('Approval not found.');
        }

        return $this->messages->getConnection()->transactional(function () use ($message, $agentClass, $revision, $decisions): AiNexusMessage {
            $conversation = $this->conversations->find()->where(['id' => $message->get('conversation_id')])->first();

            if ($conversation === null || (string)$conversation->get('agent_class') !== $agentClass) {
                throw new NotFoundException('Approval not found for this agent.');
            }

            $fresh = $this->messages->find()->where(['id' => $message->get('id')])->first();

            if (!$fresh instanceof AiNexusMessage) {
                throw new NotFoundException('Approval not found.');
            }

            $approval = $fresh->get('approval');

            if ($fresh->get('approval_state') !== 'pending' || !is_array($approval) || ($approval['revision'] ?? null) !== $revision) {
                throw new ConflictException('This approval is no longer pending. Reload the conversation.');
            }

            $latest = $this->messages->find()
                ->where(['conversation_id' => $fresh->get('conversation_id')])
                ->orderBy(['id' => 'DESC'])
                ->first();

            if (!$latest instanceof AiNexusMessage || (string)$latest->get('id') !== (string)$fresh->get('id')) {
                throw new ConflictException('A newer turn has superseded this approval.');
            }

            $expected = collection(is_array($approval['requests'] ?? null) ? $approval['requests'] : [])
                ->map(static fn($request): string => (string)($request['id'] ?? ''))
                ->toList();
            $given = array_keys($decisions);
            sort($expected);
            sort($given);

            if ($expected !== $given) {
                throw new UnprocessableContentException('Provide one decision for every pending tool call.');
            }

            $this->messages->saveOrFail($fresh
                ->set('approval_state', 'running')
                ->set('approval', [...$approval, 'decisions' => $decisions]));

            return $fresh;
        });
    }

    /**
     * Refuse a new send while an approval checkpoint is unresolved.
     *
     * @param string|null $conversationId Conversation id, if the turn continues one.
     * @return void
     */
    public function assertCanSend(?string $conversationId): void
    {
        if ($conversationId === null) {
            return;
        }

        $pending = $this->messages->find()
            ->where(['conversation_id' => $conversationId, 'approval_state' => in(['pending', 'running'])])
            ->count();

        if ($pending > 0) {
            throw new ConflictException('Resolve the pending tool approvals or start a new conversation.');
        }
    }
}
