<?php
declare(strict_types=1);

use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;
use Crustum\Ai\Ai;
use Crustum\Ai\Contracts\RemembersConversations as RemembersConversationsContract;
use Crustum\Ai\Event\ToolFailed;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\PendingStep;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\StreamedAgentResponse;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\Ai\TestSuite\Capture\HttpCapture;
use Crustum\Ai\Tools\AgentTool;
use Crustum\Ai\Trait\RemembersConversationsTrait;
use Crustum\AiNexus\Chat\AiNexusConversationalAgent;
use Crustum\AiNexus\Test\Fixtures\CachedSkillAgent;
use Psr\Log\AbstractLogger;
use TestApp\Ai\Agents\FlakyToolAgent;
use TestApp\Ai\Agents\SupportAgent;
use TestApp\Ai\Agents\WeatherAgent;

use function Cake\Collection\collection;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

/**
 * Build an Anthropic messages API response body.
 */
function boundaryStep(array $content, string $stop = 'end_turn'): array
{
    return [
        'id' => 'msg_boundary', 'type' => 'message', 'role' => 'assistant',
        'model' => 'claude-test', 'content' => $content, 'stop_reason' => $stop,
        'usage' => ['input_tokens' => 20, 'output_tokens' => 5],
    ];
}

function boundaryRequests(): array
{
    return array_map(
        static fn($recorded): array => json_decode($recorded->body(), true, flags: JSON_THROW_ON_ERROR),
        HttpCapture::recordedRequests(),
    );
}

it('preserves cache attributes and skills in the effective provider request', function (): void {
    $toolStep = boundaryStep([
        ['type' => 'tool_use', 'id' => 'call_search', 'name' => 'SearchProductsTool', 'input' => ['query' => 'hoodie']],
    ], 'tool_use');
    $answerStep = boundaryStep([['type' => 'text', 'text' => 'Found a hoodie.']]);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response($toolStep), HttpCapture::response($answerStep),
        HttpCapture::response($toolStep), HttpCapture::response($answerStep),
    ])]);

    try {
        $agent = new CachedSkillAgent();
        $agent->prompt('Find a hoodie', provider: 'anthropic', model: 'claude-test');
        AiNexusConversationalAgent::for($agent)->prompt('Find a hoodie', provider: 'anthropic', model: 'claude-test');

        $requests = boundaryRequests();

        expect($requests)->toHaveCount(4)
            ->and($requests[2])->toBe($requests[0])
            ->and($requests[3])->toBe($requests[1])
            ->and($requests[2]['system'][0]['text'])->toContain('Never include personal email addresses in your answer.')
            ->and($requests[2]['system'][0]['cache_control'])->toBe(['type' => 'ephemeral', 'ttl' => '1h'])
            ->and(collection($requests[2]['tools'])->last()['cache_control'])->toBe(['type' => 'ephemeral', 'ttl' => '1h'])
            ->and(array_column($requests[2]['tools'], 'name'))->toContain('LoadSkill')
            ->and($requests[2]['tool_choice'])->toBe(['type' => 'any'])
            ->and($requests[3]['tool_choice'] ?? null)->not->toBe(['type' => 'any']);
    } finally {
        HttpCapture::reset();
    }
});

it('runs application middleware once per step after forwarding cache options', function (): void {
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(boundaryStep([
            ['type' => 'tool_use', 'id' => 'call_search', 'name' => 'SearchProductsTool', 'input' => ['query' => 'hoodie']],
        ], 'tool_use')),
        HttpCapture::response(boundaryStep([['type' => 'text', 'text' => 'Found a hoodie.']])),
    ])]);

    try {
        $seen = [];
        $agent = new CachedSkillAgent();
        $agent->stepMiddleware = [
            function (PendingStep $step, Closure $next) use (&$seen): StepResult {
                $seen[] = [$step->number, count($step->steps), $step->options?->cacheInstructions?->ttl, $step->options?->toolChoice?->mode];

                return $next($step->withMaxTokens(123)->withInstructions('Application instructions.'));
            },
        ];
        AiNexusConversationalAgent::for($agent)->prompt('Find a hoodie', provider: 'anthropic', model: 'claude-test');

        expect($seen)->toBe([[0, 0, '1h', 'required'], [1, 1, '1h', null]]);

        foreach (HttpCapture::recordedRequests() as $request) {
            expect($request->json('max_tokens'))->toBe(123)
                ->and($request->json('system')[0]['text'])->toContain('Application instructions.');
        }
    } finally {
        HttpCapture::reset();
    }
});

