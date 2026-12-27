<?php
declare(strict_types=1);

use Crustum\Ai\Ai;
use Crustum\Ai\Contracts\HasMiddleware;
use Crustum\Ai\Exception\RateLimitedException;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\PendingStep;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\UrlCitation;
use Crustum\Ai\Responses\TextResponse;
use Crustum\Ai\Streaming\Event\Citation;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\Ai\TestSuite\Capture\HttpCapture;
use Crustum\AiNexus\Chat\AiNexusRecorder;
use Crustum\AiNexus\Test\Fixtures\StepSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StreamSequenceAgent;
use TestApp\Ai\Agents\ExtractorAgent;
use TestApp\Ai\Agents\SupportAgent;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

afterEach(function (): void {
    HttpCapture::reset();
    restoreShared(SupportAgent::class);
    restoreShared(ExtractorAgent::class);
});

it('preserves streamed sources through completion and reload', function (): void {
    fakeChatAgent(SupportAgent::class, [
        new TextResponse('Cited answer.', new TextUsage(10, 2), new Meta('openai', 'test', [
            new UrlCitation('https://example.com/guide', 'Guide'),
        ])),
    ]);

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $sources = [['url' => 'https://example.com/guide', 'title' => 'Guide']];

    expect(chatPart($response, 'data-ai-nexus-end')['data']['turn']['message']['sources'] ?? null)->toBe($sources);

    test()->get('/ai_nexus/api/conversations/' . $message->get('conversation_id'));
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1]['sources'])->toBe($sources);
});

it('retains citation-only output when the provider fails', function (): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StreamSequenceAgent([
        new Citation('c', 'text', new UrlCitation('https://example.com/source', 'Source'), time()),
        new Error('e', 'failed', 'Provider failed.', false, time()),
    ]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->first();

    expect($message?->get('status'))->toBe('failed')
        ->and(chatPart($response, 'data-ai-nexus-end')['data']['turn']['message']['sources'] ?? null)
        ->toBe([['url' => 'https://example.com/source', 'title' => 'Source']]);
});

it('merges exact URLs in first seen order while enriching missing titles', function (): void {
    fakeChatAgent(SupportAgent::class, [
        new TextResponse('Answer.', new TextUsage(), new Meta('openai', 'test', [
            new UrlCitation('https://example.com/a', '  '),
            new UrlCitation('https://example.com/b', 'Second'),
            new UrlCitation('https://example.com/a', 'First'),
            new UrlCitation('https://example.com/a', 'Replacement'),
            new UrlCitation('https://example.com/a?version=2', 'Different'),
        ])),
    ]);

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');

    expect(chatPart($response, 'data-ai-nexus-end')['data']['turn']['message']['sources'])->toBe([
        ['url' => 'https://example.com/a', 'title' => 'First'],
        ['url' => 'https://example.com/b', 'title' => 'Second'],
        ['url' => 'https://example.com/a?version=2', 'title' => 'Different'],
    ]);
});

it('omits unsafe citations from streaming and saved projections', function (string $url): void {
    fakeChatAgent(SupportAgent::class, [
        new TextResponse('Answer.', new TextUsage(), new Meta('openai', 'test', [
            new UrlCitation($url, 'Unsafe'),
        ])),
    ]);

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');

    expect(chatPartTypes($response))->not->toContain('source-url')
        ->and(chatPart($response, 'data-ai-nexus-end')['data']['turn']['message']['sources'])->toBe([]);
})->with([
    'javascript:alert(1)',
    'data:text/html,hi',
    '//example.com',
    'https:///example.com',
    'https://user:pass@example.com',
    "https://example.com/\nsecret",
    'https://example.com\\@evil.test',
    'file:///etc/passwd',
    'https://example.com/a b',
]);

