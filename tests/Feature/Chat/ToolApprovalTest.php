<?php
declare(strict_types=1);

use Crustum\Ai\Ai;
use Crustum\Ai\Attributes\Model;
use Crustum\Ai\Attributes\Provider;
use Crustum\Ai\Contracts\HasMiddleware;
use Crustum\Ai\PendingStep;
use Crustum\Ai\TestSuite\Capture\HttpCapture;
use Crustum\Ai\Tools\AgentTool;
use Crustum\Ai\Tools\McpTool;
use Crustum\AiNexus\Chat\ToolApprovals;
use Crustum\AiNexus\Test\Fixtures\CountedApprovalTool;
use Crustum\Mcp\Client\Primitives\Tool as McpClientTool;
use Crustum\Mcp\Client\Schema\ToolResult as McpToolResult;
use TestApp\Ai\Agents\ExtractorAgent;
use TestApp\Ai\Agents\SupportAgent;
use TestApp\Ai\Agents\WeatherAgent;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
    $this->tool = new CountedApprovalTool();
});

afterEach(function (): void {
    HttpCapture::reset();
    restoreShared(SupportAgent::class);
    restoreShared(WeatherAgent::class);
    restoreShared(ExtractorAgent::class);
});

/**
 * @param class-string $class Agent class.
 * @param \Crustum\AiNexus\Test\Fixtures\CountedApprovalTool $tool Approval tool.
 */
function approvalAgent(string $class, CountedApprovalTool $tool): string
{
    $agent = match ($class) {
        SupportAgent::class => new #[Provider('anthropic'), Model('claude-test')] class extends SupportAgent {
        },
        WeatherAgent::class => new #[Provider('anthropic'), Model('claude-test')] class extends WeatherAgent {
        },
        default => new #[Provider('anthropic'), Model('claude-test')] class extends ExtractorAgent {
        },
    };
    $agent->withTools([$tool]);
    shareInstance($class, $agent);

    return match ($class) {
        SupportAgent::class => 'test-app.ai.agents.support-agent',
        WeatherAgent::class => 'test-app.ai.agents.weather-agent',
        default => 'test-app.ai.agents.extractor-agent',
    };
}

/**
 * @param array<int, array<string, mixed>> $content Response content blocks.
 * @return mixed Response body (array or string).
 */
function approvalHttpStep(array $content, bool $streaming, string $stop = 'end_turn'): array|string
{
    if (!$streaming) {
        return [
            'id' => 'msg_approval', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test',
            'content' => $content, 'stop_reason' => $stop,
            'usage' => ['input_tokens' => 20, 'output_tokens' => 5],
        ];
    }

    $events = [
        ['type' => 'message_start', 'message' => ['id' => 'msg_approval', 'model' => 'claude-test', 'usage' => ['input_tokens' => 20, 'output_tokens' => 0]]],
    ];

    foreach ($content as $index => $block) {
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => [...$block, ...($block['type'] === 'text' ? ['text' => ''] : ['input' => ''])]];
        $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => $block['type'] === 'text'
            ? ['type' => 'text_delta', 'text' => $block['text']]
            : ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])]];
        $events[] = ['type' => 'content_block_stop', 'index' => $index];
    }

    $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop], 'usage' => ['output_tokens' => 5]];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(
        static fn(array $event): string => 'data: ' . json_encode($event) . "\n\n",
        $events,
    ));
}

/**
 * @return array<string, mixed>
 */
function approvalCall(string $id = 'call_approval', string $query = 'private'): array
{
    return ['type' => 'tool_use', 'id' => $id, 'name' => 'CountedApprovalTool', 'input' => ['query' => $query]];
}

/**
 * @param array<string, string> $decisions Decision per pending call id.
 * @return array<int, array<string, mixed>> Decoded stream parts.
 */
function resolveApproval(string $slug, string $messageId, ?string $revision = null, array $decisions = ['call_approval' => 'approve']): array
{
    [, $messages] = chatTables();

    if ($revision === null) {
        $stored = $messages->find()->where(['id' => $messageId])->firstOrFail()->get('approval');
        $revision = is_array($stored) ? (string)($stored['revision'] ?? '') : '';
    }

    ob_start();
    test()->post("/ai_nexus/api/chat/{$slug}/messages/{$messageId}/approvals", [
        'revision' => $revision, 'decisions' => $decisions,
    ]);
    test()->assertResponseOk();
    test()->assertResponseNotContains('ai-nexus-never-emitted-marker');

    $raw = (string)ob_get_clean();

    return decodeSseParts($raw);
}

