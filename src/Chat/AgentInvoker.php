<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Cake\Event\EventManagerInterface;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\Conversational;
use Crustum\Ai\Contracts\HasStructuredOutput;
use Crustum\Ai\Event\AgentFailed;
use Crustum\Ai\Event\AgentFailedOver;
use Crustum\Ai\Event\InvokingTool;
use Crustum\Ai\Event\PromptingAgent;
use Crustum\Ai\Event\StartingStep;
use Crustum\Ai\Event\StepCompleted;
use Crustum\Ai\Event\StreamingAgent;
use Crustum\Ai\Event\ToolFailed;
use Crustum\Ai\Event\ToolInvoked;
use Crustum\Ai\Exception\ApprovalNotResumableException;
use Crustum\Ai\Exception\StreamErrorException;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\StreamedAgentResponse;
use Crustum\Ai\Responses\StructuredAgentResponse;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\AiNexus\Discovery\DiscoveredAgent;
use Crustum\AiNexus\Model\Entity\AiNexusConversation;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;
use Crustum\AiNexus\Model\Table\AiNexusMessagesTable;
use Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Runs one chat turn end to end: history, invocation, streaming, persistence.
 */
class AgentInvoker
{
    /**
     * Notice shown when a paused turn cannot resume.
     */
    public const string APPROVAL_NOTICE = 'Tool approval is required. Review the pending tool calls to continue.';

    /**
     * Wire one chat turn with its persistence, history, uploads, events, and agents.
     *
     * @param \Crustum\AiNexus\Chat\ConversationWriter $writer Chat turn persistence.
     * @param \Crustum\AiNexus\Chat\MessageHistory $history Thread rehydration.
     * @param \Crustum\AiNexus\Chat\AttachmentStore $attachments Upload storage.
     * @param \Crustum\AiNexus\Chat\RecordingScope $recording Turn recording scope.
     * @param \Crustum\AiNexus\Chat\ConversationPresenter $presenter Turn projection.
     * @param \Cake\Event\EventManagerInterface $events Event manager the SDK dispatches to.
     * @param \Psr\Container\ContainerInterface $container Container used to build agents.
     * @param \Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable $toolInvocations Tool invocations table.
     * @param \Crustum\AiNexus\Model\Table\AiNexusMessagesTable $messages Messages table.
     * @param ?\Crustum\AiNexus\Chat\ToolApprovals $approvals Approval checkpoints.
     */
    public function __construct(
        protected ConversationWriter $writer,
        protected MessageHistory $history,
        protected AttachmentStore $attachments,
        protected RecordingScope $recording,
        protected ConversationPresenter $presenter,
        protected EventManagerInterface $events,
        protected ContainerInterface $container,
        protected AiNexusToolInvocationsTable $toolInvocations,
        protected AiNexusMessagesTable $messages,
        protected ?ToolApprovals $approvals = null,
    ) {
    }

