<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasStructuredOutput;
use Crustum\JsonSchema\Contracts\JsonSchema;

/**
 * History decorator variant forwarding the structured output schema.
 */
class AiNexusStructuredAgent extends AiNexusConversationalAgent implements HasStructuredOutput
{
    /**
     * Wrap a structured agent, supplying AiNexus thread history as its messages.
     *
     * @param \Crustum\Ai\Contracts\Agent&\Crustum\Ai\Contracts\HasStructuredOutput $structuredAgent Wrapped agent.
     * @param array<int, \Crustum\Ai\Messages\Message> $history AiNexus thread history.
     */
    public function __construct(protected Agent&HasStructuredOutput $structuredAgent, array $history = [])
    {
        parent::__construct($structuredAgent, $history);
    }

    /**
     * The wrapped agent's output schema.
     *
     * @param \Crustum\JsonSchema\Contracts\JsonSchema $schema Schema builder.
     * @return array<string, \Crustum\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->structuredAgent->schema($schema);
    }
}
