<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Attributes\MaxSteps;
use Crustum\Ai\Contracts\HasMiddleware;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\PendingStep;
use TestApp\Ai\Agents\SupportAgent;

/**
 * Agent fixture replaying canned step responses.
 */
#[MaxSteps(6)]
class StepSequenceAgent extends SupportAgent implements HasMiddleware
{
    /**
     * Canned step responses (list of StepResponse or StepResult).
     *
     * @param array $steps Canned step responses.
     */
    public function __construct(public array $steps)
    {
    }

    /**
     * Middleware returning one canned step per step number.
     *
     * @return array<int, mixed>
     */
    public function middleware(): array
    {
        return [fn(PendingStep $step): StepResponse|StepResult => $this->steps[$step->number] ?? StepResult::stop()];
    }
}
