<?php
declare(strict_types=1);

use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;
use Crustum\Ai\Ai;
use Crustum\Ai\Contracts\Providers\TextProvider;
use Crustum\Ai\Event\InvokingTool;
use Crustum\Ai\Event\StreamingAgent;
use Crustum\Ai\Event\ToolFailed;
use Crustum\Ai\Exception\RateLimitedException;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Messages\ToolResultMessage;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\TextResponse;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\Ai\Streaming\Event\ProviderToolEvent;
use Crustum\Ai\Streaming\Event\ReasoningDelta;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Streaming\Event\ToolCall as ToolCallEvent;
use Crustum\Ai\Tools\AgentTool;
use Crustum\AiNexus\Chat\AttachmentStore;
use Crustum\AiNexus\Chat\MessageHistory;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;
use Crustum\AiNexus\Model\Table\AiNexusMessagesTable;
use Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable;
use Crustum\AiNexus\Test\Fixtures\InterruptedAnswerAgent;
use Crustum\AiNexus\Test\Fixtures\StepSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StreamSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StringableResultTool;
use Crustum\AiNexus\Test\Fixtures\StructuredFailoverAgent;
use Psr\Log\AbstractLogger;
use TestApp\Ai\Agents\ExtractorAgent;
use TestApp\Ai\Agents\FlakyToolAgent;
use TestApp\Ai\Agents\SupportAgent;
use TestApp\Ai\Agents\WeatherAgent;
use TestApp\Ai\Tools\BrokenLedgerTool;
use TestApp\Ai\Tools\SearchProductsTool;

use function Cake\Database\Expression\equals;
use function Cake\Database\Expression\notEquals;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

function turnMessages(): AiNexusMessagesTable
{
    [, $messages] = chatTables();

    return $messages;
}

function turnInvocations(): AiNexusToolInvocationsTable
{
    [, , $invocations] = chatTables();

    return $invocations;
}

function soleMessage(array $conditions): AiNexusMessage
{
    $rows = turnMessages()->find()->where($conditions)->all()->toList();

    expect($rows)->toHaveCount(1);

    return $rows[0];
}

it('records tool executions in the active worker request container', function (): void {
    $calls = 0;
    fakeChatAgent(SupportAgent::class, function () use (&$calls): ToolCall|string {
        $calls++;

        return $calls % 2 === 1
            ? new ToolCall('worker-call', 'SearchProductsTool', ['query' => 'hoodie'])
            : 'Found matches.';
    });

    invokeChat(SupportAgent::class, 'First search');
    invokeChat(SupportAgent::class, 'Second search');

    $assistants = turnMessages()->find()->where(['role' => 'assistant'])->orderBy(['id' => 'ASC'])->all()->toList();
    $tools = turnInvocations()->find()->orderBy(['id' => 'ASC'])->all()->toList();
    $secondObservations = $assistants[1]->get('step_observations');
    $secondToolIds = [];

    foreach (is_array($secondObservations) ? $secondObservations : [] as $observation) {
        foreach (is_array($observation['tool_ids'] ?? null) ? $observation['tool_ids'] : [] as $id) {
            $secondToolIds[] = $id;
        }
    }

    expect($assistants)->toHaveCount(2)
        ->and($tools)->toHaveCount(2)
        ->and($tools[0]->get('message_id'))->toBe($assistants[0]->get('id'))
        ->and($tools[1]->get('message_id'))->toBe($assistants[1]->get('id'))
        ->and($tools[0]->get('message_id'))->not->toBe($tools[1]->get('message_id'))
        ->and($assistants[1]->get('steps'))->toHaveCount(2)
        ->and($secondObservations)->toHaveCount(2)
        ->and($secondToolIds)->toBe([$tools[1]->get('id')]);
});

function turnHistory(string $conversationId): array
{
    [, $messages] = chatTables();

    return (new MessageHistory($messages, new AttachmentStore()))->for($conversationId);
}

