<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Closure;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Event\AgentFailed;
use Crustum\Ai\Event\AgentFailedOver;
use Crustum\Ai\Event\InvokingTool;
use Crustum\Ai\Event\PromptingAgent;
use Crustum\Ai\Event\StartingStep;
use Crustum\Ai\Event\StepCompleted;
use Crustum\Ai\Event\ToolFailed;
use Crustum\Ai\Event\ToolInvoked;
use Crustum\Ai\Prompts\AgentPrompt;
use Crustum\Ai\Responses\AgentResponse;

/**
 * Scopes SDK event recording to the turn currently being invoked.
 *
 * The SDK dispatches globally; this scope filters to the target agent and its
 * invocation id so nested sub-agent runs do not pollute the parent turn.
 */
class RecordingScope
{
    /**
     * Current turn target.
     */
    protected ?Agent $target = null;

    /**
     * Current turn recorder.
     */
    protected ?AiNexusRecorder $recorder = null;

    /**
     * Current turn emitter.
     */
    protected ?StreamEmitter $emitter = null;

    /**
     * Current turn prompt.
     */
    protected ?AgentPrompt $prompt = null;

    /**
     * Run a turn with recording scoped to the given target.
     *
     * @param \Crustum\Ai\Contracts\Agent $target Agent being invoked.
     * @param \Crustum\AiNexus\Chat\AiNexusRecorder $recorder Turn recorder.
     * @param \Crustum\AiNexus\Chat\StreamEmitter $emitter Turn emitter.
     * @param \Closure $run Turn closure returning the agent response.
     * @return \Crustum\Ai\Responses\AgentResponse
     */
    public function during(Agent $target, AiNexusRecorder $recorder, StreamEmitter $emitter, Closure $run): mixed
    {
        $previous = [$this->target, $this->recorder, $this->emitter, $this->prompt];
        [$this->target, $this->recorder, $this->emitter, $this->prompt] = [$target, $recorder, $emitter, null];

        try {
            return $run();
        } finally {
            [$this->target, $this->recorder, $this->emitter, $this->prompt] = $previous;
        }
    }

    /**
     * Handle one SDK event for the scoped turn.
     *
     * `StreamingAgent` extends `PromptingAgent`: the stream path announces
     * itself through the subclass, so it shares the prompt branch.
     *
     * @param \Crustum\Ai\Event\PromptingAgent|\Crustum\Ai\Event\StartingStep|\Crustum\Ai\Event\StepCompleted|\Crustum\Ai\Event\InvokingTool|\Crustum\Ai\Event\ToolInvoked|\Crustum\Ai\Event\ToolFailed|\Crustum\Ai\Event\AgentFailed|\Crustum\Ai\Event\AgentFailedOver $event SDK event.
     * @return void
     */
    public function handle(
        PromptingAgent|StartingStep|StepCompleted|InvokingTool|ToolInvoked|ToolFailed|AgentFailed|AgentFailedOver $event,
    ): void {
        if (!$this->recorder instanceof AiNexusRecorder || !$this->emitter instanceof StreamEmitter) {
            return;
        }

        if ($event instanceof PromptingAgent) {
            if ($event->prompt->agent !== $this->target || $event->prompt->parentInvocationId !== null) {
                return;
            }

            $this->prompt = $event->prompt;
            $this->recorder->begin($event->invocationId, $event->prompt->provider()->name(), $event->prompt->model);
            $this->emitter->provider($event->prompt->provider()->name());

            return;
        }

        if ($event->invocationId !== $this->recorder->invocationId) {
            return;
        }

        match (true) {
            $event instanceof StartingStep => $this->recorder->startingStep($event),
            $event instanceof StepCompleted => $this->recorder->stepCompleted($event),
            $event instanceof InvokingTool => $this->recorder->toolInvoking($event),
            $event instanceof ToolInvoked => $this->recorder->toolInvoked($event),
            $event instanceof ToolFailed => $this->recorder->toolFailed($event),
            $event instanceof AgentFailed => $this->recorder->failedAttempt($event),
            $event instanceof AgentFailedOver => $this->failover($event),
        };
    }

    /**
     * Capture completed results before the next attempt replaces the context.
     *
     * @param \Crustum\Ai\Event\AgentFailedOver $event Failover event.
     * @return void
     */
    protected function failover(AgentFailedOver $event): void
    {
        $response = $this->prompt?->runContext()?->recordedResponse();

        if ($response instanceof AgentResponse) {
            $this->recorder?->capture($response);
        }

        $message = sprintf(
            'Failed over from %s (%s): %s',
            $event->provider->name(),
            $event->model,
            $event->exception->getMessage(),
        );
        $data = ['provider' => $event->provider->name(), 'model' => $event->model];
        $this->recorder?->notice($message, $data);
        $this->emitter?->notice($message, $data);
    }
}
