<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Crustum\Ai\Ai;
use Crustum\Ai\Event\StepCompleted;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\ProviderToolCall;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\Ai\Streaming\Event\ProviderToolEvent;
use Crustum\Ai\Streaming\Event\ReasoningDelta;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Tools\AgentTool;
use Crustum\AiNexus\Test\Fixtures\InterruptedAnswerAgent;
use Crustum\AiNexus\Test\Fixtures\StepSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StreamSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StructuredFailoverAgent;
use TestApp\Ai\Agents\ExtractorAgent;
use TestApp\Ai\Agents\SupportAgent;
use TestApp\Ai\Agents\WeatherAgent;
use TestApp\Ai\Tools\BrokenLedgerTool;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
    fakeChatAgent(SupportAgent::class);
});

afterEach(function (): void {
    restoreShared(SupportAgent::class);
    restoreShared(ExtractorAgent::class);
    restoreShared(WeatherAgent::class);
});

it('projects ordered steps with distinct tool executions', function (): void {
    shareInstance(SupportAgent::class, new StepSequenceAgent([
        new StepResponse('', [new ToolCall('one', 'SearchProductsTool', ['query' => 'hoodie']), new ToolCall('two', 'SearchProductsTool', ['query' => 'hoodie'])], FinishReason::ToolCalls, new TextUsage(10, 2, 3, null, 1), new Meta('openai', 'first')),
        new StepResponse('Done.', [], FinishReason::Stop, new TextUsage(20, 4), new Meta('openai', 'second')),
    ]));

    $turn = chatPart(sendMessage('test-app.ai.agents.support-agent', 'Search'), 'data-ai-nexus-end')['data']['turn'];
    $steps = $turn['message']['step_details'];

    expect(array_column($steps, 'number'))->toBe([1, 2])
        ->and(array_column($steps, 'model'))->toBe(['first', 'second'])
        ->and($steps[0]['model_duration_ms'])->toBeNull()
        ->and($steps[0]['completion'])->toBe('response')
        ->and($steps[0]['usage']['input_tokens'])->toBe(10)
        ->and(array_column($steps[0]['tools'], 'call_id'))->toBe(['one', 'two'])
        ->and(array_column($steps[0]['tools'], 'status'))->toBe(['success', 'success'])
        ->and($steps[0]['tools'][0]['observation_id'])->not->toBe($steps[0]['tools'][1]['observation_id'])
        ->and($steps[1]['text'])->toBe('Done.');

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();

    test()->get('/ai_nexus/api/conversations/' . $message->get('conversation_id'));
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1])->toBe($turn['message']);
});

it('projects historical fields without exposing private step data or inventing counts', function (): void {
    sendMessage('test-app.ai.agents.support-agent', 'Hi');

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $message->set('step_observations', null);
    $message->set('steps', [[
        'text' => 'Historical answer', 'reasoning' => 'Recorded thought', 'finish_reason' => 'unknown',
        'meta' => ['provider' => 'old', 'model' => 'old-model', 'secret' => 'PRIVATE_MARKER'],
        'replay_blocks' => [['signature' => 'PRIVATE_MARKER']], 'raw_response' => 'PRIVATE_MARKER',
        'usage' => ['output_tokens' => 0], 'tool_calls' => [],
    ]]);
    $messages->saveOrFail($message);

    test()->get('/ai_nexus/api/conversations/' . $message->get('conversation_id'));
    test()->assertResponseOk();

    $detail = test()->viewVariable('data');

    expect($detail['messages'][1]['step_details'][0]['model_duration_ms'])->toBeNull()
        ->and($detail['messages'][1]['step_details'][0]['completion'])->toBe('unverified')
        ->and($detail['messages'][1]['step_details'][0]['usage']['input_tokens'])->toBeNull()
        ->and($detail['messages'][1]['step_details'][0]['usage']['output_tokens'])->toBe(0)
        ->and((string)json_encode($detail))->not->toContain('PRIVATE_MARKER');
});

it('captures SDK model time separately from tool time', function (): void {
    $observed = [];
    $listener = function (StepCompleted $event) use (&$observed): void {
        $observed[] = $event->time;
    };
    EventManager::instance()->on(StepCompleted::eventName(), $listener);

    try {
        fakeChatAgent(SupportAgent::class, [new ToolCall('search', 'SearchProductsTool', ['query' => 'hoodie']), AgentResponse::fakeWithReasoning('Checked stock.')]);

        $turn = chatPart(sendMessage('test-app.ai.agents.support-agent', 'Search'), 'data-ai-nexus-end')['data']['turn'];
    } finally {
        EventManager::instance()->off(StepCompleted::eventName(), $listener);
    }

    $steps = $turn['message']['step_details'];

    expect(array_column($steps, 'model_duration_ms'))->toBe($observed)
        ->and(array_column($steps, 'completion'))->toBe(['completed', 'completed'])
        ->and($steps[0]['tools'][0]['duration_ms'])->toBe($turn['tool_invocations'][0]['duration_ms'])
        ->and($steps[1]['reasoning'])->toBe('Checked stock.');
});

it('retains the model outcome when a subsequent tool fails', function (): void {
    shareInstance(SupportAgent::class, (new SupportAgent())->withTools([new BrokenLedgerTool()]));
    fakeChatAgent(SupportAgent::class, [new ToolCall('broken', 'BrokenLedgerTool', ['entry' => '42'])]);

    $turn = chatPart(sendMessage('test-app.ai.agents.support-agent', 'Write'), 'data-ai-nexus-end')['data']['turn'];

    expect($turn['message']['status'])->toBe(sdkRecoversToolFailures() ? 'completed' : 'failed')
        ->and($turn['message']['step_details'][0]['finish_reason'])->toBe('tool_calls')
        ->and($turn['message']['step_details'][0]['completion'])->toBe('completed')
        ->and($turn['message']['step_details'][0]['tools'][0]['status'])->toBe('error');
});

