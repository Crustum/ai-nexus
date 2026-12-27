<?php
declare(strict_types=1);

/*
 * Targeting uses data-testid (`@name`); content is still asserted as real text,
 * scoped to the element it belongs to.
 *
 * Every agent here is faked, so nothing reaches a provider: no API spend, no
 * flakiness, and the assertions are about AiNexus rather than about a model.
 */

use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\Ai\Responses\Data\UrlCitation;
use Crustum\Ai\Responses\StructuredTextResponse;
use Crustum\Ai\Responses\TextResponse;
use Crustum\Ai\Streaming\Event\Citation;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\AiNexus\Test\Fixtures\ApprovalResumeAgent;
use Crustum\AiNexus\Test\Fixtures\ApprovalSearchTool;
use Crustum\AiNexus\Test\Fixtures\StepSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StreamSequenceAgent;
use TestApp\Ai\Agents\ExtractorAgent;
use TestApp\Ai\Agents\SupportAgent;

beforeEach(function (): void {
    useTestAppAgents();
});

it('renders safe sources in both themes with reload parity', function (string $theme): void {
    fakeChatAgent(SupportAgent::class, [
        new TextResponse('A cited answer.', new TextUsage(10, 2), new Meta('openai', 'test', [
            new UrlCitation('https://example.com/guide'),
            new UrlCitation('https://example.com/guide', '<b>Source title</b>'),
            new UrlCitation('https://fallback.example/path'),
            new UrlCitation('javascript:alert(1)', 'Unsafe source'),
        ])),
    ]);

    $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
    $page->click('System')->click($theme)->resize(420, 900);
    $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@sources')
        ->assertSeeIn('@sources', '<b>Source title</b>')->assertSeeIn('@sources', 'fallback.example')
        ->assertCount('[data-testid=sources] a', 2)->assertMissing('[data-testid=sources] b');
    expect($page->script("document.querySelector('[data-testid=sources] a').getAttribute('href')"))->toBe('https://example.com/guide')
        ->and($page->script("document.querySelector('[data-testid=sources] a').getAttribute('rel')"))->toBe('noopener noreferrer')
        ->and($page->script("document.querySelector('[data-testid=sources] a').getAttribute('target')"))->toBe('_blank');
    $page->script("document.querySelector('[data-testid=sources] a').focus()");
    expect($page->script("document.activeElement === document.querySelector('[data-testid=sources] a')"))->toBeTrue();
    $page->refresh()->assertPresent('@sources')->assertCount('[data-testid=sources] a', 2)
        ->assertSeeIn('@sources', '<b>Source title</b>')->assertNoJavaScriptErrors();
    expect($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
})->with(['Dark', 'Light']);

it('renders Unicode citation links after refresh', function (string $url): void {
    $title = "\u{10E5}\u{10D0}\u{10E0}\u{10D7}\u{10E3}\u{10DA}\u{10D8} \u{10EC}\u{10E7}\u{10D0}\u{10E0}\u{10DD}";

    fakeChatAgent(SupportAgent::class, [
        new TextResponse('A cited answer.', new TextUsage(), new Meta('openai', 'test', [
            new UrlCitation($url, $title),
        ])),
    ]);

    $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
    $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@sources')
        ->assertSeeIn('@sources', $title);
    expect($page->script("document.querySelector('[data-testid=sources] a').getAttribute('href')"))->toBe($url);
    $page->refresh()->assertPresent('@sources')->assertSeeIn('@sources', $title)->assertNoJavaScriptErrors();
    expect($page->script("document.querySelector('[data-testid=sources] a').getAttribute('href')"))->toBe($url);
})->with([
    "https://example.com/\u{10E5}\u{10D0}\u{10E0}\u{10D7}\u{10E3}\u{10DA}\u{10D8}",
    "https://\u{10DB}\u{10D0}\u{10D2}\u{10D0}\u{10DA}\u{10D8}\u{10D7}\u{10D8}.\u{10D2}\u{10D4}/\u{10E5}\u{10D0}\u{10E0}\u{10D7}\u{10E3}\u{10DA}\u{10D8}",
]);

it('keeps sources on a citation-only failed turn after refresh', function (): void {
    fakeChatAgent(SupportAgent::class);

    try {
        shareInstance(SupportAgent::class, new StreamSequenceAgent([
            new Citation('c', 'text', new UrlCitation('https://example.com/partial', 'Partial source'), time()),
            new Error('e', 'failed', 'Citation run failed.', false, time()),
        ]));

        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@sources')
            ->assertSeeIn('@sources', 'Partial source')->assertSee('Citation run failed.');
        $page->refresh()->assertPresent('@sources')->assertSeeIn('@sources', 'Partial source')->assertNoJavaScriptErrors();
    } finally {
        restoreShared(SupportAgent::class);
    }
});

it('keeps later answers after intervening events when citations arrive first', function (array $event, string $selector, array $answer): void {
    fakeChatAgent(SupportAgent::class);

    $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
    $parts = json_encode([
        ['type' => 'source-url', 'url' => 'https://example.com/source', 'title' => 'Early source'],
        $event,
        $answer,
    ]);
    $page->script(<<<JS
        (() => {
            const originalFetch = window.fetch;
            window.fetch = (url, options) => {
                if (!String(url).includes('/api/chat/')) return originalFetch(url, options);
                return Promise.resolve(new Response(new ReadableStream({
                    start(controller) {
                        window.citationStream = controller;
                        const body = {$parts}.map(part => 'data: ' + JSON.stringify(part) + '\\n\\n').join('');
                        controller.enqueue(new TextEncoder().encode(body));
                    }
                }), { headers: { 'Content-Type': 'text/event-stream' } }));
            };
        })()
    JS);
    $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@sources')
        ->assertSeeIn('@message-assistant', 'Answer after the event.')->assertSeeIn('@sources', 'Early source');
    $order = "Boolean(document.querySelector('{$selector}').compareDocumentPosition(document.querySelector('[data-testid=message-assistant]')) & Node.DOCUMENT_POSITION_FOLLOWING)";
    expect($page->script($order))->toBeTrue();
    $page->assertCount('@message-assistant', 1)->assertCount('@sources', 1)->assertMissing('@message-assistant-loading');

    // End without a saved completion so server replay cannot conceal incorrect live ordering.
    $page->script('window.citationStream.close()');
    $page->assertPresent('@error-card')->assertSeeIn('@error-card', 'The stream ended before the response was saved.')
        ->assertSeeIn('@message-assistant', 'Answer after the event.')->assertSeeIn('@sources', 'Early source');
    expect($page->script($order))->toBeTrue();
    $page->assertCount('@message-assistant', 1)->assertCount('@sources', 1)->assertNoJavaScriptErrors();
})->with([
    'custom tool' => [['type' => 'tool-input-available', 'toolCallId' => 'lookup', 'toolName' => 'Lookup', 'input' => []], '[data-testid=tool-card]'],
    'provider tool' => [['type' => 'data-provider-tool', 'data' => ['item_id' => 'lookup', 'type' => 'web_search', 'status' => 'completed', 'data' => []]], '[data-testid=tool-card]'],
    'notice' => [['type' => 'data-ai-nexus-notice', 'data' => ['message' => 'Retrying.']], '[data-testid=chat-notice]'],
])->with([
    'text answer' => [['type' => 'text-delta', 'id' => 'answer', 'delta' => 'Answer after the event.']],
    'structured answer' => [['type' => 'data-structured-output', 'data' => ['answer' => 'Answer after the event.']]],
]);

it('does not invent a sources section from answer links', function (): void {
    fakeChatAgent(SupportAgent::class, ['See [Example](https://example.com).']);

    $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
    $page->type('@composer-input', 'Explain')->click('Send')->assertSee('Example')->assertMissing('@sources');
    $page->refresh()->assertSee('Example')->assertMissing('@sources');
});

it('shows sources for structured answers', function (): void {
    fakeChatAgent(ExtractorAgent::class, [
        new StructuredTextResponse(['name' => 'Ada'], '{"name":"Ada"}', new TextUsage(), new Meta('openai', 'test', [
            new UrlCitation('https://example.com/contact', 'Contact source'),
        ])),
    ]);

    $page = visit('/ai_nexus/playground/test-app.ai.agents.extractor-agent');
    $page->type('@composer-input', 'Extract')->click('Send')->assertPresent('@sources')->assertSeeIn('@sources', 'Contact source')->assertSee('Ada');
    $page->refresh()->assertPresent('@sources')->assertSeeIn('@sources', 'Contact source');
});

it('keeps one source list across an approval continuation', function (): void {
    fakeChatAgent(SupportAgent::class);

    try {
        shareInstance(SupportAgent::class, (new StepSequenceAgent([
            new StepResponse(
                'Review this.',
                [new ToolCall('approval', 'ApprovalSearchTool', ['query' => 'private'])],
                FinishReason::ToolCalls,
                new TextUsage(10, 2),
                new Meta('openai', 'test', [new UrlCitation('https://example.com/before', 'Before approval')]),
            ),
        ]))->withTools([new ApprovalSearchTool()]));

        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Search')->click('Send')->assertPresent('@approval-summary')->assertSeeIn('@sources', 'Before approval');
        $page->refresh()->assertPresent('@approval-summary');

        $agent = new ApprovalResumeAgent([new ToolResult('approval', 'ApprovalSearchTool', ['query' => 'private'], 'Result')]);
        $agent->events[] = new Citation('after', 'answer', new UrlCitation('https://example.com/after', 'After approval'), time());
        shareInstance(SupportAgent::class, $agent);

        $page->click('Approve')->assertMissing('@approval-summary')->assertCount('@sources', 1)
            ->assertSeeIn('@sources', 'Before approval')->assertSeeIn('@sources', 'After approval');
        $page->refresh()->assertPresent('@sources')->assertCount('@sources', 1)->assertSeeIn('@sources', 'After approval')->assertNoJavaScriptErrors();
    } finally {
        restoreShared(SupportAgent::class);
    }
});