it('resumes an approved execution in the original turn', function (string $class): void {
    $slug = approvalAgent($class, $this->tool);
    $streaming = $class !== ExtractorAgent::class;
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall()], $streaming, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => $streaming ? 'Finished.' : '{"name":"Ada"}']], $streaming)),
    ])]);

    sendMessage($slug, 'Run the tool');
    [, $messages, $invocations] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $toolId = (string)$invocations->find()->firstOrFail()->get('id');

    expect($paused->get('approval_state'))->toBe('pending')->and($this->tool->executions)->toBe(0);

    $parts = resolveApproval($slug, (string)$paused->get('id'));
    $saved = $messages->get($paused->get('id'));
    $tool = $invocations->find()->firstOrFail();

    expect($this->tool->executions)->toBe(1)
        ->and($saved->get('status'))->toBe('completed')
        ->and($saved->get('approval_state'))->toBeNull()
        ->and($messages->find()->where(['role' => 'assistant'])->count())->toBe(1)
        ->and($messages->find()->where(['role' => 'user'])->count())->toBe(1)
        ->and((string)$tool->get('id'))->toBe($toolId)
        ->and($tool->get('status'))->toBe('success')
        ->and($tool->get('duration_ms'))->not->toBeNull()
        ->and($saved->get('steps')[0]['tool_results'][0]['result'])->toBe('Approved result 1')
        ->and($saved->get('input_tokens'))->toBe(40)
        ->and($saved->get('output_tokens'))->toBe(10)
        ->and(chatPart($parts, 'data-ai-nexus-end')['data']['assistantMessageId'])->toBe($paused->get('id'));

    test()->get("/ai_nexus/api/conversations/{$saved->get('conversation_id')}");
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1])->toBe(chatPart($parts, 'data-ai-nexus-end')['data']['turn']['message']);
})->with([SupportAgent::class, WeatherAgent::class, ExtractorAgent::class]);

it('continues after denying a call without executing its tool', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall()], false, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => '{"name":"Declined"}']], false)),
    ])]);

    sendMessage($slug, 'Run the tool');
    [, $messages, $invocations] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    resolveApproval($slug, (string)$paused->get('id'), decisions: ['call_approval' => 'deny']);

    expect($this->tool->executions)->toBe(0)
        ->and($invocations->find()->firstOrFail()->get('status'))->toBe('denied')
        ->and($messages->get($paused->get('id'))->get('steps')[0]['tool_results'][0]['denied'])->toBeTrue()
        ->and($messages->get($paused->get('id'))->get('status'))->toBe('completed')
        ->and(count(HttpCapture::recordedRequests()))->toBe(2);
});

it('rejects replaying an already submitted decision', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall()], false, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => '{"name":"Ada"}']], false)),
    ])]);

    sendMessage($slug, 'Run the tool');
    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $revision = (string)$paused->get('approval')['revision'];
    resolveApproval($slug, (string)$paused->get('id'));

    test()->post("/ai_nexus/api/chat/{$slug}/messages/{$paused->get('id')}/approvals", [
        'revision' => $revision,
        'decisions' => ['call_approval' => 'approve'],
    ]);
    test()->assertResponseCode(409);

    expect($this->tool->executions)->toBe(1);
});

it('keeps an executed result when the next provider request fails', function (string $class): void {
    $slug = approvalAgent($class, $this->tool);
    $streaming = $class !== ExtractorAgent::class;
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall()], $streaming, 'tool_use')),
        HttpCapture::response(['error' => ['type' => 'invalid_request_error', 'message' => 'Continuation failed']], 400),
    ])]);

    sendMessage($slug, 'Run the tool');
    [, $messages, $invocations] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $revision = (string)$paused->get('approval')['revision'];
    resolveApproval($slug, (string)$paused->get('id'));

    expect($messages->get($paused->get('id'))->get('status'))->toBe('failed')
        ->and($messages->get($paused->get('id'))->get('steps')[0]['tool_results'][0]['result'])->toBe('Approved result 1')
        ->and($invocations->find()->firstOrFail()->get('status'))->toBe('success');

    test()->post("/ai_nexus/api/chat/{$slug}/messages/{$paused->get('id')}/approvals", [
        'revision' => $revision,
        'decisions' => ['call_approval' => 'approve'],
    ]);
    test()->assertResponseCode(409);

    expect($this->tool->executions)->toBe(1);
})->with([SupportAgent::class, ExtractorAgent::class]);

