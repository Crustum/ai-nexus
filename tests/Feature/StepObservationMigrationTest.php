<?php
declare(strict_types=1);

use Crustum\Ai\Ai;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

it('adds step observations without changing existing history', function (): void {
    $adapter = isolatedAdapter();
    createLegacySchema($adapter);

    $upgraded = legacyMigration();
    $upgraded->setAdapter($adapter);
    $upgraded->up();

    $correlated = correlationMigration();
    $correlated->setAdapter($adapter);
    $correlated->up();

    $approval = approvalStorageMigration();
    $approval->setAdapter($adapter);
    $approval->up();

    $migration = stepObservationStorageMigration();
    $migration->setAdapter($adapter);
    $migration->up();

    // phpcs:disable Generic.Strings.UnnecessaryStringConcat.Found
    $adapter->execute("INSERT INTO ainexus_conversations (id, agent_class, title) VALUES ('conv-keep', 'ExistingAgent', 'Keep history')");
    $adapter->execute("INSERT INTO ainexus_messages (id, conversation_id, role, content, attachments, steps, parts, status, usage, input_tokens, output_tokens, meta, metadata) VALUES ('msg-keep', 'conv-keep', 'assistant', 'Existing answer', '[]', '[]', '[]', 'paused', '{}', NULL, NULL, '{}', '{}')");
    // phpcs:enable

    $migration->down();
    $migration->up();

    expect($adapter->fetchRow("SELECT content FROM ainexus_messages WHERE id = 'msg-keep'")['content'])->toBe('Existing answer')
        ->and(isolatedColumns($adapter, 'ainexus_messages'))->toContain('step_observations');
});
