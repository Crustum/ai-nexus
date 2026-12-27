<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;
use Composer\InstalledVersions;
use Crustum\Ai\Ai;
use Crustum\AiNexus\Chat\AgentInvoker;
use Crustum\AiNexus\Chat\AiNexusConversationalAgent;
use Crustum\AiNexus\Chat\AiNexusStructuredAgent;
use Crustum\AiNexus\Chat\AttachmentStore;
use Crustum\AiNexus\Chat\ConversationPresenter;
use Crustum\AiNexus\Chat\ConversationWriter;
use Crustum\AiNexus\Chat\MessageHistory;
use Crustum\AiNexus\Chat\RecordingScope;
use Crustum\AiNexus\Chat\StepPresenter;
use Crustum\AiNexus\Chat\StreamEmitter;
use Crustum\AiNexus\Chat\StrictAiNexusConversationalAgent;
use Crustum\AiNexus\Chat\StrictAiNexusStructuredAgent;
use Crustum\AiNexus\Chat\ToolApprovals;
use Crustum\AiNexus\Discovery\AgentSlug;
use Crustum\AiNexus\Discovery\DiscoveredAgent;
use Crustum\AiNexus\Model\Table\AiNexusConversationsTable;
use Crustum\AiNexus\Model\Table\AiNexusMessagesTable;
use Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable;
use Crustum\AiNexus\Test\Browser\BrowserTestCase;
use Crustum\AiNexus\Test\Fixtures\RecordingEmitter;
use Crustum\AiNexus\Test\TestCase\AiNexusTestCase;
use League\Container\Container;
use League\Container\ReflectionContainer;
use Migrations\Db\Adapter\SqliteAdapter;
use TestApp\Ai\Agents\SupportAgent;
use TestApp\Middleware\DenyMiddleware;

uses(AiNexusTestCase::class)->in('Feature', 'Integration');

// Browser end-to-end tests: `composer test:e2e` (excluded from `composer test`).
uses(BrowserTestCase::class)->group('e2e')->in('Browser');

/**
 * Whether the installed AI SDK turns a throwing tool into a failed result for the model instead of aborting the run.
 *
 * @return bool
 */
function sdkRecoversToolFailures(): bool
{
    return version_compare(InstalledVersions::getVersion('crustum/cakephp-ai') ?? '0', '2.2.0.0', '>=');
}

/**
 * Fake an agent's responses for the whole chat pipeline.
 *
 * Fake gateways key on the concrete class name, and the invoker hands the SDK
 * an `AiNexusConversationalAgent` wrapper for conversational agents — so faking
 * the agent class alone would leave the decorated call talking to a real
 * provider. Registering all three classes is what makes the fake stick
 * regardless of which path the invoker takes.
 *
 * @param array<int, mixed>|\Closure $responses Fake gateway responses.
 * @return void
 */
function fakeChatAgent(string $agent, Closure|array $responses = []): void
{
    foreach ([$agent, AiNexusConversationalAgent::class, StrictAiNexusConversationalAgent::class, AiNexusStructuredAgent::class, StrictAiNexusStructuredAgent::class] as $class) {
        Ai::manager()->fakeAgent($class, $responses);
    }
}

/**
 * @return array{\Crustum\AiNexus\Model\Table\AiNexusConversationsTable, \Crustum\AiNexus\Model\Table\AiNexusMessagesTable, \Crustum\AiNexus\Model\Table\AiNexusToolInvocationsTable}
 */
function chatTables(): array
{
    $locator = test()->getTableLocator();

    return [
        $locator->get('AiNexusConversations', ['className' => AiNexusConversationsTable::class]),
        $locator->get('AiNexusMessages', ['className' => AiNexusMessagesTable::class]),
        $locator->get('AiNexusToolInvocations', ['className' => AiNexusToolInvocationsTable::class]),
    ];
}

/**
 * Run the given setup against an isolated in-memory sqlite connection.
 *
 * The connection lives on under its name, so later reads in the same test
 * see the same database.
 *
 * @param \Closure(\Cake\Database\Connection): void $setup Setup callback.
 * @return void
 */
function useConnection(string $name, Closure $setup): void
{
    if (ConnectionManager::getConfig($name) === null) {
        ConnectionManager::setConfig($name, ['url' => 'sqlite:///:memory:']);
    }

    $setup(ConnectionManager::get($name));
}

/**
 * Point the dashboard storage at the given connection for one callback.
 *
 * @param \Closure(): void $test Test callback.
 * @return void
 */
function withStorageConnection(string $name, Closure $test): void
{
    $previous = Configure::read('AiNexus.storage.connection');
    Configure::write('AiNexus.storage.connection', $name);

    try {
        $test();
    } finally {
        Configure::write('AiNexus.storage.connection', $previous);
    }
}

/**
 * @param array<string, object> $instances Container overrides by class name.
 * @return \Crustum\AiNexus\Chat\AgentInvoker
 */