it('labels synthetic partial steps without claiming reported usage', function (): void {
    shareInstance(SupportAgent::class, new InterruptedAnswerAgent());

    $turn = chatPart(sendMessage('test-app.ai.agents.support-agent', 'Search'), 'data-ai-nexus-end')['data']['turn'];
    $steps = $turn['message']['step_details'];

    expect($steps)->toHaveCount(2)
        ->and($steps[1]['completion'])->toBe('incomplete')
        ->and($steps[1]['text'])->toBe('The hoodie stock is')
        ->and($steps[1]['model_duration_ms'])->toBeNull()
        ->and(array_filter($steps[1]['usage'], static fn(mixed $value): bool => $value !== null))->toBe([])
        ->and($turn['message']['usage']['input_tokens'])->toBe(10);
});

it('keeps reused model call IDs distinct across failover', function (): void {
    shareInstance(ExtractorAgent::class, new StructuredFailoverAgent());
    fakeChatAgent(ExtractorAgent::class, StructuredFailoverAgent::responses());

    $turn = chatPart(sendMessage('test-app.ai.agents.extractor-agent', 'Search'), 'data-ai-nexus-end')['data']['turn'];
    $steps = $turn['message']['step_details'];

    expect(array_column($steps, 'provider'))->toBe(['openai', 'anthropic', 'anthropic'])
        ->and(array_column($steps, 'number'))->toBe([1, 2, 3])
        ->and($steps[0]['tools'][0]['call_id'])->toBe('search')
        ->and($steps[1]['tools'][0]['call_id'])->toBe('search')
        ->and($steps[0]['tools'][0]['observation_id'])->not->toBe($steps[1]['tools'][0]['observation_id'])
        ->and($turn['message']['usage']['input_tokens'])->toBe(20);
});

it('keeps explicitly reported zero counts while omitting unreported subsets', function (): void {
    shareInstance(SupportAgent::class, new StepSequenceAgent([
        new StepResponse('Answer.', [], FinishReason::Stop, new TextUsage(100, 20, 0, 30, 5), new Meta('openai', 'test')),
    ]));

    $message = chatPart(sendMessage('test-app.ai.agents.support-agent', 'Hi'), 'data-ai-nexus-end')['data']['turn']['message'];

    expect($message['step_details'][0]['usage'])->toBe([
        'input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_write_input_tokens' => 30, 'reasoning_tokens' => 5,
    ])->and($message['usage']['input_tokens'] + $message['usage']['output_tokens'])->toBe(120);
});

it('projects provider tool observations without exposing private SDK provider payloads', function (): void {
    $events = [
        new ProviderToolEvent('provider-event', 'web-1', 'web_search_call', ['query' => 'Laravel'], 'completed', time(), 'openai'),
    ];
    $response = new StepResponse('', [], FinishReason::Stop, new TextUsage(10, 2), new Meta('openai', 'test'), providerToolCalls: [
        new ProviderToolCall('web-1', 'web_search_call', ['private' => 'PRIVATE_PROVIDER_MARKER']),
        new ProviderToolCall('web-2', 'web_search_call', ['private' => 'PRIVATE_PROVIDER_MARKER']),
    ]);

    $result = invokeChat(SupportAgent::class, 'Search', instances: [SupportAgent::class => new StreamSequenceAgent($events, $response)]);
    $tools = chatPart($result['parts'], 'data-ai-nexus-end')['data']['turn']['message']['step_details'][0]['tools'];
    $byCall = [];

    foreach ($tools as $tool) {
        $byCall[$tool['call_id']] = $tool;
    }

    expect($tools)->toHaveCount(2)
        ->and($byCall['web-1']['status'])->toBe('success')
        ->and($byCall['web-2']['status'])->toBe('unavailable')
        ->and(implode("\n", $result['emitter']->written()))->not->toContain('PRIVATE_PROVIDER_MARKER');
});

it('keeps child model calls out of the root step inspector', function (): void {
    shareInstance(SupportAgent::class, (new SupportAgent())->withTools([new AgentTool(new WeatherAgent())]));
    fakeChatAgent(SupportAgent::class, [new ToolCall('child', 'WeatherAgent', ['task' => 'Weather']), 'Bring an umbrella.']);
    WeatherAgent::fake([new ToolCall('weather', 'GetWeatherTool', ['city' => 'Tbilisi']), 'Child weather answer.']);

    $steps = chatPart(sendMessage('test-app.ai.agents.support-agent', 'Weather'), 'data-ai-nexus-end')['data']['turn']['message']['step_details'];

    expect($steps)->toHaveCount(2)
        ->and($steps[0]['tools'])->toHaveCount(1)
        ->and($steps[0]['tools'][0]['name'])->toBe('WeatherAgent')
        ->and($steps[1]['text'])->toBe('Bring an umbrella.');
});

it('retains partial reasoning in an incomplete inspector step', function (): void {
    shareInstance(SupportAgent::class, new StreamSequenceAgent([
        new ReasoningDelta('r', 'reasoning', 'Checking stock...', time()),
        new TextDelta('t', 'answer', 'Partial answer.', time()),
        new Error('error', 'overloaded', 'Unavailable', false, time()),
    ]));

    $steps = chatPart(sendMessage('test-app.ai.agents.support-agent', 'Search'), 'data-ai-nexus-end')['data']['turn']['message']['step_details'];

    expect($steps[0]['completion'])->toBe('incomplete')
        ->and($steps[0]['reasoning'])->toBe('Checking stock...');
});
