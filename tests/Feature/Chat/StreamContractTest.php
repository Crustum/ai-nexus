<?php
declare(strict_types=1);

use Crustum\Ai\Ai;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\Ai\Streaming\Event\StreamEnd;
use Crustum\Ai\Streaming\Event\StreamStart;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Streaming\Event\ToolCall as ToolCallEvent;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\Ai\TestSuite\Capture\HttpCapture;
use Crustum\AiNexus\Chat\AgentInvoker;
use Crustum\AiNexus\Chat\StreamEmitter;
use Crustum\AiNexus\Http\ChatStreamResponse;
use Crustum\AiNexus\Test\Fixtures\ApprovalSearchTool;
use TestApp\Ai\Agents\SupportAgent;
use TestApp\Ai\Agents\WeatherAgent;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

function contractParts(StreamEmitter $emitter): array
{
    $parts = [];

    foreach ($emitter->written() as $payload) {
        if ($payload === '[DONE]') {
            continue;
        }

        $parts[] = (array)json_decode($payload, true);
    }

    return $parts;
}

it('finishes a multi step stream exactly once after persistence', function (): void {
    $emitter = new StreamEmitter(echo: false);
    $emitter->event((new StreamStart('s1', 'openai', 'test', time()))->withInvocationId('root'));
    $emitter->event(new TextDelta('t1', 'one', 'First.', time()));
    $emitter->event(new StreamEnd('e1', 'tool_calls', new TextUsage(10, 2), time()));
    $emitter->event(new StreamStart('s2', 'openai', 'test', time()));
    $emitter->event(new TextDelta('t2', 'two', 'Last.', time()));
    $emitter->event(new StreamEnd('e2', 'stop', new TextUsage(20, 3), time()));

    expect(array_map(
        static fn(string $part): string => (string)json_decode($part, true)['type'],
        $emitter->written(),
    ))->toBe(['start', 'text-delta', 'text-delta']);

    $emitter->finish('saved', (new TextUsage(30, 5))->toArray());
    $emitter->finish('saved');

    $written = $emitter->written();

    expect(array_pop($written))->toBe('[DONE]');

    $parts = array_map(static fn(string $part): array => (array)json_decode($part, true), $written);

    expect(array_column($parts, 'type'))->toBe(['start', 'text-delta', 'text-delta', 'finish', 'data-ai-nexus-end'])
        ->and($parts[4]['data']['assistantMessageId'])->toBe('saved')
        ->and($parts[4]['data']['usage']['input_tokens'])->toBe(30);
});

it('does not settle a parent tool from preliminary child output', function (): void {
    $emitter = new StreamEmitter(echo: false);
    $emitter->event(new ToolCallEvent('call', new ToolCall('parent', 'Child', []), time()));
    $emitter->event(new ToolResultEvent('partial', new ToolResult('parent', 'Child', [], 'Partial'), true, null, time(), preliminary: true));
    $emitter->event(new ToolResultEvent('final', new ToolResult('parent', 'Child', [], 'Done'), true, null, time()));

    $parts = contractParts($emitter);

    expect(array_column($parts, 'type'))->toBe(['start', 'tool-input-available', 'tool-output-available'])
        ->and($parts[2]['output'])->toBe('Done');
});

it('maps denied or failed tool results to terminal parts', function (bool $denied): void {
    $emitter = new StreamEmitter(echo: false);
    $emitter->event(new ToolCallEvent('call', new ToolCall('tool', 'Search', []), time()));
    $emitter->event(new ToolResultEvent('result', new ToolResult('tool', 'Search', [], 'Unavailable'), $denied, 'Unavailable', time(), denied: $denied));

    $part = contractParts($emitter)[2];

    if ($denied) {
        expect($part)->toBe(['type' => 'tool-output-denied', 'toolCallId' => 'tool']);
    } else {
        expect($part)->toBe(['type' => 'tool-output-error', 'toolCallId' => 'tool', 'errorText' => 'Unavailable']);
    }
})->with([true, false]);

it('substitutes invalid UTF8 instead of dropping a streamed text part', function (): void {
    $emitter = new StreamEmitter(echo: false);
    $emitter->text("Partial \xB1 answer", 'message');

    expect(json_decode($emitter->written()[2], true)['delta'])->toBe("Partial \u{FFFD} answer");
});

it('ends approval requests as paused unexecuted tools', function (string $agent, string $slug): void {
    $override = (new $agent())->withTools([new ApprovalSearchTool()]);
    fakeChatAgent($agent, [new ToolCall('approval', 'ApprovalSearchTool', ['query' => 'hoodie'])]);

    $result = invokeChat($agent, 'Search', instances: [$agent => $override]);

        [, $messages] = chatTables();
        $assistant = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
        [, , $invocations] = chatTables();
        $tool = $invocations->find()->firstOrFail();
        $parts = $result['parts'];

        expect($assistant->get('status'))->toBe('paused')
            ->and($tool->get('status'))->toBe('paused')
            ->and($tool->get('tool_invocation_id'))->toBeNull()
            ->and($tool->get('result'))->toBeNull()
            ->and(chatPart($parts, 'data-ai-nexus-notice')['data']['message'])->toBe(AgentInvoker::APPROVAL_NOTICE)
            ->and(chatPart($parts, 'data-ai-nexus-end')['data']['status'])->toBe('paused')
            ->and(substr_count(implode("\n", $result['emitter']->written()), '[DONE]'))->toBe(1)
            ->and($messages->find()->where(['role' => 'error'])->count())->toBe(0);
})->with([
    [SupportAgent::class, 'test-app.ai.agents.support-agent'],
    [WeatherAgent::class, 'test-app.ai.agents.weather-agent'],
]);