function chatInvoker(array $instances = []): AgentInvoker
{
    [$conversations, $messages, $invocations] = chatTables();

    $container = new Container();

    foreach ($instances as $class => $instance) {
        $container->add($class, $instance);
    }

    $container->delegate(new ReflectionContainer());

    $attachments = new AttachmentStore();
    $writer = new ConversationWriter($conversations, $messages, new ToolApprovals($conversations, $messages));
    $history = new MessageHistory($messages, $attachments);

    return new AgentInvoker(
        $writer,
        $history,
        $attachments,
        new RecordingScope(),
        new ConversationPresenter($invocations, new StepPresenter()),
        EventManager::instance(),
        $container,
        $invocations,
        $messages,
        new ToolApprovals($conversations, $messages),
    );
}

/**
 * @return \Crustum\AiNexus\Discovery\DiscoveredAgent
 */
function discoveredChatAgent(string $class): DiscoveredAgent
{
    return new DiscoveredAgent(AgentSlug::make($class), (new ReflectionClass($class))->getShortName(), $class);
}

/**
 * Share one agent instance through the global container for the current test.
 *
 * The test bootstrap binds a single League container; definitions added here
 * win over auto-wiring. Callers needing the default back must call
 * restoreShared() in the same test.
 *
 * @param class-string $class Agent class to override.
 * @param object $instance Instance to resolve.
 * @return void
 */
function shareInstance(string $class, object $instance): void
{
    $container = Ai::container();

    if (!$container instanceof Container) {
        throw new RuntimeException('Test container does not support shared definitions.');
    }

    $container->add($class, static fn(): object => $instance, true);
}

/**
 * Restore default auto-wiring for a shared agent instance.
 *
 * @param class-string $class Agent class to restore.
 * @return void
 */
function restoreShared(string $class): void
{
    $container = Ai::container();

    if (!$container instanceof Container) {
        throw new RuntimeException('Test container does not support shared definitions.');
    }

    $container->add($class, static fn(): object => new $class(), true);
}

/**
 * Point discovery at the TestApp agents.
 *
 * @return void
 */
function useTestAppAgents(): void
{
    Configure::write('AiNexus.discovery.paths', [__DIR__ . '/TestApp/Ai/Agents']);
    Configure::write('AiNexus.discovery.ignore', []);
}

/**
 * Deny dashboard access for the test through host middleware.
 *
 * The plugin ships no gate of its own: access control belongs to the host
 * application, which applies its middleware through `AiNexus.ui.middleware`.
 * Tests stand in a denying middleware for the host stack.
 *
 * @return void
 */
function denyDashboard(): void
{
    Configure::write('AiNexus.ui.middleware', [DenyMiddleware::class]);
}

/**
 * Post a message to an agent and run the stream to completion.
 *
 * The turn runs when the stream body is read — after the streaming headers —
 * so reading the body through a passing negative assertion both executes the
 * turn and captures its bytes out of the output buffer. The result is the
 * decoded protocol parts.
 *
 * @param array<string, mixed> $extra Extra send payload.
 * @return array<int, array<string, mixed>>
 */
function sendMessage(string $slug, string $message, ?string $conversationId = null, array $extra = []): array
{
    $payload = array_filter([
        'message' => $message,
        'conversation_id' => $conversationId,
        ...$extra,
    ]);

    ob_start();
    test()->post("/ai_nexus/api/chat/{$slug}/send", $payload);
    test()->assertResponseOk();
    test()->assertResponseNotContains('ai-nexus-never-emitted-marker');

    $raw = (string)ob_get_clean();

    return decodeSseParts($raw);
}

/**
 * Decode a raw SSE body into protocol parts.
 *
 * @return array<int, array<string, mixed>>
 */
function decodeSseParts(string $raw): array
{
    $parts = [];

    foreach (explode("\n\n", $raw) as $chunk) {
        $chunk = trim(str_replace('data: ', '', $chunk));

        if ($chunk === '' || $chunk === '[DONE]') {
            continue;
        }

        $parts[] = (array)json_decode($chunk, true);
    }

    return $parts;
}

/**
 * Run one chat turn to completion and return the stream it wrote.
 *
 * @param array<int, \Crustum\Ai\Files\File> $attachments SDK file objects for this turn.
 * @param array<string, object> $instances Container overrides by class name.
 * @return array{emitter: \Crustum\AiNexus\Chat\StreamEmitter, parts: array<int, array<string, mixed>>}
 */
function invokeChat(
    string $agentClass,
    string $message,
    ?string $conversationId = null,
    array $attachments = [],
    ?string $model = null,
    array $instances = [],
): array {
    $emitter = new StreamEmitter(echo: false);

    chatInvoker($instances)->handle(
        discoveredChatAgent($agentClass),
        $message,
        $conversationId,
        $emitter,
        $attachments,
        $model,
    );

    $parts = [];

    foreach ($emitter->written() as $payload) {
        if ($payload === '[DONE]') {
            continue;
        }

        $parts[] = (array)json_decode($payload, true);
    }

    return ['emitter' => $emitter, 'parts' => $parts];
}

/**
 * Run one chat turn capturing raw SDK events instead of protocol parts.
 *
 * @param array<string, object> $instances Container overrides by class name.
 * @return \Crustum\AiNexus\Test\Fixtures\RecordingEmitter
 */
