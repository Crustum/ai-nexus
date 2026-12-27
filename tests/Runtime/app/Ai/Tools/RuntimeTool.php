<?php
declare(strict_types=1);

namespace App\Ai\Tools;

use Crustum\Ai\Contracts\Approvable;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Tools\Request;
use Crustum\Ai\Trait\InteractsWithApprovalsTrait;
use Crustum\JsonSchema\Contracts\JsonSchema;
use Stringable;

/**
 * Deterministic slow runtime fixture.
 */
class RuntimeTool implements Approvable, Tool
{
    use InteractsWithApprovalsTrait;

    /**
     * Describe the tool purpose.
     *
     * @return \Stringable Tool description.
     */
    public function description(): Stringable|string
    {
        return 'Deterministic slow runtime fixture.';
    }

    /**
     * Define the tool input schema.
     *
     * @param \Crustum\JsonSchema\Contracts\JsonSchema $schema Schema factory.
     * @return array<string, \Crustum\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['marker' => $schema->string()->required()];
    }

    /**
     * Run the tool, waiting long enough to separate stream timings.
     *
     * @param \Crustum\Ai\Tools\Request $request Tool invocation request.
     * @return \Stringable Deterministic tool result.
     */
    public function handle(Request $request): Stringable|string
    {
        usleep(2000000);

        return 'tool-result:' . $request['marker'];
    }
}
