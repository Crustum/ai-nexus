<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Contracts\HasMiddleware;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\PendingStep;
use Generator;
use TestApp\Ai\Agents\SupportAgent;

/**
 * Agent fixture replaying canned stream events.
 */
class StreamSequenceAgent extends SupportAgent implements HasMiddleware
{
    /**
     * @param list<\Crustum\Ai\Streaming\Event\StreamEvent> $events Canned stream events.
     * @param \Crustum\Ai\Gateway\StepResponse|null $response Terminal step response.
     */
    public function __construct(public array $events, public ?StepResponse $response = null)
    {
    }

    /**
     * Middleware yielding one canned event sequence per step.
     *
     * @return array<int, mixed>
     */
    public function middleware(): array
    {
        return [fn(PendingStep $step): StepResult => new StepResult($this->events($step))];
    }

    /**
     * Yield canned events with the step invocation id.
     *
     * @param \Crustum\Ai\PendingStep $step Current step.
     * @return \Generator<int, \Crustum\Ai\Streaming\Event\StreamEvent, mixed, \Crustum\Ai\Gateway\StepResponse|null>
     */
    protected function events(PendingStep $step): Generator
    {
        foreach ($this->events as $event) {
            yield $event->withInvocationId($step->invocationId);
        }

        return $this->response;
    }
}