it('stores a completed turn with inclusive usage and ordered display parts', function (): void {
    fakeChatAgent(SupportAgent::class, [
        new TextResponse(
            'Counted.',
            new TextUsage(inputTokens: 100, outputTokens: 20, cacheReadInputTokens: 30, reasoningTokens: 5),
            new Meta('openai', 'chosen-model'),
        ),
    ]);

    recordTurn();

    $assistant = soleMessage(['role' => 'assistant']);

    expect($assistant->get('content'))->toBe('Counted.')
        ->and($assistant->get('status'))->toBe('completed')
        ->and($assistant->get('input_tokens'))->toBe(100)
        ->and($assistant->get('output_tokens'))->toBe(20)
        ->and($assistant->get('usage')['cache_read_input_tokens'])->toBe(30)
        ->and($assistant->get('usage')['cache_write_input_tokens'])->toBeNull()
        ->and($assistant->get('steps'))->toHaveCount(1)
        ->and($assistant->get('parts'))->toBe([['id' => 'part-0', 'type' => 'text', 'text' => 'Counted.']]);
});

it('replays each text and tool step in the order the model produced them', function (): void {
    fakeChatAgent(SupportAgent::class);
    $agent = new StepSequenceAgent([
        new StepResponse('First search.', [new ToolCall('one', 'SearchProductsTool', ['query' => 'hoodie'])], FinishReason::ToolCalls, new TextUsage(), new Meta('openai', 'test')),
        new StepResponse('Second search.', [new ToolCall('two', 'SearchProductsTool', ['query' => 'scarf'])], FinishReason::ToolCalls, new TextUsage(), new Meta('openai', 'test')),
        new StepResponse('Both available.', [], FinishReason::Stop, new TextUsage(), new Meta('openai', 'test')),
    ]);

    recordTurn(instances: [SupportAgent::class => $agent]);

    $assistant = soleMessage(['role' => 'assistant']);
    $history = turnHistory((string)$assistant->get('conversation_id'));

    expect($history)->toHaveCount(6)
        ->and($history[1])->toBeInstanceOf(AssistantMessage::class)
        ->and($history[1]->content)->toBe('First search.')
        ->and($history[2])->toBeInstanceOf(ToolResultMessage::class)
        ->and($history[2]->toolResults->first()->id)->toBe('one')
        ->and($history[3]->content)->toBe('Second search.')
        ->and($history[4]->toolResults->first()->id)->toBe('two')
        ->and($history[5]->content)->toBe('Both available.')
        ->and(array_column($assistant->get('parts'), 'type'))->toBe(['text', 'tool', 'text', 'tool', 'text']);
});

it('keeps reasoning from the SDK stream on the persisted turn', function (): void {
    fakeChatAgent(SupportAgent::class, [AgentResponse::fakeWithReasoning('Check the catalog.', 'In stock.')]);

    recordTurn();

    $assistant = soleMessage(['role' => 'assistant']);

    expect($assistant->get('meta')['reasoning'])->toBe('Check the catalog.')
        ->and(array_column($assistant->get('parts'), 'type'))->toBe(['reasoning', 'text']);
});

it('keeps the user message without inventing an assistant when the provider fails immediately', function (): void {
    fakeChatAgent(SupportAgent::class, [fn(): never => throw new RuntimeException('Provider unavailable')]);

    recordTurn();

    $roles = turnMessages()->find()->orderBy(['id' => 'ASC'])->all()->toList();

    expect(array_map(static fn($row): mixed => $row->get('role'), $roles))->toBe(['user', 'error'])
        ->and(soleMessage(['role' => 'error'])->get('content'))->toBe('Provider unavailable');
});

it('retains successful work before a later tool fails', function (): void {
    $agent = (new SupportAgent())->withTools([new SearchProductsTool(), new BrokenLedgerTool()]);

    fakeChatAgent(SupportAgent::class, [
        new ToolCall('search', 'SearchProductsTool', ['query' => 'hoodie']),
        new ToolCall('broken', 'BrokenLedgerTool', ['entry' => '42']),
        'The ledger is unavailable.',
    ]);

    recordTurn(instances: [SupportAgent::class => $agent]);

    $assistant = soleMessage(['role' => 'assistant']);
    $history = turnHistory((string)$assistant->get('conversation_id'));

    expect($assistant->get('status'))->toBe(sdkRecoversToolFailures() ? 'completed' : 'failed')
        ->and($assistant->get('steps'))->toHaveCount(sdkRecoversToolFailures() ? 3 : 2)
        ->and($assistant->get('steps')[0]['tool_results'][0]['id'])->toBe('search')
        ->and(turnMessages()->find()->where(['role' => 'error'])->count())->toBe(sdkRecoversToolFailures() ? 0 : 1)
        ->and(turnInvocations()->find()->orderBy(['id' => 'ASC'])->all()->map(
            static fn($row): mixed => $row->get('status'),
        )->toList())->toBe(['success', 'error'])
        ->and($history[4]->toolResults->first()->result)->toContain(sdkRecoversToolFailures() ? 'The tool call failed: Ledger service unavailable' : 'may or may not have run');
});

