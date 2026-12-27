<?php
declare(strict_types=1);

namespace TestApp\Ai\Agents;

use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Trait\PromptableTrait;
use Stringable;

/**
 * Agent fixture declaring provider and model as non-public methods,
 * mirroring agents whose provider/model are internal declaration helpers.
 * Discovery must skip them and fall back instead of throwing.
 */
class InternalProviderAgent implements Agent
{
    use PromptableTrait;

    /**
     * Describe the agent behavior.
     *
     * @return \Stringable|string
     */
    public function instructions(): Stringable|string
    {
        return 'Never advertised directly.';
    }

    /**
     * The configured provider name (internal helper, not metadata).
     *
     * @return string
     */
    protected function provider(): string
    {
        return 'openai';
    }

    /**
     * The configured model identifier (internal helper, not metadata).
     *
     * @return string
     */
    protected function model(): string
    {
        return 'gpt-5.6-luna';
    }
}