it('preserves Unicode citation URLs in streaming and saved projections', function (string $url): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StreamSequenceAgent([
        new Citation('c', 'text', new UrlCitation($url, 'Unicode source'), time()),
        new Error('e', 'failed', 'Provider failed.', false, time()),
    ]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');
    $sources = [['url' => $url, 'title' => 'Unicode source']];

    expect(chatPart($response, 'source-url')['url'] ?? null)->toBe($url)
        ->and(chatPart($response, 'data-ai-nexus-end')['data']['turn']['message']['sources'] ?? null)->toBe($sources);

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    test()->get('/ai_nexus/api/conversations/' . $message->get('conversation_id'));
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1]['sources'])->toBe($sources);
})->with([
    'Unicode path' => "https://example.com/\u{10E5}\u{10D0}\u{10E0}\u{10D7}\u{10E3}\u{10DA}\u{10D8}",
    'internationalized hostname' => "https://\u{10DB}\u{10D0}\u{10D2}\u{10D0}\u{10DA}\u{10D8}\u{10D7}\u{10D8}.\u{10D2}\u{10D4}/\u{10E5}\u{10D0}\u{10E0}\u{10D7}\u{10E3}\u{10DA}\u{10D8}",
    'Unicode query and fragment' => "https://example.com/search?q=\u{10E5}\u{10D0}\u{10E0}\u{10D7}\u{10E3}\u{10DA}\u{10D8}#\u{10EC}\u{10E7}\u{10D0}\u{10E0}\u{10DD}",
    'IPv6 with Unicode path' => "https://[::1]/\u{10E5}\u{10D0}\u{10E0}\u{10D7}\u{10E3}\u{10DA}\u{10D8}",
]);

it('keeps citations from every model step without exposing private replay data', function (): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StepSequenceAgent([
        new StepResponse(
            'Searching.',
            [new ToolCall('call', 'SearchProductsTool', ['query' => 'hoodie'])],
            FinishReason::ToolCalls,
            new TextUsage(10, 2),
            new Meta('openai', 'test', [new UrlCitation('https://example.com/first', 'First')]),
        ),
        new StepResponse(
            'Done.',
            [],
            FinishReason::Stop,
            new TextUsage(20, 3),
            new Meta('openai', 'test', [new UrlCitation('https://example.com/last', 'Last')]),
        ),
    ]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $completion = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect(array_column($completion['sources'], 'title'))->toBe(['First', 'Last'])
        ->and($message->get('input_tokens'))->toBe(30)
        ->and($message->get('output_tokens'))->toBe(5);

    $steps = $message->get('steps');
    $steps[0]['replay_blocks'] = [['signature' => 'private-sentinel']];
    $steps[0]['meta']['citations'][0]['private'] = 'private-sentinel';
    $message->set('steps', $steps);
    $messages->saveOrFail($message);

    test()->get('/ai_nexus/api/conversations/' . $message->get('conversation_id'));
    test()->assertResponseOk();

    $detail = test()->viewVariable('data');

    expect($detail['messages'][1])->toBe($completion)
        ->and((string)json_encode($detail))->not->toContain('private-sentinel', 'replay_blocks');
});

it('reads previously stored citation metadata without changing historical rows', function (): void {
    fakeChatAgent(SupportAgent::class, ['Old answer']);
    sendMessage('test-app.ai.agents.support-agent', 'Explain');

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $message->set('meta', ['citations' => [['url' => 'https://example.com/old', 'title' => 'Old', 'private' => 'secret']]]);
    $message->set('steps', [['meta' => ['citations' => [['url' => 'https://example.com/step', 'title' => 'Step']]]]]);

    $messages->saveOrFail($message);

    test()->get('/ai_nexus/api/conversations/' . $message->get('conversation_id'));
    test()->assertResponseOk();

    $detail = test()->viewVariable('data');

    expect(array_column($detail['messages'][1]['sources'], 'title'))->toBe(['Old', 'Step'])
        ->and((string)json_encode($detail))->not->toContain('secret')
        ->and($messages->get($message->get('id'))->get('meta')['citations'][0]['private'])->toBe('secret');
});