it('correlates repeated identical calls without confusing execution and model IDs', function (): void {
    fakeChatAgent(SupportAgent::class);

    recordTurn(instances: [SupportAgent::class => new StepSequenceAgent([
        new StepResponse('', [new ToolCall('one', 'SearchProductsTool', ['query' => 'hoodie']), new ToolCall('two', 'SearchProductsTool', ['query' => 'hoodie'])], FinishReason::ToolCalls, new TextUsage(), new Meta('openai', 'test')),
        new StepResponse('Done.', [], FinishReason::Stop, new TextUsage(), new Meta('openai', 'test')),
    ])]);

    $tools = turnInvocations()->find()->orderBy(['id' => 'ASC'])->all()->toList();

    expect($tools)->toHaveCount(2)
        ->and(array_map(static fn($row): mixed => $row->get('tool_call_id'), $tools))->toBe(['one', 'two'])
        ->and(array_unique(array_map(static fn($row): mixed => $row->get('tool_invocation_id'), $tools)))->toHaveCount(2)
        ->and($tools[0]->get('tool_invocation_id'))->not->toBe('one')
        ->and(array_map(static fn($row): mixed => $row->get('provider'), $tools))->toBe(['openrouter', 'openrouter']);
});

it('correlates stringable tool results with their execution', function (): void {
    $agent = (new SupportAgent())->withTools([new StringableResultTool()]);

    fakeChatAgent(SupportAgent::class, [new ToolCall('stringable-call', 'StringableResultTool', []), 'Done.']);

    $parts = invokeChat(SupportAgent::class, 'Check stock', instances: [SupportAgent::class => $agent])['parts'];

    expect(turnInvocations()->find()->count())->toBe(1);

    $tool = turnInvocations()->find()->firstOrFail();
    $assistant = soleMessage(['role' => 'assistant']);
    $turn = chatPart($parts, 'data-ai-nexus-end')['data']['turn'];

    expect($tool->get('tool_call_id'))->toBe('stringable-call')
        ->and($tool->get('tool_invocation_id'))->not->toBeNull()->not->toBe('stringable-call')
        ->and($tool->get('duration_ms'))->not->toBeNull()
        ->and($tool->get('result'))->toBe('Hoodie stock: 12.')
        ->and($tool->get('status'))->toBe('success')
        ->and($tool->get('message_id'))->toBe($assistant->get('id'))
        ->and(array_column(array_filter($assistant->get('parts'), static fn(array $part): bool => $part['type'] === 'tool'), 'tool_invocation_id'))->toBe([(string)$tool->get('id')])
        ->and($turn['tool_invocations'])->toHaveCount(1)
        ->and($turn['tool_invocations'][0]['result'])->toBe($tool->get('result'))
        ->and($turn['tool_invocations'][0]['duration_ms'])->toBe($tool->get('duration_ms'))
        ->and($assistant->get('steps')[0]['tool_results'][0]['result'])->toBe($tool->get('result'));

    test()->get('/ai_nexus/api/conversations/' . $assistant->get('conversation_id'));
    test()->assertResponseOk();

    $reload = test()->viewVariable('data');

    expect($reload['tool_invocations'])->toBe($turn['tool_invocations'])
        ->and($reload['messages'][1])->toBe($turn['message']);
});

it('does not retain listeners or observations across repeated sends', function (): void {
    fakeChatAgent(SupportAgent::class, [
        new ToolCall('one', 'SearchProductsTool', ['query' => 'hoodie']),
        'First.',
        new ToolCall('two', 'SearchProductsTool', ['query' => 'scarf']),
        'Second.',
    ]);

    $calls = 0;
    $listener = function (InvokingTool $event) use (&$calls): void {
        $calls++;
    };
    EventManager::instance()->on(InvokingTool::eventName(), $listener);

    try {
        $before = count(EventManager::instance()->listeners(InvokingTool::eventName()));
        recordTurn('First');
        recordTurn('Second');

        expect(count(EventManager::instance()->listeners(InvokingTool::eventName())))->toBe($before)
            ->and($calls)->toBe(2)
            ->and(turnMessages()->find()->where(['role' => 'assistant'])->count())->toBe(2)
            ->and(turnInvocations()->find()->count())->toBe(2)
            ->and(turnInvocations()->find()->all()->toList())->toHaveCount(2);
    } finally {
        EventManager::instance()->off(InvokingTool::eventName(), $listener);
    }
});

