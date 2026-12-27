<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Cake\Collection\Collection;
use Cake\I18n\DateTime;
use Crustum\Ai\Event\AgentFailed;
use Crustum\Ai\Event\InvokingTool;
use Crustum\Ai\Event\StartingStep;
use Crustum\Ai\Event\StepCompleted;
use Crustum\Ai\Event\ToolFailed;
use Crustum\Ai\Event\ToolInvoked;
use Crustum\Ai\Exception\ApprovalNotResumableException;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\Step;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\UrlCitation;
use Crustum\Ai\Streaming\Event\Citation;
use Crustum\Ai\Streaming\Event\ProviderToolEvent;
use Crustum\Ai\Streaming\Event\ReasoningDelta;
use Crustum\Ai\Streaming\Event\StreamEvent;
use Crustum\Ai\Streaming\Event\StreamStart;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Streaming\Event\ToolCall as ToolCallEvent;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\Ai\Tools\ToolNameResolver;
use Crustum\Ai\Utility\Uuid;
use Crustum\AiNexus\Model\Entity\AiNexusToolInvocation;
use Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable;
use DateTimeInterface;
use Throwable;

/**
 * Captures the full step stream of one turn for replay and display.
 */
class AiNexusRecorder
{
    /**
     * Invocation id being recorded, once the prompt event arrives.
     */
    public ?string $invocationId = null;

    /**
     * Display sources cited so far, in first-seen order.
     *
     * @var list<array{url: string, title: ?string}>
     */
    protected array $sources = [];

    /**
     * Attempt index within the run.
     */
    protected int $attempt = -1;

    /**
     * Step index within the attempt.
     */
    protected int $step = 0;

    /**
     * Stream step index within the attempt.
     */
    protected int $streamStep = -1;

    /**
     * Provider name for the current step.
     */
    protected string $provider = '';

    /**
     * Model name for the current step.
     */
    protected string $model = '';

    /**
     * Steps per attempt.
     *
     * @var array<int, array<int, \Crustum\Ai\Responses\Data\Step>>
     */
    protected array $attempts = [];

    /**
     * Inspector observations per attempt and step.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $stepObservations = [];

    /**
     * Linked invocation ids per attempt and step group.
     *
     * @var array<string, list<string>>
     */
    protected array $stepTools = [];

    /**
     * Ordered display transcript.
     *
     * @var list<array<string, mixed>>
     */
    protected array $parts = [];

    /**
     * Model call key to call context.
     *
     * @var array<string, array{call: \Crustum\Ai\Responses\Data\ToolCall, provider: string, group: string}>
     */
    protected array $calls = [];

    /**
     * Execution id to observation row.
     *
     * @var array<string, \Crustum\AiNexus\Model\Entity\AiNexusToolInvocation>
     */
    protected array $executions = [];

    /**
     * Execution id to attempt/step group.
     *
     * @var array<string, string>
     */
    protected array $groups = [];

    /**
     * Model call key to observation id.
     *
     * @var array<string, string>
     */
    protected array $observations = [];

    /**
     * Visible text per group.
     *
     * @var array<string, string>
     */
    protected array $text = [];

    /**
     * Visible reasoning per group.
     *
     * @var array<string, string>
     */
    protected array $reasoning = [];

    /**
     * Current display block key.
     */
    protected ?string $lastBlock = null;

    /**
     * Executions already settled by a resumed approval continuation.
     *
     * @var array<string, true>
     */
    protected array $resumedExecutions = [];

    /**
     * Bind the recorder to its rows.
     *
     * @param \Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable $toolInvocations Tool invocations table.
     * @param string $conversationId Conversation the run belongs to.
     * @param bool $streaming Whether the turn streams.
     * @param ?\Crustum\AiNexus\Chat\ApprovalContinuation $continuation Paused turn continuation.
     */
    public function __construct(
        protected AiNexusToolInvocationsTable $toolInvocations,
        protected string $conversationId,
        protected bool $streaming = true,
        protected ?ApprovalContinuation $continuation = null,
    ) {
        $previous = is_array($this->continuation?->message->get('parts')) ? $this->continuation->message->get('parts') : [];

        $this->parts = array_values(array_map(
            static fn(array $part): array => ($part['type'] ?? null) === 'notice' && ($part['message'] ?? null) === AgentInvoker::APPROVAL_NOTICE
                ? [...$part, 'message' => 'Tool approval decisions submitted.']
                : $part,
            $previous,
        ));
    }

