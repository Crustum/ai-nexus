<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Command;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Database\Schema\CollectionInterface as SchemaCollection;
use Cake\Datasource\ConnectionManager;
use Crustum\Ai\Filesystem\FilesystemRegistry;
use Override;

/**
 * Clear all dashboard conversation history, including stored attachments.
 *
 * Works straight on the storage connection with raw SQL and never builds
 * table or repository objects, so it also runs on a half-migrated schema
 * where entity column mappings no longer match the database.
 *
 * Usage:
 * ```
 * bin/cake ai_nexus clear
 * ```
 */
class ClearCommand extends AiNexusCommand
{
    /**
     * Tables wiped by the command, children first.
     *
     * @var list<string>
     */
    private const array TABLES = [
        'ainexus_tool_invocations',
        'ainexus_messages',
        'ainexus_conversations',
    ];

    /**
     * The command name.
     *
     * @inheritDoc
     */
    #[Override]
    public static function defaultName(): string
    {
        return 'ai_nexus clear';
    }

    /**
     * The command description.
     *
     * @inheritDoc
     */
    #[Override]
    public static function getDescription(): string
    {
        return 'Clear all AiNexus conversation history, including stored attachments';
    }

    /**
     * Delete every conversation with its messages, tool rows, and files.
     *
     * @inheritDoc
     */
    #[Override]
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        $connection = $this->storageConnection();
        $schema = $connection->getSchemaCollection();
        $existing = array_values(array_intersect(
            self::TABLES,
            $schema->listTables(),
        ));

        if ($existing === []) {
            $io->out('Cleared 0 AiNexus conversation(s).');

            return static::CODE_SUCCESS;
        }

        if ($this->hasRunningApprovals($connection, $schema)) {
            $io->error('An approval continuation is running. Reload the conversation before deleting it.');

            return static::CODE_ERROR;
        }

        $count = $this->countConversations($connection, $existing);

        $connection->transactional(function () use ($connection, $schema, $existing): void {
            $this->deleteAttachmentFiles($connection, $schema);

            foreach ($existing as $table) {
                $this->truncate($connection, $table);
            }
        });

        $io->out("Cleared {$count} AiNexus conversation(s).");

        return static::CODE_SUCCESS;
    }

    /**
     * The storage connection without building any table object.
     *
     * @return \Cake\Database\Connection
     */
    private function storageConnection(): Connection
    {
        $name = Configure::read('AiNexus.storage.connection');

        $connection = ConnectionManager::get(is_string($name) && $name !== '' ? $name : 'default');

        assert($connection instanceof Connection);

        return $connection;
    }

    /**
     * Check for running approval continuations when the schema tracks them.
     *
     * @param \Cake\Database\Connection $connection Storage connection.
     * @param \Cake\Database\Schema\CollectionInterface $schema Schema reflection.
     * @return bool True when a running approval blocks the wipe.
     */
    private function hasRunningApprovals(Connection $connection, SchemaCollection $schema): bool
    {
        if (!in_array('ainexus_messages', $schema->listTables(), true)) {
            return false;
        }

        if (!in_array('approval_state', $schema->describe('ainexus_messages')->columns(), true)) {
            return false;
        }

        $row = $connection
            ->execute('SELECT COUNT(*) AS c FROM ainexus_messages WHERE approval_state = ?', ['running'])
            ->fetch('assoc');

        return is_array($row) && (int)($row['c'] ?? 0) > 0;
    }

    /**
     * Count stored conversations when the table exists.
     *
     * @param \Cake\Database\Connection $connection Storage connection.
     * @param list<string> $existing Existing dashboard tables.
     * @return int Conversation count.
     */
    private function countConversations(Connection $connection, array $existing): int
    {
        if (!in_array('ainexus_conversations', $existing, true)) {
            return 0;
        }

        $row = $connection
            ->execute('SELECT COUNT(*) AS c FROM ainexus_conversations')
            ->fetch('assoc');

        return is_array($row) ? (int)($row['c'] ?? 0) : 0;
    }

    /**
     * Remove uploaded attachment files belonging to stored conversations.
     *
     * Skipped entirely when the schema has no attachment payload to read.
     *
     * @param \Cake\Database\Connection $connection Storage connection.
     * @param \Cake\Database\Schema\CollectionInterface $schema Schema reflection.
     * @return void
     */
    private function deleteAttachmentFiles(Connection $connection, SchemaCollection $schema): void
    {
        if (!in_array('ainexus_messages', $schema->listTables(), true)) {
            return;
        }

        $columns = $schema->describe('ainexus_messages')->columns();

        if (!in_array('attachments', $columns, true) || !in_array('role', $columns, true)) {
            return;
        }

        $fallbackDisk = Configure::read('AiNexus.storage.attachments_disk', 'local');
        $fallbackDisk = is_string($fallbackDisk) && $fallbackDisk !== '' ? $fallbackDisk : 'local';

        $rows = $connection
            ->execute("SELECT attachments FROM ainexus_messages WHERE role = 'user'")
            ->fetchAll('assoc');

        foreach ($rows as $row) {
            $attachments = is_array($row['attachments'] ?? null)
                ? $row['attachments']
                : json_decode((string)($row['attachments'] ?? ''), true);

            if (!is_array($attachments)) {
                continue;
            }

            foreach ($attachments as $attachment) {
                if (
                    !is_array($attachment)
                    || !isset($attachment['path'])
                    || !is_string($attachment['path'])
                    || $attachment['path'] === ''
                ) {
                    continue;
                }

                $disk = $attachment['filesystem'] ?? $attachment['disk'] ?? $fallbackDisk;
                $disk = is_string($disk) && $disk !== '' ? $disk : $fallbackDisk;
                $operator = FilesystemRegistry::get($disk);

                if ($operator->fileExists($attachment['path'])) {
                    $operator->delete($attachment['path']);
                }
            }
        }
    }

    /**
     * Empty the given table.
     *
     * SQLite has no TRUNCATE, so it falls back to DELETE there; every other
     * driver truncates. No foreign keys exist between the dashboard tables,
     * so no cascade clause is needed anywhere.
     *
     * @param \Cake\Database\Connection $connection Storage connection.
     * @param string $table Table name.
     * @return void
     */
    private function truncate(Connection $connection, string $table): void
    {
        if ($connection->getDriver() instanceof Sqlite) {
            $connection->execute("DELETE FROM {$table}");

            return;
        }

        $connection->execute("TRUNCATE TABLE {$table}");
    }
}
