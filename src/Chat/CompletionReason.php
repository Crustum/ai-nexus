<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\StreamedAgentResponse;
use Crustum\Ai\Streaming\Event\StreamEnd;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;

/**
 * Terminal model reason for one turn.
 *
 * Streaming turns report the root stream's terminal event; completed turns
 * report the last model step. Unknown strings (older rows, future reasons)
 * project as null rather than inventing a value.
 */
class CompletionReason
{
    /**
     * Terminal reason for a completed response.
     *
     * @param \Crustum\Ai\Responses\AgentResponse $response Completed response.
     * @return ?\Crustum\Ai\Responses\Data\FinishReason
     */
    public static function forResponse(AgentResponse $response): ?FinishReason
    {
        if ($response instanceof StreamedAgentResponse) {
            $end = $response->events
                ->filter(
                    static fn($event): bool => $event instanceof StreamEnd && $event->invocationId === $response->invocationId,
                )
                ->toList();

            $end = end($end);

            return $end instanceof StreamEnd ? self::parse($end->reason) : null;
        }

        return $response->steps->last()?->finishReason;
    }

    /**
     * Terminal reason for a stored message.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $message Assistant message row.
     * @return ?\Crustum\Ai\Responses\Data\FinishReason
     */
    public static function forMessage(AiNexusMessage $message): ?FinishReason
    {
        $meta = $message->get('meta');

        if (is_array($meta) && array_key_exists('finish_reason', $meta)) {
            return self::parse($meta['finish_reason']);
        }

        $steps = $message->get('steps');
        $step = is_array($steps) && $steps !== [] ? $steps[count($steps) - 1] : null;

        return self::parse(is_array($step) ? ($step['finish_reason'] ?? null) : null);
    }

    /**
     * Parse one stored reason value.
     *
     * @param mixed $reason Stored reason value.
     * @return ?\Crustum\Ai\Responses\Data\FinishReason
     */
    protected static function parse(mixed $reason): ?FinishReason
    {
        return is_string($reason) ? FinishReason::tryFrom($reason) : null;
    }
}