    /**
     * Begin a new attempt for the given invocation.
     *
     * @param string $invocationId Run invocation id.
     * @param string $provider Provider name.
     * @param string $model Model name.
     * @return void
     */
    public function begin(string $invocationId, string $provider, string $model): void
    {
        $this->invocationId = $invocationId;
        $this->provider = $provider;
        $this->model = $model;
        $this->attempt++;
        $this->step = 0;
        $this->streamStep = -1;
        $this->attempts[$this->attempt] = [];
        $this->lastBlock = null;
    }

    /**
     * Track the step the SDK started.
     *
     * @param \Crustum\Ai\Event\StartingStep $event Step event.
     * @return void
     */
    public function startingStep(StartingStep $event): void
    {
        $this->step = $event->stepNumber;
        $this->provider = $event->provider->name();
        $this->model = $event->model;
        $this->lastBlock = null;
    }

    /**
     * Capture the completed step response.
     *
     * @param \Crustum\Ai\Event\StepCompleted $event Step event.
     * @return void
     */
    public function stepCompleted(StepCompleted $event): void
    {
        $response = $event->response;
        $this->stepObservations[$this->attempt . ':' . $event->stepNumber] = [
            'completion' => 'completed', 'model_duration_ms' => $event->time,
            'finish_reason' => $response->finishReason->value,
            'provider' => $response->meta->provider ?? $event->provider->name(),
            'model' => $response->meta->model ?? $event->model,
        ];
        $this->sources = CitationSources::merge($this->sources, $response->meta->citations);
        $this->attempts[$this->attempt][$event->stepNumber] = new Step(
            $response->text,
            $response->toolCalls,
            [],
            $response->finishReason,
            $response->usage,
            $response->meta,
            $response->reasoning,
            $response->replayBlocks,
            $response->providerToolCalls,
        );

        if (!$this->streaming) {
            if ($response->reasoning !== '') {
                $this->delta('reasoning', 'prompt', $response->reasoning);
            }

            if ($response->text !== '') {
                $this->delta('text', 'prompt', $response->text);
            }
        }

        foreach ($response->toolCalls as $call) {
            $this->call($call);
        }
    }

    /**
     * Capture one stream event for the current invocation.
     *
     * @param \Crustum\Ai\Streaming\Event\StreamEvent $event Stream event.
     * @return void
     */
    public function event(StreamEvent $event): void
    {
        if ($event->invocationId !== $this->invocationId) {
            return;
        }

        if ($event instanceof StreamStart) {
            $this->step = ++$this->streamStep;
            $this->lastBlock = null;
        } elseif ($event instanceof Citation) {
            $this->sources = CitationSources::merge($this->sources, [$event->citation]);
        } elseif ($event instanceof TextDelta) {
            $this->delta('text', $event->messageId, $event->delta);
        } elseif ($event instanceof ReasoningDelta) {
            $this->delta('reasoning', $event->reasoningId, $event->delta);
        } elseif ($event instanceof ToolCallEvent) {
            $this->call($event->toolCall);
        } elseif ($event instanceof ToolResultEvent && !$event->preliminary) {
            $this->continuation?->capture($event->toolResult);
        } elseif ($event instanceof ProviderToolEvent) {
            $row = (new ProviderToolRecorder($this->toolInvocations, $this->conversationId))
                ->record($event, (string)$this->invocationId);
            $key = 'provider:' . $this->group() . ':' . $row->get('id');

            if (!isset($this->observations[$key])) {
                $this->observations[$key] = (string)$row->get('id');
                $this->stepTools[$this->group()][] = (string)$row->get('id');
                $this->part(['type' => 'tool', 'tool_invocation_id' => $row->get('id')]);
            }
        }
    }

