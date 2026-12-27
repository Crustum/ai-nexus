<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Tools\Request;
use Crustum\JsonSchema\Contracts\JsonSchema;
use Stringable;

/**
 * Tool fixture returning a stringable result object.
 */
class StringableResultTool implements Tool
{
    /**
     * Describe the tool purpose.
     *
     * @return string
     */
    public function description(): string
    {
        return 'Return a custom stringable inventory result.';
    }

    /**
     * Run the tool returning a stringable object.
     *
     * @param \Crustum\Ai\Tools\Request $request Tool invocation request.
     * @return \Stringable
     */
    public function handle(Request $request): Stringable
    {
        return new class implements Stringable {
            /**
             * Stock count.
             */
            public string $stock = '12';

            /**
             * Render the stock line.
             *
             * @return string
             */
            public function __toString(): string
            {
                return "Hoodie stock: {$this->stock}.";
            }
        };
    }

    /**
     * Define the tool input schema.
     *
     * @param \Crustum\JsonSchema\Contracts\JsonSchema $schema Schema factory.
     * @return array<string, \Crustum\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
