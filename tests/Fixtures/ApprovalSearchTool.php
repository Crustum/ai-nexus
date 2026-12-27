<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Contracts\Approvable;
use Crustum\Ai\Trait\InteractsWithApprovalsTrait;
use TestApp\Ai\Tools\SearchProductsTool;

/**
 * Search tool fixture that supports approval requests.
 */
class ApprovalSearchTool extends SearchProductsTool implements Approvable
{
    use InteractsWithApprovalsTrait;
}
