<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Store per-step inspector observations on dashboard messages.
 */
class AddStepObservationsToAiNexusMessages extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('ainexus_messages')
            ->addColumn('step_observations', 'text', ['null' => true, 'default' => null])
            ->update();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->ensureEmpty();
        $this->table('ainexus_messages')
            ->removeColumn('step_observations')
            ->update();
    }

    /**
     * Refuse to drop step observations while any are stored.
     *
     * @return void
     */
    protected function ensureEmpty(): void
    {
        $count = $this->getAdapter()->fetchRow(
            'SELECT COUNT(*) AS total FROM ainexus_messages WHERE step_observations IS NOT NULL',
        )['total'] ?? 0;

        if ((int)$count > 0) {
            throw new RuntimeException(
                'AiNexus messages hold step observations. Back up any history you need, ' .
                'then explicitly run bin/cake ainexus clear before rolling back step observations.',
            );
        }
    }
}