it('ignores agent activity after the recording scope closes', function (): void {
    fakeChatAgent(SupportAgent::class, ['Inside.']);

    recordTurn();

    $before = turnInvocations()->find()->count();

    SupportAgent::fake([new ToolCall('outside', 'SearchProductsTool', ['query' => 'private']), 'Outside.']);
    (new SupportAgent())->prompt('Outside Nexus');

    expect(turnInvocations()->find()->count())->toBe($before)
        ->and(turnMessages()->find()->count())->toBe(2);
});

it('keeps nested agents from changing root provider announcements or tool rows', function (): void {
    $agent = (new SupportAgent())->withTools([new AgentTool(new WeatherAgent())]);

    fakeChatAgent(SupportAgent::class, [new ToolCall('child', 'WeatherAgent', ['task' => 'Weather']), 'Bring an umbrella.']);
    WeatherAgent::fake([new ToolCall('weather', 'GetWeatherTool', ['city' => 'Tbilisi']), 'Rain.']);

    $emitter = recordTurn(instances: [SupportAgent::class => $agent]);

    expect(turnInvocations()->find()->count())->toBe(1)
        ->and(turnInvocations()->find()->firstOrFail()->get('name'))->toBe('WeatherAgent')
        ->and(turnInvocations()->find()->firstOrFail()->get('status'))->toBe('success')
        ->and(array_filter($emitter->written(), static fn(string $part): bool => str_contains($part, 'data-ai-nexus-provider')))->toHaveCount(1);
});

it('records structured output through the undecorated single shot path', function (): void {
    fakeChatAgent(ExtractorAgent::class, [['name' => 'Ada', 'email' => 'ada@example.com']]);

    recordTurn('Extract Ada', agentClass: ExtractorAgent::class);

    expect(soleMessage(['role' => 'assistant'])->get('meta')['structured'])->toBe(['name' => 'Ada', 'email' => 'ada@example.com']);
});

it('retains partial text and reasoning when an error event becomes an exception', function (): void {
    fakeChatAgent(SupportAgent::class);

    recordTurn(instances: [SupportAgent::class => new StreamSequenceAgent([
        new ReasoningDelta('r1', 'reason', 'Thinking...', time()),
        new TextDelta('t1', 'text', 'Partial answer', time()),
        new Error('e1', 'overloaded', 'Provider stopped', false, time()),
    ])]);

    $assistant = soleMessage(['role' => 'assistant']);

    expect($assistant->get('status'))->toBe('failed')
        ->and($assistant->get('content'))->toBe('Partial answer')
        ->and($assistant->get('input_tokens'))->toBeNull()
        ->and($assistant->get('usage'))->toBe([])
        ->and($assistant->get('meta')['reasoning'])->toBe('Thinking...')
        ->and(array_column($assistant->get('parts'), 'type'))->toBe(['reasoning', 'text'])
        ->and(turnMessages()->find()->where(['role' => 'error'])->count())->toBe(1)
        ->and(soleMessage(['role' => 'error'])->get('content'))->toBe('Provider stopped')
        ->and(soleMessage(['role' => 'error'])->get('metadata')['stream_error']['type'])->toBe('overloaded');
});

it('retains an unfinished model call without claiming it executed', function (): void {
    fakeChatAgent(SupportAgent::class);

    recordTurn(instances: [SupportAgent::class => new StreamSequenceAgent([
        new ToolCallEvent('tc', new ToolCall('unfinished', 'SearchProductsTool', ['query' => 'hoodie']), time()),
        new Error('e1', 'overloaded', 'Provider stopped', false, time()),
    ])]);

    $tools = turnInvocations()->find()->all()->toList();

    expect($tools)->toHaveCount(1)
        ->and($tools[0]->get('status'))->toBe('error')
        ->and($tools[0]->get('tool_call_id'))->toBe('unfinished')
        ->and($tools[0]->get('tool_invocation_id'))->toBeNull()
        ->and(soleMessage(['role' => 'assistant'])->get('parts')[0]['tool_invocation_id'])->toBe((string)$tools[0]->get('id'));
});