it('requires a complete batch of decisions before any execution', function (array $decisions): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::response(
        approvalHttpStep([approvalCall('first'), approvalCall('second')], false, 'tool_use'),
    )]);

    sendMessage($slug, 'Run two tools');
    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    test()->post("/ai_nexus/api/chat/{$slug}/messages/{$paused->get('id')}/approvals", [
        'revision' => $paused->get('approval')['revision'],
        'decisions' => $decisions,
    ]);
    test()->assertResponseCode(422);

    expect($this->tool->executions)->toBe(0)
        ->and($messages->get($paused->get('id'))->get('approval_state'))->toBe('pending')
        ->and(count(HttpCapture::recordedRequests()))->toBe(1);
})->with([
    'missing decision' => [['first' => 'approve']],
    'unknown call' => [['first' => 'approve', 'second' => 'deny', 'other' => 'approve']],
    'wildcard' => [['*' => 'approve']],
    'invalid action' => [['first' => 'edit', 'second' => 'approve']],
]);

it('keeps identical approved calls separate from a denied call', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall('first'), approvalCall('second'), approvalCall('third')], false, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => '{"name":"Done"}']], false)),
    ])]);

    sendMessage($slug, 'Run three tools');
    [, $messages, $invocations] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $ids = array_map(
        static fn($row): string => (string)$row->get('id'),
        $invocations->find()->orderBy(['id' => 'ASC'])->all()->toList(),
    );
    resolveApproval($slug, (string)$paused->get('id'), decisions: ['third' => 'approve', 'second' => 'deny', 'first' => 'approve']);

    $tools = $invocations->find()->orderBy(['id' => 'ASC'])->all()->toList();

    expect($this->tool->executions)->toBe(2)
        ->and(array_map(static fn($row): string => (string)$row->get('id'), $tools))->toBe($ids)
        ->and(array_map(static fn($row): mixed => $row->get('status'), $tools))->toBe(['success', 'denied', 'success'])
        ->and(array_map(static fn($row): mixed => $row->get('result'), $tools))->toBe(['Approved result 1', 'The user declined this action.', 'Approved result 2']);
});

it('restores another approval round on the same assistant turn', function (): void {
    $slug = approvalAgent(SupportAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall()], true, 'tool_use')),
        HttpCapture::response(approvalHttpStep([approvalCall('next_call')], true, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => 'Finished twice.']], true)),
    ])]);

    sendMessage($slug, 'Run tools');
    [, $messages, $invocations] = chatTables();
    $first = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $firstRevision = $first->get('approval')['revision'];
    resolveApproval($slug, (string)$first->get('id'));

    $second = $messages->get($first->get('id'));

    expect($second->get('approval')['revision'])->not->toBe($firstRevision);

    test()->post("/ai_nexus/api/chat/{$slug}/messages/{$first->get('id')}/approvals", [
        'revision' => $firstRevision,
        'decisions' => ['call_approval' => 'approve'],
    ]);
    test()->assertResponseCode(409);

    resolveApproval($slug, (string)$first->get('id'), decisions: ['next_call' => 'approve']);

    expect($messages->find()->where(['role' => 'error'])->all()->toList())->toBe([])
        ->and($messages->find()->where(['role' => 'assistant'])->count())->toBe(1)
        ->and(array_map(
            static fn($row): mixed => $row->get('result'),
            $invocations->find()->orderBy(['id' => 'ASC'])->all()->toList(),
        ))->toBe(['Approved result 1', 'Approved result 2'])
        ->and($messages->get($first->get('id'))->get('input_tokens'))->toBe(60);
});

it('lets conditional tools run without prompting when approval is unnecessary', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall(query: 'public')], false, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => '{"name":"Public"}']], false)),
    ])]);

    sendMessage($slug, 'Run public search');
    [, $messages] = chatTables();

    expect($this->tool->executions)->toBe(1)
        ->and($messages->find()->where(['role' => 'assistant'])->firstOrFail()->get('approval'))->toBeNull();
});

