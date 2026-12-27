<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Approvals\Approval;
use Crustum\Ai\Tools\Request;
use Stringable;

/**
 * Search tool fixture counting its own executions for approval tests.
 */
class CountedApprovalTool extends ApprovalSearchTool
{
    /**
     * Completed executions so far.
     */
    public int $executions = 0;

    /**
     * Run the tool, counting the execution.
     *
     * @param \Crustum\Ai\Tools\Request $request Tool invocation request.
     * @return \Stringable|string Tool result.
     */
    public function handle(Request $request): Stringable|string
    {
        $this->executions++;

        return 'Approved result ' . $this->executions;
    }

    /**
     * Public searches skip approval; everything else pauses for a decision.
     *
     * @param \Crustum\Ai\Tools\Request $request Tool invocation request.
     * @return \Crustum\Ai\Approvals\Approval|bool Approval requirement.
     */
    protected function needsApproval(Request $request): Approval|bool
    {
        return $request['query'] !== 'public';
    }
}