it('does not infer citations or carry them into a later turn', function (): void {
    fakeChatAgent(SupportAgent::class, [
        new TextResponse('First.', new TextUsage(), new Meta('openai', 'test', [
            new UrlCitation('https://example.com', 'Source'),
        ])),
        'See https://example.com',
    ]);

    sendMessage('test-app.ai.agents.support-agent', 'First');

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    $response = sendMessage(
        'test-app.ai.agents.support-agent',
        'Next',
        (string)$message->get('conversation_id'),
    );

    expect(chatPart($response, 'data-ai-nexus-end')['data']['turn']['message']['sources'])->toBe([]);
});

it('ignores citations from a different invocation', function (): void {
    [, , $invocations] = chatTables();
    $recorder = new AiNexusRecorder($invocations, 'conversation-id');
    $recorder->begin('parent', 'openai', 'test');
    $recorder->event(
        (new Citation('child', 'text', new UrlCitation('https://example.com/child', 'Child'), time()))
            ->withInvocationId('child'),
    );

    expect($recorder->snapshot()->meta->citations->isEmpty())->toBeTrue();
});

it('retains gateway citation events before a failed or premature stream end', function (bool $premature): void {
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

    $events = [
        ['type' => 'message_start', 'message' => ['model' => 'claude-test', 'usage' => ['input_tokens' => 12, 'output_tokens' => 0]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Partial answer.']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'citations_delta', 'citation' => ['type' => 'web_search_result_location', 'url' => 'https://example.com/gateway', 'title' => 'Gateway source']]],
    ];

    if (!$premature) {
        $events[] = ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Provider overloaded.']];
    }

    HttpCapture::fake([
        'api.anthropic.com/*' => HttpCapture::response(
            implode('', array_map(
                static fn(array $event): string => 'data: ' . json_encode($event) . "\n\n",
                $events,
            )),
            200,
            ['Content-Type' => 'text/event-stream'],
        ),
    ]);

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');
    $completion = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect($completion['status'])->toBe('failed')
        ->and($completion['content'])->toBe('Partial answer.')
        ->and($completion['sources'])->toBe([['url' => 'https://example.com/gateway', 'title' => 'Gateway source']])
        ->and(count(HttpCapture::recordedRequests()))->toBe(1);
})->with([false, true]);

it('preserves completed attempt sources through structured failover', function (): void {
    fakeChatAgent(ExtractorAgent::class);
    shareInstance(ExtractorAgent::class, new class extends ExtractorAgent implements HasMiddleware {
        /**
         * @return string[]
         */
        public function provider(): array
        {
            return ['openai' => 'primary', 'anthropic' => 'fallback'];
        }

        /**
         * @return array<int, mixed>
         */
        public function middleware(): array
        {
            return [function (PendingStep $step): StepResponse {
                if ($step->provider === 'openai' && $step->number > 0) {
                    throw RateLimitedException::forProvider('openai');
                }

                return new StepResponse(
                    $step->provider === 'openai' ? '' : '{"name":"Ada"}',
                    [],
                    $step->provider === 'openai' ? FinishReason::Continue : FinishReason::Stop,
                    new TextUsage(10, 2),
                    new Meta($step->provider, $step->model, [
                        new UrlCitation('https://example.com/' . $step->provider, $step->provider),
                    ]),
                    structured: $step->provider === 'openai' ? null : ['name' => 'Ada'],
                );
            }];
        }
    });

    $response = sendMessage('test-app.ai.agents.extractor-agent', 'Extract');
    $message = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect(array_column($message['sources'], 'title'))->toBe(['openai', 'anthropic'])
        ->and($message['meta']['structured'])->toBe(['name' => 'Ada'])
        ->and($message['usage']['input_tokens'])->toBe(20);
});
