<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Discovery;

use Crustum\Ai\Contracts\HasSkills;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Tools\LoadSkill;

/**
 * Resolves the full tool list for an agent including skill loaders.
 *
 * Agents exposing skills gain a merged loader entry through the SDK helper.
 */
class AgentTools
{
    /**
     * Collect user tools plus the merged skill loader when skills exist.
     *
     * @param object $agent Agent under inspection.
     * @return array<int, mixed>
     */
    public function for(object $agent): array
    {
        $tools = $agent instanceof HasTools ? [...$agent->tools()] : [];

        return $agent instanceof HasSkills ? LoadSkill::mergeInto($tools, $agent) : $tools;
    }
}
