<?php
declare(strict_types=1);

use Cake\Datasource\ConnectionManager;
use Crustum\Ai\Ai;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\ToolCall;
use Psr\Log\AbstractLogger;
use TestApp\Ai\Agents\SupportAgent;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

it('preserves reasoning through the send endpoint and thread reload', function (): void {
    fakeChatAgent(SupportAgent::class, [AgentResponse::fakeWithReasoning('First I check availability.', 'In stock.')]);

    $response = sendMessage('test-app.ai.agents.support-agent', 'Is it available?');
    $reasoning = '';

    foreach ($response as $part) {
        if (($part['type'] ?? null) === 'reasoning-delta') {
            $reasoning .= (string)($part['delta'] ?? '');
        }
    }

    expect($reasoning)->toBe('First I check availability.');

    $id = chatConversationId($response);
    test()->get("/ai_nexus/api/conversations/{$id}");
    test()->assertResponseOk();

    $thread = test()->viewVariable('data');

    expect($thread['messages'][1]['meta']['reasoning'])->toBe('First I check availability.');
});

it('does not record later sends in an earlier conversation', function (): void {
    fakeChatAgent(SupportAgent::class, [
        new ToolCall('first', 'SearchProductsTool', ['query' => 'hoodie']),
        'Found a hoodie.',
        new ToolCall('second', 'SearchProductsTool', ['query' => 'scarf']),
        'Found a scarf.',
    ]);

    $first = chatConversationId(sendMessage('test-app.ai.agents.support-agent', 'Find a hoodie'));
    $second = chatConversationId(sendMessage('test-app.ai.agents.support-agent', 'Find a scarf'));

    [, , $invocations] = chatTables();

    $firstArguments = $invocations->find()
        ->where(['conversation_id' => $first])
        ->orderBy(['id' => 'ASC'])
        ->all()
        ->toList();
    $secondArguments = $invocations->find()
        ->where(['conversation_id' => $second])
        ->orderBy(['id' => 'ASC'])
        ->all()
        ->toList();

    expect(array_map(static fn(object $row): mixed => $row->get('arguments'), $firstArguments))
        ->toBe([['query' => 'hoodie']])
        ->and(array_map(static fn(object $row): mixed => $row->get('arguments'), $secondArguments))
        ->toBe([['query' => 'scarf']])
        ->and($invocations->find()->count())->toBe(2);
});

it('keeps the full send and replay pipeline isolated from SDK storage', function (): void {
    fakeChatAgent(SupportAgent::class, ['First answer.', 'Second answer.']);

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
        $first = sendMessage('test-app.ai.agents.support-agent', 'Hello');
        expect(chatPartTypes($first))->toContain('text-delta');

        $id = chatConversationId($first);
        $second = sendMessage('test-app.ai.agents.support-agent', 'Continue', $id);
        expect(chatPartTypes($second))->toContain('text-delta');

        test()->get("/ai_nexus/api/conversations/{$id}");
        test()->assertResponseOk();
    } finally {
        $driver->enableQueryLogging(false);
    }

    $sql = implode("\n", $queries);

    expect($sql)->not->toContain('agent_conversations')
        ->not->toContain('agent_conversation_messages');
});
