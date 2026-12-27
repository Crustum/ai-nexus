<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Crustum\Ai\Ai;
use Crustum\Ai\Filesystem\FilesystemRegistry;
use Crustum\Ai\Filesystem\LocalFlysystem;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\Step;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

function migrationColumns(string $table): array
{
    $connection = ConnectionManager::get('test');

    return array_column(
        $connection->execute("PRAGMA table_info({$table})")->fetchAll('assoc'),
        'name',
    );
}

it('installs the new message storage contract on a fresh database', function (): void {
    $columns = migrationColumns('ainexus_messages');

    expect($columns)->toContain('steps', 'parts', 'status', 'input_tokens', 'output_tokens')
        ->and($columns)->not->toContain('tool_calls', 'tool_results', 'prompt_tokens', 'completion_tokens');
});

it('upgrades an empty legacy schema', function (): void {
    $adapter = isolatedAdapter();
    createLegacySchema($adapter);

    $migration = legacyMigration();
    $migration->setAdapter($adapter);
    $migration->up();

    expect(isolatedColumns($adapter, 'ainexus_messages'))->toContain('steps', 'parts', 'status');
});

it('refuses a populated legacy schema without changing its data', function (string $table, array $row): void {
    $adapter = isolatedAdapter();
    createLegacySchema($adapter);

    $migration = legacyMigration();
    $migration->setAdapter($adapter);

    if ($table === 'ainexus_messages') {
        $row += ['attachments' => '[]', 'tool_calls' => '[]', 'tool_results' => '[]', 'usage' => '{}', 'meta' => '{}', 'metadata' => '{}'];
    }

    $columns = implode(', ', array_keys($row));
    $placeholders = implode(', ', array_fill(0, count($row), '?'));
    $adapter->execute("INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})", array_values($row));

    $before = isolatedColumns($adapter, 'ainexus_messages');
    $beforeRow = $adapter->fetchRow("SELECT * FROM {$table} WHERE id = '{$row['id']}'");

    expect(static fn(): mixed => $migration->up())->toThrow(RuntimeException::class, 'ainexus clear')
        ->and(isolatedColumns($adapter, 'ainexus_messages'))->toBe($before)
        ->and($adapter->fetchRow("SELECT * FROM {$table} WHERE id = '{$row['id']}'"))->toEqual($beforeRow)
        ->and($adapter->fetchRow("SELECT COUNT(*) AS total FROM {$table}")['total'])->toBe(1);
})->with([
    'conversation' => ['ainexus_conversations', ['id' => 'legacy', 'agent_class' => 'LegacyAgent', 'title' => 'Keep me']],
    'orphan message' => ['ainexus_messages', ['id' => 'legacy', 'conversation_id' => 'missing', 'role' => 'user', 'content' => 'Keep this message']],
    'orphan tool' => ['ainexus_tool_invocations', ['id' => 'legacy', 'conversation_id' => 'missing', 'invocation_id' => 'inv', 'tool_invocation_id' => 'call', 'type' => 'tool', 'name' => 'Search', 'arguments' => '{}', 'status' => 'success']],
]);

it('refuses to discard populated new storage on rollback', function (): void {
    [$conversations] = chatTables();

    $conversation = $conversations->newEntity(['agent_class' => 'A', 'title' => 'Keep me']);
    $conversation->set('id', 'c0000000-0000-0000-0000-000000000001');

    $conversations->saveOrFail($conversation);

    $adapter = isolatedAdapter();
    createLegacySchema($adapter);

    $upgraded = legacyMigration();
    $upgraded->setAdapter($adapter);
    $upgraded->up();

    $adapter->execute("INSERT INTO ainexus_conversations (id, agent_class, title) VALUES ('legacy', 'A', 'Keep me')");

    expect(static fn() => $upgraded->down())->toThrow(RuntimeException::class, 'before migrating or rolling back')
        ->and(isolatedColumns($adapter, 'ainexus_messages'))->toContain('steps')
        ->and($conversations->find()->where(['id' => 'c0000000-0000-0000-0000-000000000001'])->count())->toBe(1);
});