    /**
     * Invoke the agent and write the turn to the stream.
     *
     * @param \Crustum\AiNexus\Discovery\DiscoveredAgent $discovered Agent to run.
     * @param string $message Developer message.
     * @param ?string $conversationId Conversation id, if the turn continues one.
     * @param \Crustum\AiNexus\Chat\StreamEmitter $emitter Stream the turn is written to.
     * @param array<int, \Crustum\Ai\Files\File> $attachments SDK file objects for this turn.
     * @param ?string $model Model override, skipping the agent's own resolution.
     * @param ?\Crustum\AiNexus\Model\Entity\AiNexusMessage $resuming Paused message to resume.
     * @return void
     */
    public function handle(
        DiscoveredAgent $discovered,
        string $message,
        ?string $conversationId,
        StreamEmitter $emitter,
        array $attachments = [],
        ?string $model = null,
        ?AiNexusMessage $resuming = null,
    ): void {
        $conversation = null;
        $recorder = null;
        $assistant = null;
        $turn = null;
        $finishReason = null;
        $structuredOutput = null;
        $startedAt = hrtime(true);
        $listeners = [];
        $error = null;

        try {
            $conversation = $this->writer->conversation($conversationId, $discovered->class, $message);

            if (!$resuming instanceof AiNexusMessage) {
                $history = $this->history->for((string)$conversation->get('id'));
                $user = $this->writer->storeUserMessage(
                    $conversation,
                    $message,
                    $this->attachments->toArray($attachments),
                );
                $emitter->conversationStarted((string)$conversation->get('id'), (string)$user->get('id'));
            } else {
                $emitter->approvalResumed($resuming);
            }

            $agent = $this->container->get($discovered->class);

            if (!$agent instanceof Agent) {
                throw new RuntimeException($discovered->class . ' does not implement ' . Agent::class . '.');
            }

            $structured = $agent instanceof HasStructuredOutput;
            $conversational = !$structured && $agent instanceof Conversational;
            $history = $resuming instanceof AiNexusMessage
                ? $this->history->forApproval($resuming, $conversational)
                : ($conversational ? $history : []);
            $target = AiNexusConversationalAgent::for($agent, $history);

            if ($resuming instanceof AiNexusMessage) {
                $target->continuingApproval($continuation = new ApprovalContinuation($resuming, $this->messages, $this->toolInvocations));
            } else {
                $continuation = null;
            }

            $input = $continuation?->decisions() ?? $message;
            $resumedApproval = is_array($resuming?->get('approval')) ? $resuming->get('approval') : null;
            $provider = $resumedApproval['provider'] ?? null;
            $model = $resumedApproval['model'] ?? $model;
            $recorder = new AiNexusRecorder(
                $this->toolInvocations(),
                (string)$conversation->get('id'),
                !$structured,
                $continuation,
            );
            $this->listen($recorder, $emitter, $listeners);

            /** @var \Crustum\Ai\Responses\AgentResponse $response */
            $response = $this->recording->during(
                $target,
                $recorder,
                $emitter,
                function () use ($target, $input, $attachments, $provider, $model, $structured, $recorder, $emitter): AgentResponse {
                    if ($structured) {
                        return $target->prompt($input, $attachments, provider: $provider, model: $model);
                    }

                    $stream = $target->stream($input, $attachments, provider: $provider, model: $model);
                    $completed = null;
                    $terminalError = null;
                    $stream->then(function (StreamedAgentResponse $response) use (&$completed): void {
                        $completed = $response;
                    });

                    foreach ($stream as $event) {
                        $recorder->event($event);

                        if ($event instanceof Error) {
                            if (!$event->recoverable) {
                                $terminalError = $event;

                                continue;
                            }

                            $recorder->notice($event->message, ['recoverable' => true]);
                            $emitter->notice($event->message, ['recoverable' => true]);
                        } else {
                            $emitter->event($event);
                        }
                    }

                    if ($terminalError instanceof Error) {
                        if ($completed instanceof StreamedAgentResponse) {
                            $recorder->capture($completed);
                        }

                        throw new StreamErrorException($terminalError);
                    }

                    if (!$completed instanceof StreamedAgentResponse) {
                        throw new RuntimeException('The provider ended the stream without completing the response.');
                    }

                    return $completed;
                },
            );

            $recorder->capture($response);
            $structuredOutput = $response instanceof StructuredAgentResponse ? $response->structured : null;
            $finishReason = CompletionReason::forResponse($response);
            $status = $response->hasPendingApprovals() ? 'paused' : 'completed';

            if ($status !== 'paused') {
                if ($finishReason === FinishReason::Unknown) {
                    throw new RuntimeException($structured
                        ? 'The provider ended the response without a completion reason.'
                        : 'The provider ended the stream without a completion reason.');
                }

                if ($finishReason === FinishReason::Error) {
                    throw new RuntimeException('The SDK reported an error completion.');
                }
            }

            if ($status === 'paused') {
                $recorder->notice(static::APPROVAL_NOTICE);
                $emitter->notice(static::APPROVAL_NOTICE);
            }

            $parts = $recorder->finish($status);
            $assistant = $this->writer->storeAssistantMessage(
                $conversation,
                $recorder->snapshot(),
                $this->elapsedMs($startedAt),
                $parts,
                $status,
                $structuredOutput,
                $this->approvals?->checkpoint($response, $recorder),
                $resuming,
                $finishReason,
                $recorder->stepObservations(),
            );
            $recorder->linkToMessage((string)$assistant->get('id'));
            $turn = $this->presenter->turn($assistant);

            if ($structured) {
                $emitter->text($response->text, $response->invocationId);

                if ($response instanceof StructuredAgentResponse) {
                    $emitter->structured($response->structured);
                }
            }
        } catch (Throwable $throwable) {
            $paused = $throwable instanceof ApprovalNotResumableException;

            if ($paused) {
                $recorder?->notice(static::APPROVAL_NOTICE);
                $emitter->notice(static::APPROVAL_NOTICE);
            }

            if ($conversation instanceof AiNexusConversation) {
                if ($recorder instanceof AiNexusRecorder && !$assistant instanceof AiNexusMessage) {
                    $status = $paused ? 'paused' : 'failed';
                    $parts = $recorder->finish($status, $throwable);
                    $partial = $recorder->snapshot();

                    if ($resuming instanceof AiNexusMessage || $partial->text !== '' || $partial->reasoning !== '' || !$partial->steps->isEmpty() || !$partial->meta->citations->isEmpty() || $parts !== []) {
                        $assistant = $this->writer->storeAssistantMessage(
                            $conversation,
                            $partial,
                            $this->elapsedMs($startedAt),
                            $parts,
                            $status,
                            structured: $structuredOutput,
                            existing: $resuming,
                            finishReason: $finishReason,
                            stepObservations: $recorder->stepObservations(),
                        );
                        $recorder->linkToMessage((string)$assistant->get('id'));
                        $turn = $this->presenter->turn($assistant);
                    }
                }

                if ($resuming instanceof AiNexusMessage && !$assistant instanceof AiNexusMessage) {
                    $this->messages->saveOrFail($resuming
                        ->set('status', 'failed')
                        ->set('approval_state', null)
                        ->set('approval', null));
                }

                if (!$paused) {
                    $error = $this->writer->storeError($conversation, $throwable);
                }
            }

            if (!$paused) {
                $emitter->error($throwable, $error instanceof AiNexusMessage ? (string)$error->get('id') : '');
            }
        } finally {
            $this->detach($listeners);
        }

        $emitter->finish(
            $assistant instanceof AiNexusMessage ? (string)$assistant->get('id') : null,
            $assistant instanceof AiNexusMessage && is_array($assistant->get('usage')) ? $assistant->get('usage') : null,
            $assistant instanceof AiNexusMessage ? $assistant->get('duration_ms') : null,
            isset($error) ? 'failed' : ($assistant instanceof AiNexusMessage ? (string)($assistant->get('status') ?? 'failed') : 'failed'),
            $turn,
        );
    }