it('locks the conversation while a decision request owns the continuation', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::response(
        approvalHttpStep([approvalCall()], false, 'tool_use'),
    )]);

    sendMessage($slug, 'Run the tool');
    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $revision = $paused->get('approval')['revision'];
    $conversationId = (string)$paused->get('conversation_id');

    [$conversations] = chatTables();
    $approvals = new ToolApprovals($conversations, $messages);
    $approvals->claim((string)$paused->get('id'), ExtractorAgent::class, $revision, ['call_approval' => 'approve']);

    test()->post("/ai_nexus/api/chat/{$slug}/messages/{$paused->get('id')}/approvals", [
        'revision' => $revision, 'decisions' => ['call_approval' => 'approve'],
    ]);
    test()->assertResponseCode(409);

    test()->post("/ai_nexus/api/chat/{$slug}/send", ['message' => 'Race', 'conversation_id' => $conversationId]);
    test()->assertResponseCode(409);

    test()->delete("/ai_nexus/api/conversations/{$conversationId}");
    test()->assertResponseCode(409);

    expect($this->tool->executions)->toBe(0)
        ->and($messages->get($paused->get('id'))->get('approval_state'))->toBe('running');
});

it('rejects approving a different agents conversation', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::response(
        approvalHttpStep([approvalCall()], false, 'tool_use'),
    )]);

    sendMessage($slug, 'Run the tool');
    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    test()->post("/ai_nexus/api/chat/test-app.ai.agents.support-agent/messages/{$paused->get('id')}/approvals", [
        'revision' => $paused->get('approval')['revision'],
        'decisions' => ['call_approval' => 'approve'],
    ]);
    test()->assertResponseCode(404);

    expect($this->tool->executions)->toBe(0);
});

it('applies the dashboard gate to approval submissions', function (): void {
    denyDashboard();

    test()->post('/ai_nexus/api/chat/test-app.ai.agents.support-agent/messages/unknown/approvals', []);
    test()->assertResponseCode(403);
});

it('keeps approval replay state private after a reload', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    $this->tool->requireApproval('Confirm this private search.');
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::response(
        approvalHttpStep([approvalCall()], false, 'tool_use'),
    )]);

    sendMessage($slug, 'Run the tool');
    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    test()->get("/ai_nexus/api/conversations/{$paused->get('conversation_id')}");
    test()->assertResponseOk();

    $detail = test()->viewVariable('data');

    expect($detail['messages'][1]['approval']['requests'][0]['reason'])->toBe('Confirm this private search.')
        ->and($detail['messages'][1]['approval'])->not->toHaveKeys(['provider', 'model', 'decisions'])
        ->and((string)json_encode($detail))->not->toContain('replay_blocks', '"steps"');
});

it('preserves the intended history boundary when resuming', function (string $class, bool $remembers): void {
    $slug = approvalAgent($class, $this->tool);
    $streaming = $class !== ExtractorAgent::class;
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => $streaming ? 'Earlier answer.' : '{"name":"Earlier"}']], $streaming)),
        HttpCapture::response(approvalHttpStep([approvalCall()], $streaming, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => $streaming ? 'Finished.' : '{"name":"Done"}']], $streaming)),
    ])]);

    $conversationId = chatConversationId(sendMessage($slug, 'Earlier private question'));
    sendMessage($slug, 'Current question', $conversationId);
    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->orderBy(['id' => 'DESC'])->firstOrFail();
    resolveApproval($slug, (string)$paused->get('id'));

    $requests = HttpCapture::recordedRequests();
    $body = end($requests)->body();

    expect(str_contains($body, 'Earlier private question'))->toBe($remembers)
        ->and($body)->toContain('Current question', 'Approved result 1');
})->with([
    [SupportAgent::class, true], [WeatherAgent::class, false], [ExtractorAgent::class, false],
]);

it('requires approval before invoking an AgentTool child', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    $child = new WeatherAgent();
    WeatherAgent::fake(['Child result.']);
    $agent = new #[Provider('anthropic'), Model('claude-test')] class extends ExtractorAgent {
    };
    $agent->withTools([(new AgentTool($child))->requireApproval('Delegate this task?')]);
    shareInstance(ExtractorAgent::class, $agent);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([['type' => 'tool_use', 'id' => 'child', 'name' => 'WeatherAgent', 'input' => ['task' => 'Check weather']]], false, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => '{"name":"Child finished"}']], false)),
    ])]);

    sendMessage($slug, 'Delegate the task');
    WeatherAgent::assertNeverPrompted();

    [, $messages, $invocations] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    resolveApproval($slug, (string)$paused->get('id'), decisions: ['child' => 'approve']);

    WeatherAgent::assertPrompted('Check weather');

    expect($invocations->find()->firstOrFail()->get('result'))->toBe('Child result.');
});