function recordTurn(
    string $message = 'Hello',
    ?string $id = null,
    string $agentClass = SupportAgent::class,
    array $instances = [],
): RecordingEmitter {
    $emitter = new RecordingEmitter();

    chatInvoker($instances)->handle(
        discoveredChatAgent($agentClass),
        $message,
        $id,
        $emitter,
    );

    return $emitter;
}

/**
 * @param array<int, array<string, mixed>> $parts Decoded stream parts.
 * @return array<int, string>
 */
function chatPartTypes(array $parts): array
{
    return array_column($parts, 'type');
}

/**
 * @param array<int, array<string, mixed>> $parts Decoded stream parts.
 * @return array<string, mixed>|null
 */
function chatPart(array $parts, string $type): ?array
{
    foreach ($parts as $part) {
        if (($part['type'] ?? null) === $type) {
            return $part;
        }
    }

    return null;
}

/**
 * @param array<int, array<string, mixed>> $parts Decoded stream parts.
 * @return string
 */
function chatConversationId(array $parts): string
{
    return chatPart($parts, 'data-ai-nexus-start')['data']['conversationId'];
}

/**
 * Isolated in-memory migration adapter, independent of the test database.
 *
 * @return \Migrations\Db\Adapter\SqliteAdapter
 */
function isolatedAdapter(): SqliteAdapter
{
    $connection = new Connection([
        'driver' => Sqlite::class,
        'database' => ':memory:',
    ]);
    $adapter = new SqliteAdapter(['adapter' => 'sqlite', 'connection' => $connection, 'memory' => true]);
    $adapter->connect();

    return $adapter;
}

/**
 * Create the pre-2.1 dashboard schema in an isolated adapter.
 *
 * @param \Migrations\Db\Adapter\SqliteAdapter $adapter Isolated adapter.
 * @return void
 */
function createLegacySchema(SqliteAdapter $adapter): void
{
    $adapter->execute(
        'CREATE TABLE ainexus_conversations (id TEXT NOT NULL PRIMARY KEY, agent_class TEXT NOT NULL, title TEXT NOT NULL, created_at TEXT NULL, updated_at TEXT NULL)',
    );
    $adapter->execute(
        'CREATE TABLE ainexus_messages (id TEXT NOT NULL PRIMARY KEY, conversation_id TEXT NOT NULL, role TEXT NOT NULL, content TEXT NULL, attachments TEXT NOT NULL, tool_calls TEXT NOT NULL, tool_results TEXT NOT NULL, usage TEXT NOT NULL, prompt_tokens INTEGER NULL, completion_tokens INTEGER NULL, duration_ms INTEGER NULL, meta TEXT NOT NULL, metadata TEXT NOT NULL, created_at TEXT NULL)',
    );
    $adapter->execute(
        'CREATE TABLE ainexus_tool_invocations (id TEXT NOT NULL PRIMARY KEY, conversation_id TEXT NOT NULL, message_id TEXT NULL, invocation_id TEXT NOT NULL, tool_invocation_id TEXT NOT NULL, type TEXT NOT NULL, name TEXT NOT NULL, arguments TEXT NOT NULL, result TEXT NULL, status TEXT NOT NULL, provider_status TEXT NULL, error TEXT NULL, duration_ms INTEGER NULL, started_at TEXT NULL, finished_at TEXT NULL, created_at TEXT NULL)',
    );
}

/**
 * @return \UpgradeAiNexusMessagesForAi21
 */
function legacyMigration(): UpgradeAiNexusMessagesForAi21
{
    require_once __DIR__ . '/../config/Migrations/20260101000004_UpgradeAiNexusMessagesForAi21.php';

    return new UpgradeAiNexusMessagesForAi21(20260101000004);
}

/**
 * @return \AddAiNexusToolCorrelation
 */
function correlationMigration(): AddAiNexusToolCorrelation
{
    require_once __DIR__ . '/../config/Migrations/20260101000005_AddAiNexusToolCorrelation.php';

    return new AddAiNexusToolCorrelation(20260101000005);
}

/**
 * @param \Migrations\Db\Adapter\SqliteAdapter $adapter Isolated adapter.
 * @return \AddAiNexusToolApprovals
 */
function approvalStorageMigration(): AddAiNexusToolApprovals
{
    require_once __DIR__ . '/../config/Migrations/20260101000006_AddAiNexusToolApprovals.php';

    return new AddAiNexusToolApprovals(20260101000006);
}

/**
 * @return \AddStepObservationsToAiNexusMessages
 */
function stepObservationStorageMigration(): AddStepObservationsToAiNexusMessages
{
    require_once __DIR__ . '/../config/Migrations/20260101000007_AddStepObservationsToAiNexusMessages.php';

    return new AddStepObservationsToAiNexusMessages(20260101000007);
}

/**
 * Column names of an isolated table.
 *
 * @param \Migrations\Db\Adapter\SqliteAdapter $adapter Isolated adapter.
 * @param string $table Table name.
 * @return array<int, string>
 */
function isolatedColumns(SqliteAdapter $adapter, string $table): array
{
    return array_column($adapter->fetchAll("PRAGMA table_info({$table})"), 'name');
}
