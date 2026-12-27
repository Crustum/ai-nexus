<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Upgrade dashboard messages for the 2.1 storage format.
 *
 * Refuses nonempty tables without modifying data: back up history, run
 * `bin/cake ainexus clear` on the existing installation, then migrate.
 */
class UpgradeAiNexusMessagesForAi21 extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->ensureEmpty();
        $table = $this->table('ainexus_messages');
        $table->removeColumn('tool_calls')
            ->removeColumn('tool_results')
            ->renameColumn('prompt_tokens', 'input_tokens')
            ->renameColumn('completion_tokens', 'output_tokens')
            ->addColumn('steps', 'text', ['null' => true, 'default' => null])
            ->addColumn('parts', 'text', ['null' => true, 'default' => null])
            ->addColumn('status', 'string', ['limit' => 25, 'null' => false, 'default' => 'completed'])
            ->update();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->ensureEmpty();
        $table = $this->table('ainexus_messages');
        $table->removeColumn('steps')
            ->removeColumn('parts')
            ->removeColumn('status')
            ->renameColumn('input_tokens', 'prompt_tokens')
            ->renameColumn('output_tokens', 'completion_tokens')
            ->addColumn('tool_calls', 'text', ['null' => false])
            ->addColumn('tool_results', 'text', ['null' => false])
            ->update();
    }

    /**
     * Refuse to migrate nonempty dashboard tables.
     *
     * @return void
     */
    protected function ensureEmpty(): void
    {
        foreach (['ainexus_conversations', 'ainexus_messages', 'ainexus_tool_invocations'] as $table) {
            $count = $this->getAdapter()->fetchRow('SELECT COUNT(*) AS total FROM ' . $table)['total'] ?? 0;

            if ((int)$count > 0) {
                throw new RuntimeException(
                    'AiNexus storage format has changed. Back up any history you need, stop traffic, ' .
                    'then explicitly run bin/cake ainexus clear on the existing installation before ' .
                    'migrating or rolling back. All three ainexus tables must be empty.',
                );
            }
        }
    }
}