it('replays unfinished answer text after a completed tool step', function (string $partial): void {
    fakeChatAgent(SupportAgent::class);

    $agent = new InterruptedAnswerAgent($partial);

    recordTurn(instances: [SupportAgent::class => $agent]);

    $assistant = soleMessage(['role' => 'assistant']);
    $history = turnHistory((string)$assistant->get('conversation_id'));

    expect($assistant->get('status'))->toBe('failed')
        ->and($assistant->get('content'))->toBe("Searching.\n\n" . $partial)
        ->and($history)->toHaveCount(4)
        ->and($history[1]->content)->toBe('Searching.')
        ->and($history[2])->toBeInstanceOf(ToolResultMessage::class)
        ->and($history[2]->toolResults->first()->successful())->toBeTrue()
        ->and($history[3]->content)->toBe($partial)
        ->and($assistant->get('input_tokens'))->toBe(10);

    recordTurn('Continue', (string)$assistant->get('conversation_id'), instances: [SupportAgent::class => $agent]);

    $latest = turnMessages()->find()->where(['role' => 'assistant'])->orderBy(['id' => 'DESC'])->firstOrFail();

    expect($latest->get('content'))->toBe('Continuing: ' . $partial);
})->with(['The hoodie stock is', 'Searching.']);

it('does not guess which identical unanswered model call matches a failed execution', function (): void {
    $listener = static function (ToolFailed $event): never {
        throw $event->exception;
    };
    EventManager::instance()->on(ToolFailed::eventName(), $listener);

    fakeChatAgent(SupportAgent::class);

    $agent = (new StepSequenceAgent([
        new StepResponse('', [new ToolCall('one', 'BrokenLedgerTool', ['entry' => '42']), new ToolCall('two', 'BrokenLedgerTool', ['entry' => '42'])], FinishReason::ToolCalls, new TextUsage(), new Meta('openai', 'test')),
    ]))->withTools([new BrokenLedgerTool()]);

    try {
        recordTurn(instances: [SupportAgent::class => $agent]);
    } finally {
        EventManager::instance()->off(ToolFailed::eventName(), $listener);
    }

    $executions = turnInvocations()->find()->where(['tool_call_id' => equals(null)])->all()->toList();

    expect($executions)->toHaveCount(1)
        ->and($executions[0]->get('status'))->toBe('error')
        ->and($executions[0]->get('tool_call_id'))->toBeNull();

    $calls = turnInvocations()->find()->where(['tool_call_id' => notEquals(null)])->all()->toList();

    expect(array_map(static fn($row): mixed => $row->get('tool_call_id'), $calls))->toBe(['one', 'two'])
        ->and(turnInvocations()->find()->where(['status' => 'success'])->count())->toBe(0);
});

it('keeps repeated failed executions distinct when the SDK returns their results', function (): void {
    fakeChatAgent(SupportAgent::class);

    $agent = (new StepSequenceAgent([
        new StepResponse('', [new ToolCall('one', 'BrokenLedgerTool', ['entry' => '42']), new ToolCall('two', 'BrokenLedgerTool', ['entry' => '42'])], FinishReason::ToolCalls, new TextUsage(), new Meta('openai', 'test')),
        new StepResponse('The ledger is unavailable.', [], FinishReason::Stop, new TextUsage(), new Meta('openai', 'test')),
    ]))->withTools([new BrokenLedgerTool()]);

    recordTurn(instances: [SupportAgent::class => $agent]);

    $executions = turnInvocations()->find()->where(['tool_invocation_id' => notEquals(null)])->orderBy(['id' => 'ASC'])->all()->toList();

    expect(array_map(static fn($row): mixed => $row->get('tool_call_id'), $executions))->toBe(sdkRecoversToolFailures() ? ['one', 'two'] : [null])
        ->and(array_values(array_unique(array_map(static fn($row): mixed => $row->get('error'), $executions))))->toBe(['Ledger service unavailable']);

    if (sdkRecoversToolFailures()) {
        $assistant = soleMessage(['role' => 'assistant']);

        expect(turnInvocations()->find()->count())->toBe(2)
            ->and(array_column($assistant->get('parts'), 'tool_invocation_id'))->toBe(array_map(static fn($row): mixed => $row->get('id'), $executions))
            ->and(array_column($assistant->get('steps')[0]['tool_results'], 'failed'))->toBe([true, true])
            ->and($assistant->get('content'))->toBe('The ledger is unavailable.');
    }
});

