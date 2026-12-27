<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Contracts\HasStructuredOutput;
use Crustum\JsonSchema\Contracts\JsonSchema;

/**
 * Step-sequence fixture with a structured-output schema.
 */
class StructuredStepSequenceAgent extends StepSequenceAgent implements HasStructuredOutput
{
    /**
     * @param \Crustum\JsonSchema\Contracts\JsonSchema $schema Schema builder.
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['answer' => $schema->string()->required()];
    }
}
