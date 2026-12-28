<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Cake\Core\Configure;
use Cake\Routing\Router;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;
use Crustum\AiNexus\Model\Entity\AiNexusToolInvocation;
use Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable;
use DateTimeInterface;

use function Cake\Collection\collection;

/**
 * Client projection shared by thread reload and stream completion.
 */
class ConversationPresenter
{
    /**
     * Wire the presenter with tool invocation rows and the step inspector.
     *
     * @param \Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable $toolInvocations Tool invocations table.
     * @param \Crustum\AiNexus\Chat\StepPresenter $steps Step inspector projection.
     */
    public function __construct(
        protected AiNexusToolInvocationsTable $toolInvocations,
        protected StepPresenter $steps,
    ) {
    }

    /**
     * Full turn projection for stream completion.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $message Assistant message row.
     * @return array<string, mixed>
     */
    public function turn(AiNexusMessage $message): array
    {
        $tools = $this->toolsFor($message);

        return [
            'message' => $this->message($message, $tools),
            'tool_invocations' => $tools,
        ];
    }

    /**
     * Single message projection.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $message Message row.
     * @param list<array<string, mixed>> $tools Projected invocation rows for the message.
     * @return array<string, mixed>
     */
    public function message(AiNexusMessage $message, array $tools = []): array
    {
        $approval = is_array($message->get('approval')) ? $message->get('approval') : null;
        $storedMeta = $message->get('meta');
        $storedMeta = $storedMeta instanceof Meta ? $storedMeta->toArray() : $storedMeta;

        $meta = is_array($storedMeta) ? $storedMeta : [];
        $sources = CitationSources::forMessage($message);

        return [
            'id' => $message->get('id'),
            'sources' => $sources,
            'step_details' => $this->steps->forMessage($message, $tools),
            'role' => $message->get('role'),
            'status' => $message->get('status') ?? 'completed',
            'finish_reason' => CompletionReason::forMessage($message)?->value,
            'approval' => $approval === null ? null : [
                'state' => $message->get('approval_state'),
                'revision' => $approval['revision'] ?? null,
                'requests' => $approval['requests'] ?? [],
            ],
            'parts' => $this->parts($message),
            'content' => $message->get('content'),
            'attachments' => $this->attachments($message),
            'usage' => $message->get('usage') ?: null,
            'duration_ms' => $message->get('duration_ms'),
            'meta' => $message->get('meta') ? [...$meta, 'citations' => $sources] : null,
            'metadata' => $message->get('metadata') ?: null,
            'created_at' => $this->isoDate($message->get('created_at')),
        ];
    }

    /**
     * Single tool invocation projection.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusToolInvocation $invocation Tool invocation row.
     * @return array<string, mixed>
     */
    public function tool(AiNexusToolInvocation $invocation): array
    {
        return [
            'id' => $invocation->get('id'),
            'message_id' => $invocation->get('message_id'),
            'tool_call_id' => $invocation->get('tool_call_id'),
            'provider' => $invocation->get('provider'),
            'type' => $invocation->get('type'),
            'name' => $invocation->get('name'),
            'arguments' => $invocation->get('arguments'),
            'result' => $invocation->get('result'),
            'status' => $invocation->get('status'),
            'provider_status' => $invocation->get('provider_status'),
            'error' => $invocation->get('error'),
            'duration_ms' => $invocation->get('duration_ms'),
            'started_at' => $this->isoDate($invocation->get('started_at')),
            'finished_at' => $this->isoDate($invocation->get('finished_at')),
        ];
    }

    /**
     * Ordered display transcript for the given message.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $message Message row.
     * @return list<array<string, mixed>>
     */
    protected function parts(AiNexusMessage $message): array
    {
        $parts = $message->get('parts');

        if (!is_array($parts)) {
            return [];
        }

        $mapped = [];

        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }

            $mapped[] = match ($part['type'] ?? null) {
                'text', 'reasoning' => [
                    'id' => $part['id'],
                    'type' => $part['type'],
                    'text' => $part['text'],
                ],
                'tool' => [
                    'id' => $part['id'],
                    'type' => 'tool',
                    'tool_invocation_id' => $part['tool_invocation_id'],
                ],
                'notice' => ['id' => $part['id'], 'type' => 'notice', 'message' => $part['message']],
                default => null,
            };
        }

        return array_values(array_filter($mapped));
    }

    /**
     * Message attachments as things the browser can fetch.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $message Message row.
     * @return array<int, array<string, mixed>>
     */
    protected function attachments(AiNexusMessage $message): array
    {
        $base = rtrim((string)Configure::read('AiNexus.ui.path', 'ai_nexus'), '/');

        $stored = $message->get('attachments');

        if (!is_array($stored)) {
            return [];
        }

        return collection(array_values($stored))
            ->map(function (mixed $attachment, int $index) use ($message, $base): ?array {
                if (!is_array($attachment)) {
                    return null;
                }

                return [
                    'type' => $attachment['type'] ?? 'stored-document',
                    'name' => $attachment['name'] ?? 'attachment',
                    'url' => Router::url("/{$base}/api/attachments/{$message->get('id')}/{$index}"),
                ];
            })
            ->filter()
            ->toList();
    }

    /**
     * Tool invocations for the given message ordered by id.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $message Message row.
     * @return list<array<string, mixed>>
     */
    protected function toolsFor(AiNexusMessage $message): array
    {
        $rows = $this->toolInvocations->find()
            ->where(['message_id' => $message->get('id')])
            ->orderBy(['id' => 'ASC'])
            ->all()
            ->toList();

        $payload = [];

        foreach ($rows as $row) {
            $payload[] = $this->tool($row);
        }

        return $payload;
    }

    /**
     * ISO-8601 date rendering.
     *
     * @param mixed $value Date value.
     * @return ?string
     */
    protected function isoDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        return null;
    }
}