it('retains a successful tool result when another tool in the same step throws', function (): void {
    fakeChatAgent(SupportAgent::class);

    $agent = new StepSequenceAgent([
        new StepResponse('Checking.', [new ToolCall('search', 'SearchProductsTool', ['query' => 'hoodie']), new ToolCall('broken', 'BrokenLedgerTool', ['entry' => '42'])], FinishReason::ToolCalls, new TextUsage(), new Meta('openai', 'test')),
    ]);
    $agent = $agent->withTools([new SearchProductsTool(), new BrokenLedgerTool()]);

    recordTurn(instances: [SupportAgent::class => $agent]);

    $assistant = soleMessage(['role' => 'assistant']);
    $results = turnHistory((string)$assistant->get('conversation_id'))[2]->toolResults->toList();

    expect($assistant->get('steps'))->toHaveCount(1)
        ->and($results[0]->id)->toBe('search')
        ->and($results[0]->failed)->toBeFalse()
        ->and($results[1]->id)->toBe('broken')
        ->and($results[1]->failed)->toBeTrue()
        ->and(soleMessage(['role' => 'assistant'])->get('id'))->not->toBeEmpty();

    $search = turnInvocations()->find()->where(['tool_call_id' => 'search'])->firstOrFail();

    expect($search->get('status'))->toBe('success');
});

it('records rejected unknown tools without inventing execution IDs', function (): void {
    fakeChatAgent(SupportAgent::class, [new ToolCall('missing', 'UnavailableTool', []), 'Cannot run that.']);

    recordTurn();

    $tool = turnInvocations()->find()->firstOrFail();

    expect($tool->get('tool_call_id'))->toBe('missing')
        ->and($tool->get('tool_invocation_id'))->toBeNull()
        ->and($tool->get('status'))->toBe('error')
        ->and($tool->get('error'))->not->toBeEmpty()
        ->and(soleMessage(['role' => 'assistant'])->get('status'))->toBe('failed');
});

it('keeps provider identities separate when provider tools reuse an item ID', function (): void {
    fakeChatAgent(SupportAgent::class);

    recordTurn(instances: [SupportAgent::class => new StreamSequenceAgent([
        new ProviderToolEvent('p1', 'same', 'web_search_call', [], 'completed', time(), 'openai'),
        new ProviderToolEvent('p2', 'same', 'server_tool_use', ['name' => 'web_search'], 'started', time(), 'anthropic'),
        new Error('e1', 'overloaded', 'Provider stopped', false, time()),
    ])]);

    $tools = turnInvocations()->find()->orderBy(['id' => 'ASC'])->all()->toList();

    expect($tools)->toHaveCount(2)
        ->and(array_map(static fn($row): mixed => $row->get('provider'), $tools))->toBe(['openai', 'anthropic'])
        ->and(array_map(static fn($row): mixed => $row->get('status'), $tools))->toBe(['success', 'error'])
        ->and(array_map(static fn($row): mixed => $row->get('tool_invocation_id'), $tools))->toBe([null, null]);

    $assistant = soleMessage(['role' => 'assistant']);

    expect(array_unique(array_map(
        static fn($row): mixed => $row->get('message_id'),
        $tools,
    )))->toBe([(string)$assistant->get('id')]);
});

it('joins text blocks within a provider step without inserting paragraph breaks', function (): void {
    fakeChatAgent(SupportAgent::class);

    recordTurn(instances: [SupportAgent::class => new StreamSequenceAgent([
        new TextDelta('t1', 'block-one', 'The answer ', time()),
        new TextDelta('t2', 'block-two', 'is 42.', time()),
    ], new StepResponse('The answer is 42.', [], FinishReason::Stop, new TextUsage(), new Meta('openai', 'test')))]);

    expect(soleMessage(['role' => 'assistant'])->get('content'))->toBe('The answer is 42.');
});

it('resets the recording scope after a failure before the next send', function (): void {
    fakeChatAgent(SupportAgent::class, fn(string $prompt): string => $prompt === 'Fail' ? throw new RuntimeException('Unavailable') : 'Recovered.');

    recordTurn('Fail');
    recordTurn('Recover');

    expect(turnMessages()->find()->where(['role' => 'error'])->count())->toBe(1)
        ->and(soleMessage(['role' => 'assistant'])->get('content'))->toBe('Recovered.')
        ->and(turnMessages()->find()->where(['role' => 'assistant'])->count())->toBe(1);
});

