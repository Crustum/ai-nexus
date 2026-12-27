<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Closure;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\PendingStep;

/**
 * Folds already executed approval results in before later middleware runs.
 */
class RecordApprovalResults
{
    /**
     * Wire the middleware with its continuation.
     *
     * @param \Crustum\AiNexus\Chat\ApprovalContinuation $continuation Paused turn continuation.
     */
    public function __construct(protected ApprovalContinuation $continuation)
    {
    }

    /**
     * Capture approval results, then run the remaining middleware stack.
     *
     * @param \Crustum\Ai\PendingStep $step Pending step.
     * @param \Closure $next Next middleware.
     * @return \Crustum\Ai\Gateway\StepResult Step result.
     */
    public function handle(PendingStep $step, Closure $next): StepResult
    {
        $this->continuation->captureMessages($step->messages);

        return $next($step);
    }
}