it('resumes an SDK MCP client wrapper only after approval', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    $remote = new class extends McpClientTool {
        /**
         * @var int
         */
        public int $calls = 0;

        public function __construct()
        {
            parent::__construct(null, 'inventory', null, 'Read inventory', [], null, [], null);
        }

        /** @param array<string, mixed> $arguments Tool arguments. */
        public function call(array $arguments = []): McpToolResult
        {
            $this->calls++;

            return new McpToolResult([], false, ['stock' => 12]);
        }
    };
    $agent = new #[Provider('anthropic'), Model('claude-test')] class extends ExtractorAgent {
    };
    $agent->withTools([(new McpTool($remote))->requireApproval('Read remote inventory?')]);
    shareInstance(ExtractorAgent::class, $agent);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([['type' => 'tool_use', 'id' => 'remote', 'name' => 'mcp_tools_inventory', 'input' => []]], false, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => '{"name":"Inventory"}']], false)),
    ])]);

    sendMessage($slug, 'Read inventory');

    expect($remote->calls)->toBe(0);

    [, $messages, $invocations] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    resolveApproval($slug, (string)$paused->get('id'), decisions: ['remote' => 'approve']);

    expect($remote->calls)->toBe(1)
        ->and($invocations->find()->firstOrFail()->get('result'))->toBe('{"stock":12}');
});

it('pins the saved provider and model during approval continuation', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall()], false, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => '{"name":"Done"}']], false)),
    ])]);

    sendMessage($slug, 'Run the tool', extra: ['model' => 'selected-model']);
    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    $plain = new CountedApprovalTool();
    $plainAgent = new #[Provider('anthropic'), Model('claude-test')] class extends ExtractorAgent {
    };
    $plainAgent->withTools([$plain]);
    shareInstance(ExtractorAgent::class, $plainAgent);

    resolveApproval($slug, (string)$paused->get('id'));

    $requests = HttpCapture::recordedRequests();

    expect(end($requests)->json('model'))->toBe('selected-model')
        ->and($messages->get($paused->get('id'))->get('status'))->toBe('completed');
});

it('checkpoints results before application continuation middleware can fail', function (): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::response(
        approvalHttpStep([approvalCall()], false, 'tool_use'),
    )]);

    sendMessage($slug, 'Run the tool');
    [, $messages, $invocations] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    $failing = new #[Provider('anthropic'), Model('claude-test')] class extends ExtractorAgent implements HasMiddleware {
        /** @return array<int, mixed> */
        public function middleware(): array
        {
            return [static fn(PendingStep $step): mixed => throw new RuntimeException('Application middleware failed')];
        }
    };
    $failing->withTools([$this->tool]);
    shareInstance(ExtractorAgent::class, $failing);

    resolveApproval($slug, (string)$paused->get('id'));

    expect($messages->get($paused->get('id'))->get('steps')[0]['tool_results'][0]['result'])->toBe('Approved result 1')
        ->and($invocations->find()->firstOrFail()->get('status'))->toBe('success')
        ->and($messages->find()->where(['role' => 'error'])->firstOrFail()->get('content'))->toBe('Application middleware failed')
        ->and(count(HttpCapture::recordedRequests()))->toBe(1);
});

it('merges cited sources across approval continuation', function (string $decision, bool $fails): void {
    $slug = approvalAgent(ExtractorAgent::class, $this->tool);
    $cited = static fn(string $url): array => ['type' => 'text', 'text' => '{"name":"Ada"}', 'citations' => [
        ['type' => 'web_search_result_location', 'url' => $url, 'title' => $url === 'https://example.com/first' ? 'First source' : 'Next source'],
    ]];

    $definitions = [HttpCapture::response(approvalHttpStep([$cited('https://example.com/first'), approvalCall()], false, 'tool_use'))];

    if ($fails) {
        $definitions[] = HttpCapture::response(['error' => ['message' => 'Continuation failed']], 400);
    } else {
        $definitions[] = HttpCapture::response(approvalHttpStep([$cited('https://example.com/next')], false));
    }

    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence($definitions)]);

    sendMessage($slug, 'Find Ada');

    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $response = resolveApproval($slug, (string)$paused->get('id'), decisions: ['call_approval' => $decision]);
    $message = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect(array_column($message['sources'], 'title'))->toBe($fails ? ['First source'] : ['First source', 'Next source'])
        ->and($message['id'])->toBe($paused->get('id'))
        ->and($this->tool->executions)->toBe($decision === 'approve' ? 1 : 0);

    test()->get('/ai_nexus/api/conversations/' . $paused->get('conversation_id'));
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1]['sources'])->toBe($message['sources']);
})->with([['approve', false], ['deny', false], ['approve', true]]);

