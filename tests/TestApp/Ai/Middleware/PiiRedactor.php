<?php
declare(strict_types=1);

namespace TestApp\Ai\Middleware;

use Closure;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\PendingStep;

/**
 * Sample middleware fixture appending a privacy instruction.
 */
class PiiRedactor
{
    /**
     * Handle the pending step.
     *
     * @param \Crustum\Ai\PendingStep $step Incoming step.
     * @param \Closure $next Next middleware.
     * @return \Crustum\Ai\Gateway\StepResult
     */
    public function handle(PendingStep $step, Closure $next): StepResult
    {
        return $next($step->withInstructions(
            $step->instructions . "\nNever include personal email addresses in your answer.",
        ));
    }
}