    /**
     * Track one model tool call.
     *
     * @param \Crustum\Ai\Responses\Data\ToolCall $call Tool call.
     * @return void
     */
    protected function call(ToolCall $call): void
    {
        $key = $this->group() . ':' . $call->id;

        if (isset($this->calls[$key])) {
            return;
        }

        $this->calls[$key] = ['call' => $call, 'provider' => $this->provider, 'group' => $this->group()];
        $this->part(['type' => 'tool', 'call_key' => $key]);
    }

    /**
     * Append streamed text to the display transcript.
     *
     * @param string $type Block type.
     * @param string $source Block source id.
     * @param string $text Delta text.
     * @return void
     */
    protected function delta(string $type, string $source, string $text): void
    {
        if ($type === 'text') {
            $this->text[$this->group()] = ($this->text[$this->group()] ?? '') . $text;
        }

        if ($type === 'reasoning') {
            $this->reasoning[$this->group()] = ($this->reasoning[$this->group()] ?? '') . $text;
        }

        $key = $this->group() . ':' . $type . ':' . $source;

        if ($this->lastBlock === $key) {
            $last = array_key_last($this->parts);

            if ($last !== null) {
                $this->parts[$last]['text'] .= $text;
            } else {
                $this->part(['type' => $type, 'text' => $text]);
            }
        } else {
            $this->part(['type' => $type, 'text' => $text]);
        }

        $this->lastBlock = $key;
    }

    /**
     * Append one display block.
     *
     * @param array<string, mixed> $part Display block.
     * @return void
     */
    protected function part(array $part): void
    {
        $this->parts[] = ['id' => 'part-' . count($this->parts), ...$part];
        $this->lastBlock = null;
    }

    /**
     * Append one notice block.
     *
     * @param string $message Notice text.
     * @param array<string, mixed> $data Notice data.
     * @return void
     */
    public function notice(string $message, array $data = []): void
    {
        $this->part(['type' => 'notice', 'message' => $message, 'data' => $data]);
    }

    /**
     * A tool is about to run.
     *
     * @param \Crustum\Ai\Event\InvokingTool $event Tool invocation event.
     * @return void
     */
    public function toolInvoking(InvokingTool $event): void
    {
        $row = $this->continuation?->invoking($event);

        if ($row instanceof AiNexusToolInvocation) {
            $this->resumedExecutions[$event->toolInvocationId] = true;
        } else {
            $row = $this->toolInvocations->newEntity([
                'conversation_id' => $this->conversationId,
                'invocation_id' => $event->invocationId,
                'tool_invocation_id' => $event->toolInvocationId,
                'provider' => $this->provider,
                'type' => 'tool',
                'name' => ToolNameResolver::resolve($event->tool),
                'arguments' => $event->arguments,
                'status' => 'pending',
                'started_at' => DateTime::now(),
            ]);
            // Keep rapid same-step tool rows time-distinct for id ordering.
            usleep(1000);
            $row->set('id', Uuid::v7());
            $this->toolInvocations->saveOrFail($row);
        }

        $this->executions[$event->toolInvocationId] = $row;
        $this->groups[$event->toolInvocationId] = $this->group();
    }

    /**
     * A tool returned.
     *
     * @param \Crustum\Ai\Event\ToolInvoked $event Tool result event.
     * @return void
     */
    public function toolInvoked(ToolInvoked $event): void
    {
        $row = $this->executions[$event->toolInvocationId] ?? null;

        if (!$row instanceof AiNexusToolInvocation) {
            return;
        }

        $row->set('status', 'success');
        $row->set('result', (string)$event->result);
        $row->set('finished_at', DateTime::now());
        $row->set('duration_ms', (int)round($event->time));

        $this->toolInvocations->saveOrFail($row);
    }

