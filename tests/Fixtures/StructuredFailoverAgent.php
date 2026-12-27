<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Closure;
use Crustum\Ai\Attributes\MaxSteps;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Contracts\Providers\TextProvider;
use Crustum\Ai\Exception\RateLimitedException;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\StructuredTextResponse;
use TestApp\Ai\Agents\ExtractorAgent;
use TestApp\Ai\Tools\SearchProductsTool;

/**
 * Structured agent fixture failing over across providers.
 */
#[MaxSteps(3)]
class StructuredFailoverAgent extends ExtractorAgent implements HasTools
{
    /**
     * Failover provider map.
     *
     * @return array<string, string>
     */
    public function provider(): array
    {
        return ['openai' => 'primary', 'anthropic' => 'fallback'];
    }

    /**
     * Tools exposed to the model.
     *
     * @return iterable
     */
    public function tools(): iterable
    {
        return [new SearchProductsTool()];
    }

    /**
     * Canned gateway responder: tool call first, then failover, then structured answer.
     *
     * @return \Closure
     */
    public static function responses(): Closure
    {
        $calls = [];

        return function (
            string $prompt,
            mixed $attachments,
            TextProvider $provider,
            string $model,
        ) use (&$calls): ToolCall|StructuredTextResponse {
            $name = $provider->name();
            $calls[$name] = ($calls[$name] ?? 0) + 1;

            if ($calls[$name] === 1) {
                return new ToolCall('search', 'SearchProductsTool', ['query' => 'hoodie']);
            }

            if ($name === 'openai') {
                throw RateLimitedException::forProvider('openai');
            }

            return new StructuredTextResponse(
                ['name' => 'Ada'],
                '{"name":"Ada"}',
                new TextUsage(20, 4),
                new Meta($name, $model),
            );
        };
    }
}
