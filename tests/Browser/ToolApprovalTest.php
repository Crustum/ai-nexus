<?php
declare(strict_types=1);

use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\AiNexus\Test\Fixtures\ApprovalResumeAgent;
use Crustum\AiNexus\Test\Fixtures\ApprovalSearchTool;
use Crustum\AiNexus\Test\Fixtures\StepSequenceAgent;
use TestApp\Ai\Agents\SupportAgent;

beforeEach(function (): void {
    useTestAppAgents();
});

it('resumes a saved approval from the tool card', function (string $action, string $status): void {
    shareInstance(SupportAgent::class, (new SupportAgent())->withTools([(new ApprovalSearchTool())->requireApproval('Search the private catalog?')]));
    fakeChatAgent(SupportAgent::class, [new ToolCall('approval', 'ApprovalSearchTool', ['query' => 'private hoodie'])]);

    try {
        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Find a hoodie')->click('Send')
            ->assertPresent('@tool-approval')
            ->assertSeeIn('@tool-approval', 'Search the private catalog?')
            ->assertSeeIn('@tool-arguments', 'private hoodie');
        $page->refresh()->assertPresent('@tool-approval');

        shareInstance(SupportAgent::class, new ApprovalResumeAgent([
            new ToolResult('approval', 'ApprovalSearchTool', ['query' => 'private hoodie'], $status === 'denied' ? 'The user declined this action.' : 'Found the private hoodie.', denied: $status === 'denied'),
        ]));

        $page->click($action)->assertMissing('@tool-approval')
            ->assertPresent("[data-tool-status={$status}]")
            ->assertSee('Continued after your decision.');
        expect($page->script("document.querySelectorAll('[data-testid=tool-card]').length"))->toBe(1);

        $page->refresh()->assertPresent("[data-tool-status={$status}]")
            ->assertSee('Continued after your decision.')
            ->click('[aria-label="ApprovalSearchTool tool call"]')
            ->assertSeeIn('@tool-result', $status === 'denied' ? 'The user declined this action.' : 'Found the private hoodie.')
            ->assertNoJavaScriptErrors();

        [, $messages] = chatTables();

        expect($messages->find()->where(['role' => 'assistant'])->count())->toBe(1);
    } finally {
        restoreShared(SupportAgent::class);
    }
})->with([['Approve', 'success'], ['Deny', 'denied']]);

it('waits for all tool decisions before continuing a batch', function (): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, (new StepSequenceAgent([
        new StepResponse('', [new ToolCall('one', 'ApprovalSearchTool', ['query' => 'first']), new ToolCall('two', 'ApprovalSearchTool', ['query' => 'second'])], FinishReason::ToolCalls, new TextUsage(10, 2), new Meta('openai', 'test')),
    ]))->withTools([new ApprovalSearchTool()]));

    try {
        $page = visit('/ai_nexus/playground/test-app.ai.agents.support-agent');
        $page->type('@composer-input', 'Two searches')->click('Send')->assertPresent('@approval-summary');
        $page->click(':nth-match([data-testid=tool-approval], 1) button:first-child');
        expect($page->script("document.querySelector('[data-testid=approval-summary] button').disabled"))->toBeTrue();
        $page->click(':nth-match([data-testid=tool-approval], 2) button:last-child');

        shareInstance(SupportAgent::class, new ApprovalResumeAgent([
            new ToolResult('one', 'ApprovalSearchTool', ['query' => 'first'], 'First search result.'),
            new ToolResult('two', 'ApprovalSearchTool', ['query' => 'second'], 'The user declined this action.', denied: true),
        ]));

        $page->click('Continue with decisions')->assertMissing('@approval-summary')
            ->assertPresent('[data-tool-status=success]')->assertPresent('[data-tool-status=denied]')
            ->assertSee('Continued after your decision.')->assertNoJavaScriptErrors();
    } finally {
        restoreShared(SupportAgent::class);
    }
});