    /**
     * A tool failed.
     *
     * @param \Crustum\Ai\Event\ToolFailed $event Tool failure event.
     * @return void
     */
    public function toolFailed(ToolFailed $event): void
    {
        $row = $this->executions[$event->toolInvocationId] ?? null;

        if (!$row instanceof AiNexusToolInvocation) {
            return;
        }

        $row->set('status', 'error');
        $row->set('error', $event->exception->getMessage());
        $row->set('finished_at', DateTime::now());
        $row->set('duration_ms', (int)round($event->time));

        $this->toolInvocations->saveOrFail($row);
    }

    /**
     * Capture completed results before failover replaces the attempt context.
     *
     * @param \Crustum\Ai\Event\AgentFailed $event Failure event.
     * @return void
     */
    public function failedAttempt(AgentFailed $event): void
    {
        $response = $event->prompt->runContext()?->recordedResponse();

        if ($response instanceof AgentResponse) {
            $this->capture($response);
        }

        $last = array_key_last($this->attempts[$this->attempt] ?? []);

        if ($last !== null && !$event->exception instanceof ApprovalNotResumableException) {
            $this->attempts[$this->attempt][$last]->finishReason = FinishReason::Error;
        }
    }

    /**
     * Capture a completed response into the current attempt.
     *
     * @param \Crustum\Ai\Responses\AgentResponse $response Completed response.
     * @return void
     */
    public function capture(AgentResponse $response): void
    {
        foreach ($response->steps->toList() as $number => $step) {
            $this->stepObservations[$this->attempt . ':' . $number] ??= [
                'completion' => 'response', 'model_duration_ms' => null,
                'finish_reason' => $step->finishReason->value,
                'provider' => $step->meta->provider, 'model' => $step->meta->model,
            ];
            $this->sources = CitationSources::merge($this->sources, $step->meta->citations);
            if (!$this->streaming && !isset($this->attempts[$this->attempt][$number])) {
                $this->step = (int)$number;
                $this->lastBlock = null;

                if ($step->reasoning !== '') {
                    $this->delta('reasoning', 'prompt', $step->reasoning);
                }

                if ($step->text !== '') {
                    $this->delta('text', 'prompt', $step->text);
                }
            }
        }

        $this->attempts[$this->attempt] = $response->steps->map(
            static fn(Step $step): Step => clone $step,
        )->toList();
        $this->sources = CitationSources::merge($this->sources, $response->meta->citations);
    }

    /**
     * Snapshot the recorded run as an agent response.
     *
     * @return \Crustum\Ai\Responses\AgentResponse
     */
    public function snapshot(): AgentResponse
    {
        $steps = $this->steps();

        if (!isset($this->attempts[$this->attempt][$this->step]) && isset($this->text[$this->group()])) {
            $steps[] = new Step(
                $this->text[$this->group()],
                [],
                [],
                FinishReason::Unknown,
                new TextUsage(),
                new Meta($this->provider, $this->model),
                '',
                [],
            );
        }

        $usage = new TextUsage();

        foreach ($steps as $step) {
            $usage = $usage->add($step->usage);
        }

        $texts = [];

        foreach ($this->text as $block) {
            if (trim($block) !== '') {
                $texts[] = $block;
            }
        }

        $reasoning = [];

        $previous = is_array($this->continuation?->message->get('parts')) ? $this->continuation->message->get('parts') : [];

        foreach (array_slice($this->parts, count($previous)) as $part) {
            if (($part['type'] ?? null) === 'reasoning') {
                $reasoning[] = (string)($part['text'] ?? '');
            }
        }

        $last = end($steps);
        $meta = $last instanceof Step ? $last->meta : new Meta($this->provider, $this->model);

        $citations = [];

        foreach ($this->sources as $source) {
            $citations[] = new UrlCitation($source['url'], $source['title']);
        }

        $meta = new Meta($meta->provider, $meta->model, $citations);

        $response = new AgentResponse((string)$this->invocationId, implode("\n\n", $texts), $usage, $meta);
        $response->withSteps(new Collection($steps))->withReasoning(implode("\n\n", $reasoning));

        return $response;
    }