it('preserves real gateway tool failure behavior through the wrapper', function (): void {
    $failures = 0;
    $listener = function (ToolFailed $event) use (&$failures): void {
        $failures++;
    };
    EventManager::instance()->on(ToolFailed::eventName(), $listener);
    HttpCapture::fake(['api.anthropic.com/*' => HttpCapture::sequence([
        HttpCapture::response(boundaryStep([
            ['type' => 'tool_use', 'id' => 'call_broken', 'name' => 'BrokenLedgerTool', 'input' => ['entry' => '42']],
        ], 'tool_use')),
        HttpCapture::response(boundaryStep([['type' => 'text', 'text' => 'The ledger is unavailable.']])),
    ])]);

    try {
        $run = fn(): mixed => AiNexusConversationalAgent::for(new FlakyToolAgent())
            ->prompt('Look up entry 42', provider: 'anthropic', model: 'claude-test');
        if (sdkRecoversToolFailures()) {
            $response = $run();
            expect($response->text)->toBe('The ledger is unavailable.')
                ->and(collection(collection($response->steps)->first()->toolResults)->first()->failed)->toBeTrue();
            expect(str_contains(HttpCapture::recordedRequests()[1]->body(), 'The tool call failed: Ledger service unavailable'))->toBeTrue();
        } else {
            expect($run)->toThrow(RuntimeException::class, 'Ledger service unavailable');
        }

        expect($failures)->toBe(1)
            ->and(HttpCapture::recordedRequests())->toHaveCount(sdkRecoversToolFailures() ? 2 : 1);
    } finally {
        EventManager::instance()->off(ToolFailed::eventName(), $listener);
        HttpCapture::reset();
    }
});

it('keeps preliminary child output separate from the settled parent tool result', function (): void {
    fakeChatAgent(SupportAgent::class, [new ToolCall('child_call', 'WeatherAgent', ['task' => 'Check weather']), 'Bring an umbrella.']);
    WeatherAgent::fake(['It is raining.']);

    $agent = (new SupportAgent())->withTools([new AgentTool(new WeatherAgent())]);
    $stream = AiNexusConversationalAgent::for($agent)->stream('Check weather');
    $completed = null;
    $stream->then(function (StreamedAgentResponse $response) use (&$completed): void {
        $completed = $response;
    });
    $results = [];
    foreach ($stream as $event) {
        if ($event instanceof ToolResultEvent) {
            $results[] = $event;
        }
    }

    expect(array_filter($results, static fn(ToolResultEvent $event): bool => $event->preliminary))->not->toBeEmpty()
        ->and(end($results)->preliminary)->toBeFalse()
        ->and(end($results)->toolResult->id)->toBe('child_call')
        ->and(end($results)->toolResult->result)->toBe('It is raining.')
        ->and($completed->toolResults)->toHaveCount(1)
        ->and($completed->text)->toBe('Bring an umbrella.');
});

it('never consults SDK conversation tables when supplying AiNexus history', function (): void {
    fakeChatAgent(SupportAgent::class, ['A private playground answer.']);

    $agent = new class extends SupportAgent implements RemembersConversationsContract {
        use RemembersConversationsTrait;
    };
    $agent->continue('sdk-only-conversation', as: (object)['id' => 1]);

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

    try {
        AiNexusConversationalAgent::for($agent)->prompt('Hello');

        expect(implode("\n", $queries))->not->toContain('agent_conversations')
            ->not->toContain('agent_conversation_messages')
            ->and($agent->currentConversation())->toBe('sdk-only-conversation');
    } finally {
        $driver->enableQueryLogging(false);
    }
});