it('keeps private replay blocks out of completion and reload payloads', function (): void {
    fakeChatAgent(SupportAgent::class, ['Visible answer.']);

    $parts = invokeChat(SupportAgent::class, 'Hello')['parts'];
    $completion = chatPart($parts, 'data-ai-nexus-end')['data']['turn']['message'];

    [, $messages] = chatTables();
    $assistant = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $steps = $assistant->get('steps');
    $steps[0]['replay_blocks'] = ['signature' => 'private-secret'];
    $assistant->set('steps', $steps);
    $messages->saveOrFail($assistant);

    test()->get('/ai_nexus/api/conversations/' . $assistant->get('conversation_id'));
    test()->assertResponseOk();

    $detail = test()->viewVariable('data');

    expect($detail['messages'][1])->toBe($completion)
        ->and($completion)->not->toHaveKey('steps')
        ->and((string)json_encode($detail))->not->toContain('private-secret', 'replay_blocks');
});

it('retains partial output when a real provider stream terminates unsuccessfully', function (bool $premature): void {
    HttpCapture::fake([
        'api.anthropic.com/*' => HttpCapture::sequence([
            HttpCapture::response(
                (static function () use ($premature): string {
                    $events = [
                        ['type' => 'message_start', 'message' => ['model' => 'claude-test', 'usage' => ['input_tokens' => 12, 'output_tokens' => 0]]],
                        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Partial provider answer.']],
                        ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Provider overloaded.']],
                    ];

                    if ($premature) {
                        array_pop($events);
                    }

                    return implode('', array_map(
                        static fn(array $event): string => 'data: ' . json_encode($event) . "\n\n",
                        $events,
                    ));
                })(),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]),
    ]);

    try {
        shareInstance(SupportAgent::class, new class extends SupportAgent {
            /**
             * @return string
             */
            public function provider(): string
            {
                return 'anthropic';
            }

            /**
             * @return string
             */
            public function model(): string
            {
                return 'claude-test';
            }
        });

        try {
            $parts = sendMessage('test-app.ai.agents.support-agent', 'Hello');

            [, $messages] = chatTables();
            $errorText = chatPart($parts, 'error')['errorText'];

            if ($premature) {
                expect($errorText)->toStartWith('The provider ended the stream');
            } else {
                expect($errorText)->toBe('Provider overloaded.');
            }

            expect($errorText)->toBe($messages->find()->where(['role' => 'error'])->firstOrFail()->get('content'))
                ->and(chatPart($parts, 'text-delta')['delta'])->toBe('Partial provider answer.')
                ->and(chatPart($parts, 'data-ai-nexus-end')['data']['turn']['message']['status'])->toBe('failed');

            $assistant = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

            expect($assistant->get('content'))->toBe('Partial provider answer.')
                ->and($assistant->get('input_tokens'))->toBeNull()
                ->and(array_count_values(chatPartTypes($parts))['error'])->toBe(1);
        } finally {
            restoreShared(SupportAgent::class);
        }
    } finally {
        HttpCapture::reset();
    }
})->with([false, true]);

it('uses the persisted terminal reason for the final wire frame', function (?string $reason, ?string $wireReason): void {
    $emitter = new StreamEmitter(echo: false);
    $emitter->event(new StreamEnd('old', 'length', new TextUsage(), time()));
    $emitter->finish('saved', turn: ['message' => ['finish_reason' => $reason]]);

    $finish = null;

    foreach ($emitter->written() as $payload) {
        if ($payload === '[DONE]') {
            continue;
        }

        $part = (array)json_decode($payload, true);

        if (($part['type'] ?? null) === 'finish') {
            $finish = $part;
        }
    }

    expect($finish['finishReason'])->toBe($wireReason);
})->with([
    ['stop', 'stop'],
    ['length', 'length'],
    ['content_filter', 'content-filter'],
    ['tool_calls', 'tool-calls'],
    ['continue', 'continue'],
    ['cancelled', 'cancelled'],
    ['error', 'error'],
    ['unknown', 'unknown'],
    [null, null],
]);

it('streams turn parts through a worker chunk producer', function (): void {
    $response = new ChatStreamResponse(static function (StreamEmitter $emitter): void {
        $emitter->event(new StreamStart('evt-start', 'openai', 'gpt-5.6-luna', time(), []));
        $emitter->text('Hello.', 'msg_1');
        $emitter->event(new StreamEnd('evt-end', 'stop', new TextUsage(10, 4), time()));
        $emitter->finish('msg-2', ['input_tokens' => 10], 7);
    }, streamChunks: true);

    $callback = $response->getBody()->detach();

    expect($callback)->not->toBeNull()
        ->and((new ReflectionFunction($callback))->isGenerator())->toBeTrue();

    $frames = [];

    foreach ($callback() as $frame) {
        expect($frame)->toStartWith('data: ');

        $payload = trim(substr($frame, strlen('data: ')));

        if ($payload !== '[DONE]') {
            $frames[] = (array)json_decode($payload, true);
        }
    }

    expect(array_column($frames, 'type'))->toBe(['start', 'text-start', 'text-delta', 'text-end', 'finish', 'data-ai-nexus-end']);
});

it('keeps the echoing body callback for regular serving', function (): void {
    $response = new ChatStreamResponse(static function (StreamEmitter $emitter): void {
        $emitter->finish();
    }, streamChunks: false);
    $callback = $response->getBody()->detach();

    expect($callback)->not->toBeNull()
        ->and((new ReflectionFunction($callback))->isGenerator())->toBeFalse();
});