it('passes only prior turns to a conversational agent without accessing SDK storage', function (): void {
    $queries = [];
    $logger = new class ($queries) extends AbstractLogger {
        /**
         * @param array<int, string> $queries Collected query strings.
         */
        public function __construct(public array &$queries)
        {
        }

        /**
         * @param mixed $level Log level.
         * @param string|\Stringable $message Log message.
         * @param array<array-key, mixed> $context Log context.
         * @return void
         */
        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->queries[] = (string)$message;
        }
    };
    $driver = ConnectionManager::get('test')->getDriver();
    $driver->setLogger($logger);
    $driver->enableQueryLogging(true);

    $history = [];
    $listener = function (StreamingAgent $event) use (&$history): void {
        $history[] = [...$event->prompt->agent->messages()];
    };
    EventManager::instance()->on(StreamingAgent::eventName(), $listener);

    $prompts = [];

    try {
        fakeChatAgent(SupportAgent::class, function (string $prompt) use (&$prompts): string {
            $prompts[] = $prompt;

            return 'Answer.';
        });

        recordTurn('First');

        [$conversations] = chatTables();
        recordTurn('Second', (string)$conversations->find()->firstOrFail()->get('id'));

        expect($history[0])->toBe([])
            ->and(array_column($history[1], 'content'))->toBe(['First', 'Answer.'])
            ->and($prompts)->toBe(['First', 'Second'])
            ->and(implode("\n", $queries))->not->toContain('agent_conversations')
            ->not->toContain('agent_conversation_messages');
    } finally {
        $driver->enableQueryLogging(false);
        EventManager::instance()->off(StreamingAgent::eventName(), $listener);
    }
});

it('keeps stateless turns independent in the same stored conversation', function (): void {
    $prompts = [];
    $listener = function (StreamingAgent $event) use (&$prompts): void {
        $prompts[] = $event->prompt->agent;
    };
    EventManager::instance()->on(StreamingAgent::eventName(), $listener);

    try {
        fakeChatAgent(WeatherAgent::class, ['Sunny.', 'Rain.']);

        recordTurn('First', agentClass: WeatherAgent::class);

        [$conversations] = chatTables();
        recordTurn('Second', (string)$conversations->find()->firstOrFail()->get('id'), WeatherAgent::class);

        expect($prompts)->toHaveCount(2)
            ->and($prompts[0]->wrapped())->toBeInstanceOf(WeatherAgent::class)
            ->and($prompts[1]->wrapped())->toBeInstanceOf(WeatherAgent::class)
            ->and($prompts[0]->messages())->toBe([])
            ->and($prompts[1]->messages())->toBe([])
            ->and(array_map(
                static fn($row): mixed => $row->get('content'),
                turnMessages()->find()->where(['role' => 'assistant'])->orderBy(['id' => 'ASC'])->all()->toList(),
            ))->toBe(['Sunny.', 'Rain.']);
    } finally {
        EventManager::instance()->off(StreamingAgent::eventName(), $listener);
    }
});

it('keeps a handled child failure from marking the parent run failed', function (): void {
    $agent = (new SupportAgent())->withTools([new AgentTool(new FlakyToolAgent())]);

    fakeChatAgent(SupportAgent::class, [new ToolCall('child', 'FlakyToolAgent', ['task' => 'Read ledger']), 'Child unavailable.']);
    FlakyToolAgent::fake([new ToolCall('ledger', 'BrokenLedgerTool', ['entry' => '42']), 'Child ledger unavailable.']);

    recordTurn(instances: [SupportAgent::class => $agent]);

    expect(turnInvocations()->find()->count())->toBe(1)
        ->and(turnInvocations()->find()->firstOrFail()->get('name'))->toBe('FlakyToolAgent')
        ->and(turnInvocations()->find()->firstOrFail()->get('status'))->toBe('success')
        ->and(turnInvocations()->find()->firstOrFail()->get('result'))->toContain(sdkRecoversToolFailures() ? 'Child ledger unavailable.' : 'Agent failed: Ledger service unavailable')
        ->and(turnMessages()->find()->where(['role' => 'error'])->count())->toBe(0);
});

