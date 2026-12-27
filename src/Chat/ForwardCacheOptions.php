<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Closure;
use Crustum\Ai\Attributes\CacheInstructions;
use Crustum\Ai\Attributes\CacheToolDefinitions;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\Gateway\TextGenerationOptions;
use Crustum\Ai\PendingStep;

/**
 * Forwards cache attributes into the step options.
 *
 * Cache attributes have no method fallback in the SDK.
 */
class ForwardCacheOptions
{
    /**
     * Wire cache attribute forwarding.
     *
     * @param \Crustum\Ai\Attributes\CacheInstructions|null $instructions Cache instructions attribute.
     * @param \Crustum\Ai\Attributes\CacheToolDefinitions|null $tools Cache tool definitions attribute.
     */
    public function __construct(
        protected ?CacheInstructions $instructions,
        protected ?CacheToolDefinitions $tools,
    ) {
    }

    /**
     * Rebuild step options preserving everything except cache attributes.
     *
     * @param \Crustum\Ai\PendingStep $step Incoming step.
     * @param \Closure $next Next middleware.
     * @return \Crustum\Ai\Gateway\StepResult
     */
    public function handle(PendingStep $step, Closure $next): StepResult
    {
        $options = new TextGenerationOptions(
            maxSteps: $step->options?->maxSteps,
            maxTokens: $step->options?->maxTokens,
            temperature: $step->options?->temperature,
            agent: $step->options?->agent,
            topP: $step->options?->topP,
            toolChoice: $step->options?->toolChoice,
            cacheInstructions: $this->instructions,
            cacheToolDefinitions: $this->tools,
            providerOptions: $step->options?->providerOptions,
        );

        return $next(new PendingStep(
            number: $step->number,
            isFinalStep: $step->isFinalStep,
            provider: $step->provider,
            model: $step->model,
            instructions: $step->instructions,
            messages: $step->messages,
            tools: $step->tools,
            schema: $step->schema,
            options: $options,
            steps: $step->steps,
            usage: $step->usage,
            timeout: $step->timeout,
            invocationId: $step->invocationId,
        ));
    }
}
