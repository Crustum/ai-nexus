<?php
declare(strict_types=1);

namespace App\Ai\Agents;

use App\Ai\Tools\RuntimeTool;

/**
 * Runtime qualification agent with an approval-gated tool.
 */
class RuntimeApprovalAgent extends RuntimeAgent
{
    /**
     * Tools exposed to the model.
     *
     * @return iterable<int, \Crustum\Ai\Contracts\Tool>
     */
    public function tools(): iterable
    {
        return [(new RuntimeTool())->requireApproval('Approve the deterministic runtime tool?')];
    }
}