it('records a successful failover as a notice with the actual provider', function (): void {
    $override = new class extends SupportAgent {
        /**
         * @return array<string, string>
         */
        public function provider(): array
        {
            return ['openai' => 'primary', 'anthropic' => 'fallback'];
        }
    };

    $fallbackCalls = 0;
    fakeChatAgent(SupportAgent::class, function (string $prompt, mixed $attachments, TextProvider $provider) use (&$fallbackCalls): ToolCall|string {
        if ($provider->name() === 'openai') {
            throw RateLimitedException::forProvider('openai');
        }

        return ++$fallbackCalls === 1
            ? new ToolCall('search', 'SearchProductsTool', ['query' => 'hoodie'])
            : 'Recovered.';
    });

    recordTurn(instances: [SupportAgent::class => $override]);

    $assistant = soleMessage(['role' => 'assistant']);

    expect($assistant->get('status'))->toBe('completed')
        ->and($assistant->get('meta')['provider'])->toBe('anthropic')
        ->and($assistant->get('meta')['model'])->toBe('fallback')
        ->and($assistant->get('parts')[0]['type'])->toBe('notice')
        ->and($assistant->get('parts')[0]['message'])->toContain('Failed over from openai')
        ->and(turnInvocations()->find()->firstOrFail()->get('provider'))->toBe('anthropic')
        ->and(turnMessages()->find()->where(['role' => 'error'])->count())->toBe(0);
});

it('keeps a recovered stream error as a notice without creating an error row', function (): void {
    fakeChatAgent(SupportAgent::class);

    recordTurn(instances: [SupportAgent::class => new StreamSequenceAgent([
        new Error('e1', 'retry', 'Retrying', true, time()),
        new TextDelta('t1', 'text', 'Recovered.', time()),
    ], new StepResponse('Recovered.', [], FinishReason::Stop, new TextUsage(), new Meta('openai', 'test')))]);

    $assistant = soleMessage(['role' => 'assistant']);

    expect($assistant->get('status'))->toBe('completed')
        ->and(array_column($assistant->get('parts'), 'type'))->toBe(['notice', 'text'])
        ->and(turnMessages()->find()->where(['role' => 'error'])->count())->toBe(0);
});

it('preserves completed tool results from a structured attempt before failover', function (): void {
    fakeChatAgent(ExtractorAgent::class, StructuredFailoverAgent::responses());
    fakeChatAgent(StructuredFailoverAgent::class, StructuredFailoverAgent::responses());

    $override = new StructuredFailoverAgent();
    $result = invokeChat(ExtractorAgent::class, 'Find Ada', instances: [ExtractorAgent::class => $override]);
    $parts = $result['parts'];

    $tools = turnInvocations()->find()->orderBy(['id' => 'ASC'])->all()->toList();
    $assistant = soleMessage(['role' => 'assistant']);

    expect($tools)->toHaveCount(2)
        ->and(array_map(static fn($row): mixed => $row->get('status'), $tools))->toBe(['success', 'success'])
        ->and(array_map(static fn($row): mixed => $row->get('provider'), $tools))->toBe(['openai', 'anthropic'])
        ->and(array_map(static fn($row): mixed => $row->get('tool_call_id'), $tools))->toBe(['search', 'search'])
        ->and(array_unique(array_map(static fn($row): mixed => $row->get('tool_invocation_id'), $tools)))->toHaveCount(2)
        ->and(array_filter(array_map(static fn($row): mixed => $row->get('tool_invocation_id'), $tools)))->not->toBeEmpty()
        ->and(array_map(static fn($row): mixed => $row->get('duration_ms'), $tools))->not->toContain(null)
        ->and($assistant->get('steps')[0]['tool_results'][0]['result'])->toBe($tools[0]->get('result'))
        ->and($assistant->get('steps')[1]['tool_results'][0]['result'])->toBe($tools[1]->get('result'))
        ->and($assistant->get('status'))->toBe('completed')
        ->and($assistant->get('meta')['provider'])->toBe('anthropic')
        ->and($assistant->get('meta')['structured'])->toBe(['name' => 'Ada'])
        ->and($assistant->get('input_tokens'))->toBe(20)
        ->and($assistant->get('output_tokens'))->toBe(4)
        ->and(array_column($assistant->get('parts'), 'type'))->toBe(['tool', 'notice', 'tool', 'text'])
        ->and(turnMessages()->find()->where(['role' => 'error'])->count())->toBe(0);

    $completion = chatPart($parts, 'data-ai-nexus-end')['data']['turn'];

    test()->get('/ai_nexus/api/conversations/' . $assistant->get('conversation_id'));
    test()->assertResponseOk();

    $reload = test()->viewVariable('data');

    expect($reload['tool_invocations'])->toBe($completion['tool_invocations'])
        ->and($reload['messages'][1])->toBe($completion['message']);
});
