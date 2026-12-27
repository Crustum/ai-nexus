<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Store tool approval checkpoints on dashboard messages.
 */
class AddAiNexusToolApprovals extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('ainexus_messages')
            ->addColumn('approval_state', 'string', ['limit' => 25, 'null' => true, 'default' => null])
            ->addColumn('approval', 'text', ['null' => true, 'default' => null])
            ->update();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->ensureEmpty();
        $this->table('ainexus_messages')
            ->removeColumn('approval_state')
            ->removeColumn('approval')
            ->update();
    }

    /**
     * Refuse to drop approval checkpoints while any are stored.
     *
     * @return void
     */
    protected function ensureEmpty(): void
    {
        $count = $this->getAdapter()->fetchRow(
            'SELECT COUNT(*) AS total FROM ainexus_messages WHERE approval IS NOT NULL',
        )['total'] ?? 0;

        if ((int)$count > 0) {
            throw new RuntimeException(
                'AiNexus messages hold approval checkpoints. Back up any history you need, ' .
                'then explicitly run bin/cake ainexus clear before rolling back tool approvals.',
            );
        }
    }
}