    /**
     * Associate settled model calls with executions within their step.
     *
     * @param string $status Turn status.
     * @param ?\Throwable $failure Failure ending the turn, if any.
     * @return list<array<string, mixed>>
     */
    public function finish(string $status, ?Throwable $failure = null): array
    {
        $results = [];

        foreach ($this->attempts as $attempt => $steps) {
            foreach ($steps as $number => $step) {
                foreach ($step->toolCalls as $call) {
                    $key = $attempt . ':' . $number . ':' . $call->id;

                    if (!isset($this->calls[$key])) {
                        $this->calls[$key] = [
                            'call' => $call,
                            'provider' => $step->meta->provider ?? $this->provider,
                            'group' => $attempt . ':' . $number,
                        ];
                        $this->part(['type' => 'tool', 'call_key' => $key]);
                    }
                }

                foreach ($step->toolResults as $result) {
                    $results[$attempt . ':' . $number . ':' . $result->id] = $result;
                }
            }
        }

        $used = $this->resumedExecutions;

        foreach ($this->calls as $key => $entry) {
            $call = $entry['call'];
            $result = $results[$key] ?? null;
            $candidates = array_filter(
                $this->executions,
                function (AiNexusToolInvocation $row, string $id) use ($entry, $call, $result, $used): bool {
                    if (
                        isset($used[$id]) || ($this->groups[$id] ?? null) !== $entry['group']
                        || $row->get('name') !== $call->name || $row->get('arguments') !== $call->arguments
                    ) {
                        return false;
                    }

                    return $result?->successful()
                        ? $row->get('status') === 'success' && $row->get('result') === $result->result
                        : ($result === null || $result->failed) && $row->get('status') === 'error';
                },
                ARRAY_FILTER_USE_BOTH,
            );
            $unanswered = array_filter(
                $this->calls,
                static fn(array $other, string $otherKey): bool => $other['group'] === $entry['group']
                    && $other['call']->name === $call->name
                    && $other['call']->arguments === $call->arguments
                    && !isset($results[$otherKey]),
                ARRAY_FILTER_USE_BOTH,
            );

            /** @var \Crustum\AiNexus\Model\Entity\AiNexusToolInvocation|false $row */
            $row = $result !== null || (count($candidates) === 1 && count($unanswered) === 1)
                ? reset($candidates)
                : false;

            if ($row !== false) {
                $used[(string)$row->get('tool_invocation_id')] = true;
                $row->set('tool_call_id', $call->id);
                $this->toolInvocations->saveOrFail($row);
            } else {
                $created = $this->toolInvocations->newEntity([
                    'conversation_id' => $this->conversationId,
                    'invocation_id' => $this->invocationId,
                    'tool_call_id' => $call->id,
                    'provider' => $entry['provider'],
                    'type' => 'tool',
                    'name' => $call->name,
                    'arguments' => $call->arguments,
                    'result' => $result?->result,
                    'status' => $result !== null
                        ? ($result->denied ? 'denied' : ($result->successful() ? 'success' : 'error'))
                        : ($status === 'paused' ? 'paused' : 'error'),
                    'error' => $result !== null
                        ? $result->error()
                        : ($status === 'paused' ? null : 'The tool call ended without a recorded result.'),
                    'finished_at' => $status === 'paused' && $result === null ? null : DateTime::now(),
                ]);
                // Uuid::v7 keeps only millisecond time: rows created within the
                // same millisecond would otherwise sort by random bits instead
                // of creation order (see AiTUI pauses between writes).
                usleep(1000);
                $created->set('id', Uuid::v7());
                $this->toolInvocations->saveOrFail($created);

                /** @var \Crustum\AiNexus\Model\Entity\AiNexusToolInvocation $row */
                $row = $created;
            }

            $this->observations[$key] = (string)$row->get('id');
            $this->stepTools[$entry['group']][] = (string)$row->get('id');
        }

        foreach ($this->executions as $id => $row) {
            if ($row->get('status') === 'pending') {
                $row->set('status', 'error');
                $row->set('error', $failure?->getMessage() ?? 'The invocation ended before the tool returned.');
                $row->set('finished_at', DateTime::now());
                $this->toolInvocations->saveOrFail($row);
            }

            if (!isset($used[$id])) {
                $this->stepTools[$this->groups[$id]][] = (string)$row->get('id');
                $this->part(['type' => 'tool', 'tool_invocation_id' => $row->get('id')]);
            }
        }

        $pendingProvider = $this->toolInvocations->find()
            ->where([
                'conversation_id' => $this->conversationId,
                'invocation_id' => $this->invocationId,
                'type' => 'provider_tool',
                'status' => 'pending',
            ])
            ->all()
            ->toList();

        foreach ($pendingProvider as $row) {
            if ($status === 'paused') {
                continue;
            }

            $row->set('status', 'error');
            $row->set('error', $failure?->getMessage() ?? 'The provider ended without a tool result.');
            $row->set('finished_at', DateTime::now());
            $this->toolInvocations->saveOrFail($row);
        }

        if ($status === 'failed') {
            $this->continuation?->fail();
        }

        return array_map(function (array $part): array {
            if (!isset($part['call_key'])) {
                return $part;
            }

            $id = $this->observations[$part['call_key']];
            unset($part['call_key']);

            return [...$part, 'tool_invocation_id' => $id];
        }, $this->parts);
    }

