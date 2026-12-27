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
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\AiNexus\Test\Fixtures\ApprovalResumeAgent;
use Crustum\AiNexus\Test\Fixtures\ApprovalSearchTool;
use Crustum\AiNexus\Test\Fixtures\StepSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StructuredStepSequenceAgent;
use TestApp\Ai\Agents\SupportAgent;

beforeEach(function (): void {
    useTestAppAgents();
    fakeChatAgent(SupportAgent::class);
});

afterEach(function (): void {
    restoreShared(SupportAgent::class);
});

it('explains exceptional endings without answer text in both themes', function (FinishReason $reason, string $explanation, string $theme): void {
    try {
        shareInstance(SupportAgent::class, new StepSequenceAgent([
            $reason === FinishReason::Cancelled
                ? StepResult::stop()
                : new StepResponse('', [], $reason, new TextUsage(10, 2), new Meta('openai', 'test')),
        ]));

        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->click('System')->click($theme)->resize(420, 900);
        $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@completion-notice')
            ->assertSeeIn('@completion-notice', $explanation)->assertCount('@completion-notice', 1)
            ->assertMissing('@error-card')->assertMissing('@message-assistant-loading');
        expect($page->script("document.querySelector('[data-testid=completion-notice]').getAttribute('role')"))->toBe('status');
        $page->refresh()->assertPresent('@completion-notice')->assertSeeIn('@completion-notice', $explanation)
            ->assertCount('@completion-notice', 1)->assertNoJavaScriptErrors();
        expect($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
    } finally {
        restoreShared(SupportAgent::class);
    }
})->with([
    [FinishReason::Length, 'Output token limit reached.'],
    [FinishReason::ContentFilter, 'Stopped by content filtering.'],
    [FinishReason::Cancelled, 'Generation was cancelled.'],
])->with(['Dark', 'Light']);

it('adds no notice for a normal completion after intermediate steps', function (): void {
    try {
        shareInstance(SupportAgent::class, new StepSequenceAgent([
            new StepResponse('Checking.', [], FinishReason::Continue, new TextUsage(10, 2), new Meta('openai', 'test')),
            new StepResponse('Finished.', [], FinishReason::Stop, new TextUsage(20, 3), new Meta('openai', 'test')),
        ]));

        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@message-meta')
            ->assertSee('Finished.')->assertMissing('@completion-notice');
        $page->refresh()->assertPresent('@message-meta')->assertMissing('@completion-notice');
    } finally {
        restoreShared(SupportAgent::class);
    }
});

it('keeps structured output beside its completion explanation', function (): void {
    try {
        shareInstance(SupportAgent::class, new StructuredStepSequenceAgent([
            new StepResponse(
                '{"answer":"Partial structured answer"}',
                [],
                FinishReason::Length,
                new TextUsage(10, 2),
                new Meta('openai', 'test'),
                structured: ['answer' => 'Partial structured answer'],
            ),
        ]));

        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@completion-notice')
            ->assertSeeIn('@structured-card', 'Partial structured answer')->assertSeeIn('@completion-notice', 'Output token limit reached.');
        $page->refresh()->assertPresent('@completion-notice')->assertSeeIn('@structured-card', 'Partial structured answer');
    } finally {
        restoreShared(SupportAgent::class);
    }
});

it('keeps the error card authoritative for failed terminal reasons', function (FinishReason $reason): void {
    try {
        shareInstance(SupportAgent::class, new StepSequenceAgent([
            new StepResponse('Partial answer.', [], $reason, new TextUsage(10, 2), new Meta('openai', 'test')),
        ]));

        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@error-card')
            ->assertCount('@error-card', 1)->assertMissing('@completion-notice')->assertSee('Partial answer.');
        $page->refresh()->assertPresent('@error-card')->assertCount('@error-card', 1)->assertMissing('@completion-notice');
    } finally {
        restoreShared(SupportAgent::class);
    }
})->with([FinishReason::Error, FinishReason::Unknown]);

it('explains historical exceptional reasons without changing their status', function (string $reason, string $explanation): void {
    try {
        shareInstance(SupportAgent::class, new StepSequenceAgent([
            new StepResponse('Old answer.', [], FinishReason::Stop, new TextUsage(), new Meta('openai', 'test')),
        ]));

        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Explain')->click('Send')->assertPresent('@message-meta');

        [, $messages] = chatTables();
        $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
        $message->set('meta', []);
        $message->set('steps', [['finish_reason' => $reason]]);
        $messages->saveOrFail($message);

        $page->refresh()->assertPresent('@completion-notice')->assertSeeIn('@completion-notice', $explanation)->assertMissing('@error-card');
        expect($messages->get($message->get('id'))->get('status'))->toBe('completed');
    } finally {
        restoreShared(SupportAgent::class);
    }
})->with([
    ['unknown', 'Completion reason unavailable.'],
    ['error', 'SDK reported an error completion.'],
]);

it('shows the final explanation only after an approval continuation', function (): void {
    try {
        shareInstance(SupportAgent::class, (new StepSequenceAgent([
            new StepResponse(
                'Review this.',
                [new ToolCall('approval', 'ApprovalSearchTool', ['query' => 'hoodie'])],
                FinishReason::ToolCalls,
                new TextUsage(10, 2),
                new Meta('openai', 'test'),
            ),
        ]))->withTools([new ApprovalSearchTool()]));

        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Search')->click('Send')->assertPresent('@approval-summary')->assertMissing('@completion-notice');
        $page->refresh()->assertPresent('@approval-summary')->assertMissing('@completion-notice');

        $agent = new ApprovalResumeAgent([new ToolResult('approval', 'ApprovalSearchTool', ['query' => 'hoodie'], 'Result')]);
        $agent->response->finishReason = FinishReason::Length;
        shareInstance(SupportAgent::class, $agent);

        $page->click('Approve')->assertMissing('@approval-summary')->assertPresent('@completion-notice')
            ->assertSeeIn('@completion-notice', 'Output token limit reached.')->assertCount('@completion-notice', 1);
        $page->refresh()->assertPresent('@completion-notice')->assertCount('@completion-notice', 1)->assertNoJavaScriptErrors();
    } finally {
        restoreShared(SupportAgent::class);
    }
});

it('accepts a saved completion whose terminal marker ends at EOF', function (): void {
    $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
    $page->script(<<<'JS'
        (() => {
            const originalFetch = window.fetch;
            window.fetch = (url, options) => {
                if (!String(url).includes('/api/chat/')) return originalFetch(url, options);
                return Promise.resolve(new Response('data: {"type":"text-delta","id":"answer","delta":"Saved answer."}\n\ndata: {"type":"data-ai-nexus-end","data":{}}\n\ndata: [DONE]', { headers: { 'Content-Type': 'text/event-stream' } }));
            };
        })()
    JS);
    $page->type('@composer-input', 'Explain')->click('Send')->assertSee('Saved answer.')
        ->assertMissing('@message-assistant-loading')->assertMissing('@error-card')->assertMissing('@completion-notice')->assertNoJavaScriptErrors();
});