it('replaces the terminal reason when an approval turn continues', function (string $class, string $decision, string $stop, ?string $reason): void {
    $slug = approvalAgent($class, $this->tool);
    $streaming = $class === SupportAgent::class;

    $definitions = [HttpCapture::response(approvalHttpStep([approvalCall()], $streaming, 'tool_use'))];

    if ($reason === null) {
        $definitions[] = HttpCapture::response(['error' => ['message' => 'Continuation failed']], 400);
    } else {
        $definitions[] = HttpCapture::response(
            approvalHttpStep([['type' => 'text', 'text' => $streaming ? 'Continued.' : '{"name":"Ada"}']], $streaming, $stop),
        );
    }

    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence($definitions)]);

    $pausedResponse = sendMessage($slug, 'Run the tool');

    [, $messages] = chatTables();
    $paused = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    expect(chatPart($pausedResponse, 'data-ai-nexus-end')['data']['turn']['message']['finish_reason'])->toBe('tool_calls')
        ->and($paused->get('status'))->toBe('paused');

    $response = resolveApproval($slug, (string)$paused->get('id'), decisions: ['call_approval' => $decision]);
    $message = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect($message['id'])->toBe($paused->get('id'))
        ->and($message['finish_reason'] ?? null)->toBe($reason)
        ->and($message['status'])->toBe($reason === null ? 'failed' : 'completed');

    test()->get('/ai_nexus/api/conversations/' . $paused->get('conversation_id'));
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1])->toBe($message);
})->with([SupportAgent::class, ExtractorAgent::class])->with(['approve', 'deny'])->with([
    ['end_turn', 'stop'],
    ['max_tokens', 'length'],
    ['refusal', 'content_filter'],
    ['failure', null],
]);

it('appends inspector steps across repeated approvals without replacing earlier model timing', function (string $decision, string $class): void {
    $streaming = $class === SupportAgent::class;
    $slug = approvalAgent($class, $this->tool);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(approvalHttpStep([approvalCall('first')], $streaming, 'tool_use')),
        HttpCapture::response(approvalHttpStep([approvalCall('second')], $streaming, 'tool_use')),
        HttpCapture::response(approvalHttpStep([['type' => 'text', 'text' => $streaming ? 'Finished.' : '{"name":"Ada"}']], $streaming)),
    ])]);

    $first = chatPart(sendMessage($slug, 'Search'), 'data-ai-nexus-end')['data']['turn'];

    [, $messages] = chatTables();
    $message = $messages->find()->where(['id' => $first['message']['id']])->firstOrFail();

    $second = chatPart(resolveApproval($slug, (string)$message->get('id'), decisions: ['first' => $decision]), 'data-ai-nexus-end')['data']['turn'];
    $fresh = $messages->get($message->get('id'));
    $third = chatPart(resolveApproval($slug, (string)$fresh->get('id'), decisions: ['second' => $decision]), 'data-ai-nexus-end')['data']['turn'];
    $steps = $third['message']['step_details'];

    expect(array_column($steps, 'number'))->toBe([1, 2, 3])
        ->and($third['message']['id'])->toBe($first['message']['id'])
        ->and($steps[0]['model_duration_ms'])->toBe($first['message']['step_details'][0]['model_duration_ms'])
        ->and($steps[1]['model_duration_ms'])->toBe($second['message']['step_details'][1]['model_duration_ms'])
        ->and($steps[0]['tools'][0]['status'])->toBe($decision === 'approve' ? 'success' : 'denied')
        ->and($steps[1]['tools'][0]['status'])->toBe($decision === 'approve' ? 'success' : 'denied')
        ->and($third['tool_invocations'])->toHaveCount(2)
        ->and($third['message']['usage']['input_tokens'])->toBe(60);

    test()->get('/ai_nexus/api/conversations/' . $message->get('conversation_id'));
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1])->toBe($third['message']);
})->with(['approve', 'deny'])->with([SupportAgent::class, ExtractorAgent::class]);