    /**
     * Observations follow exactly the saved snapshot's step order.
     *
     * @return list<array<string, mixed>>
     */
    public function stepObservations(): array
    {
        $observations = [];

        foreach ($this->attempts as $attempt => $steps) {
            foreach ($steps as $number => $step) {
                $group = $attempt . ':' . $number;
                $observations[] = [
                    ...($this->stepObservations[$group] ?? []),
                    'tool_ids' => array_values(array_unique($this->stepTools[$group] ?? [])),
                ];
            }
        }

        if (!isset($this->attempts[$this->attempt][$this->step]) && isset($this->text[$this->group()])) {
            $observations[] = [
                'completion' => 'incomplete', 'model_duration_ms' => null,
                'reasoning' => $this->reasoning[$this->group()] ?? null,
                'tool_ids' => array_values(array_unique($this->stepTools[$this->group()] ?? [])),
            ];
        }

        return $observations;
    }

    /**
     * Attach every row from this run to the assistant turn it produced.
     *
     * @param string $messageId Assistant message id.
     * @return void
     */
    public function linkToMessage(string $messageId): void
    {
        $this->toolInvocations->updateAll(
            ['message_id' => $messageId],
            ['conversation_id' => $this->conversationId, 'invocation_id' => $this->invocationId, 'message_id IS' => null],
        );
    }

    /**
     * All recorded steps across attempts, in order.
     *
     * @return array<int, \Crustum\Ai\Responses\Data\Step>
     */
    protected function steps(): array
    {
        return array_merge([], ...array_values($this->attempts));
    }

    /**
     * Current attempt/step group key.
     *
     * @return string
     */
    protected function group(): string
    {
        return $this->attempt . ':' . $this->step;
    }

    /**
     * Whole milliseconds between two moments.
     *
     * @param ?\DateTimeInterface $start Earlier moment.
     * @param \DateTimeInterface $finished Later moment.
     * @return int
     */
    public static function durationMs(?DateTimeInterface $start, DateTimeInterface $finished): int
    {
        if (!$start instanceof DateTimeInterface) {
            return 0;
        }

        return (int)round(((float)$finished->format('U.u') - (float)$start->format('U.u')) * 1000);
    }

    /**
     * Provider and model of the current attempt.
     *
     * @return array{provider: string, model: string}
     */
    public function providerAndModel(): array
    {
        return ['provider' => $this->provider, 'model' => $this->model];
    }
}