it('round trips SDK steps separately from ordered display parts', function (): void {
    [$conversations, $messages] = chatTables();

    $conversation = $conversations->newEntity(['agent_class' => 'A', 'title' => 'A']);
    $conversation->set('id', 'c0000000-0000-0000-0000-000000000001');

    $conversations->saveOrFail($conversation);

    $step = new Step(
        text: 'Let me search.',
        toolCalls: [new ToolCall('call_1', 'Search', ['query' => 'hoodie'])],
        toolResults: [new ToolResult('call_1', 'Search', ['query' => 'hoodie'], 'Found it')],
        finishReason: FinishReason::ToolCalls,
        usage: new TextUsage(inputTokens: 100, outputTokens: 20, cacheReadInputTokens: 40, reasoningTokens: 5),
        meta: new Meta('anthropic', 'claude-test'),
        reasoning: 'Check availability.',
        replayBlocks: [['type' => 'thinking', 'signature' => 'private-provider-signature']],
    );
    $parts = [
        ['id' => 'text-0', 'type' => 'text', 'text' => 'Let me search.'],
        ['id' => 'tool-0', 'type' => 'tool', 'tool_invocation_id' => 'observation-1'],
        ['id' => 'text-1', 'type' => 'text', 'text' => 'Found it.'],
    ];

    $message = $messages->newEntity([
        'conversation_id' => (string)$conversation->get('id'),
        'role' => 'assistant',
        'content' => 'Let me search.',
        'attachments' => [],
        'steps' => [$step->toArray()],
        'parts' => $parts,
        'status' => 'completed',
        'usage' => $step->usage->toArray(),
        'input_tokens' => 100,
        'output_tokens' => 20,
        'meta' => [],
        'metadata' => [],
    ]);
    $message->set('id', 'm0000000-0000-0000-0000-000000000001');

    $messages->saveOrFail($message);

    $fresh = $messages->get('m0000000-0000-0000-0000-000000000001');

    expect($fresh->get('steps'))->toBe(json_decode(json_encode([$step], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->and($fresh->get('parts'))->toBe($parts)
        ->and($fresh->get('status'))->toBe('completed')
        ->and($fresh->get('input_tokens'))->toBe(100)
        ->and($fresh->get('output_tokens'))->toBe(20)
        ->and($fresh->get('usage')['cache_write_input_tokens'])->toBeNull();
});

it('keeps execution IDs distinct from model call IDs in tool storage', function (): void {
    [, , $invocations] = chatTables();

    $row = $invocations->newEntity([
        'conversation_id' => 'conversation',
        'invocation_id' => 'run',
        'tool_call_id' => 'model-call',
        'provider' => 'openai',
        'type' => 'tool',
        'name' => 'Search',
        'arguments' => [],
        'status' => 'pending',
    ]);
    $row->set('id', 't0000000-0000-0000-0000-000000000001');

    $invocations->saveOrFail($row);

    $fresh = $invocations->get('t0000000-0000-0000-0000-000000000001');

    expect($fresh->get('tool_invocation_id'))->toBeNull()
        ->and($fresh->get('tool_call_id'))->toBe('model-call')
        ->and($fresh->get('provider'))->toBe('openai');
});

it('refuses a tool correlation rollback with observations still present', function (): void {
    [, , $invocations] = chatTables();

    $row = $invocations->newEntity([
        'conversation_id' => 'conversation',
        'invocation_id' => 'run',
        'tool_call_id' => 'model-call',
        'type' => 'tool',
        'name' => 'Search',
        'arguments' => [],
        'status' => 'pending',
    ]);
    $row->set('id', 't0000000-0000-0000-0000-000000000001');

    $invocations->saveOrFail($row);

    $adapter = isolatedAdapter();
    createLegacySchema($adapter);

    $correlation = correlationMigration();
    $correlation->setAdapter($adapter);
    $correlation->up();

    $adapter->execute(
        "INSERT INTO ainexus_tool_invocations (id, conversation_id, invocation_id, tool_invocation_id, tool_call_id, type, name, arguments, status) VALUES ('observation', 'conversation', 'run', 'exec-1', 'model-call', 'tool', 'Search', '{}', 'pending')",
    );

    expect(static fn() => $correlation->down())->toThrow(RuntimeException::class, 'ainexus clear')
        ->and(isolatedColumns($adapter, 'ainexus_tool_invocations'))->toContain('tool_call_id')
        ->and($adapter->fetchRow('SELECT COUNT(*) AS total FROM ainexus_tool_invocations')['total'])->toBe(1);
});

it('clears legacy attachments before allowing the format change', function (): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ainexus-migration-' . uniqid();
    mkdir($root, 0777, true);
    FilesystemRegistry::register('migration-test', LocalFlysystem::create($root));
    Configure::write('AiNexus.storage.attachments_disk', 'migration-test');

    try {
        file_put_contents($root . DIRECTORY_SEPARATOR . 'legacy.txt', 'Keep until explicit clear');

        [$conversations, $messages] = chatTables();
        $conversation = $conversations->newEntity(['agent_class' => 'A', 'title' => 'A']);
        $conversation->set('id', 'c0000000-0000-0000-0000-000000000001');
        $conversations->saveOrFail($conversation);

        $message = $messages->newEntity([
            'conversation_id' => (string)$conversation->get('id'),
            'role' => 'user',
            'content' => 'Keep me',
            'attachments' => [['path' => 'legacy.txt', 'disk' => 'migration-test']],
            'steps' => [],
            'parts' => [],
            'status' => 'completed',
            'usage' => [],
            'meta' => [],
            'metadata' => [],
        ]);
        $message->set('id', 'm0000000-0000-0000-0000-000000000001');
        $messages->saveOrFail($message);

        $adapter = isolatedAdapter();
        createLegacySchema($adapter);
        $adapter->execute("INSERT INTO ainexus_conversations (id, agent_class, title) VALUES ('legacy', 'A', 'A')");

        $migration = legacyMigration();
        $migration->setAdapter($adapter);

        expect(static fn() => $migration->up())->toThrow(RuntimeException::class);
        expect(file_exists($root . DIRECTORY_SEPARATOR . 'legacy.txt'))->toBeTrue();

        test()->exec('ai_nexus clear');
        test()->assertExitCode(0);

        expect(file_exists($root . DIRECTORY_SEPARATOR . 'legacy.txt'))->toBeFalse();

        $empty = isolatedAdapter();
        createLegacySchema($empty);

        $fresh = legacyMigration();
        $fresh->setAdapter($empty);
        $fresh->up();

        expect(isolatedColumns($empty, 'ainexus_messages'))->toContain('steps');
    } finally {
        FilesystemRegistry::forget('migration-test');
        Configure::delete('AiNexus.storage.attachments_disk');
    }
});