    /**
     * Register turn listeners routing SDK events into the recording scope.
     *
     * @param \Crustum\AiNexus\Chat\AiNexusRecorder $recorder Turn recorder.
     * @param \Crustum\AiNexus\Chat\StreamEmitter $emitter Turn emitter.
     * @param array<int, array{string, callable}> $listeners Registered listeners, for detachment.
     * @return void
     */
    protected function listen(AiNexusRecorder $recorder, StreamEmitter $emitter, array &$listeners): void
    {
        foreach (
            [
                PromptingAgent::class,
                StreamingAgent::class,
                StartingStep::class,
                StepCompleted::class,
                InvokingTool::class,
                ToolInvoked::class,
                ToolFailed::class,
                AgentFailed::class,
                AgentFailedOver::class,
            ] as $event
        ) {
            $listener = function (
                PromptingAgent|StartingStep|StepCompleted|InvokingTool|ToolInvoked|ToolFailed|AgentFailed|AgentFailedOver $dispatched,
            ): void {
                $this->recording->handle($dispatched);
            };
            $name = $event::eventName();
            $this->events->on($name, $listener);
            $listeners[] = [$name, $listener];
        }

        unset($recorder, $emitter);
    }

    /**
     * Detach per-invocation listeners.
     *
     * @param array<int, array{string, callable}> $listeners Registered listeners.
     * @return void
     */
    protected function detach(array $listeners): void
    {
        foreach ($listeners as [$name, $listener]) {
            $this->events->off($name, $listener);
        }
    }

    /**
     * Tool invocations table backing the recorder.
     *
     * @return \Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable
     */
    protected function toolInvocations(): AiNexusToolInvocationsTable
    {
        return $this->toolInvocations;
    }

    /**
     * Whole milliseconds elapsed since the given `hrtime(true)` value.
     *
     * @param float|int $startedAt `hrtime(true)` value from before the run.
     * @return int
     */
    protected function elapsedMs(float|int $startedAt): int
    {
        return (int)round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
