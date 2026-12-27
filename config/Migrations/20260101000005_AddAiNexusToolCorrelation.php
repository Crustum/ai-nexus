<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Correlate tool observations with model call ids and their provider.
 *
 * Rolling back with observations still present is refused: dropping the
 * correlation columns would silently detach every recorded tool result.
 */
class AddAiNexusToolCorrelation extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('ainexus_tool_invocations')
            ->addColumn('tool_call_id', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('provider', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->update();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->ensureEmpty();
        $this->table('ainexus_tool_invocations')
            ->removeColumn('tool_call_id')
            ->removeColumn('provider')
            ->update();
    }

    /**
     * Refuse to detach recorded tool observations.
     *
     * @return void
     */
    protected function ensureEmpty(): void
    {
        $count = $this->getAdapter()->fetchRow('SELECT COUNT(*) AS total FROM ainexus_tool_invocations')['total'] ?? 0;

        if ((int)$count > 0) {
            throw new RuntimeException(
                'AiNexus tool storage holds observations. Back up any history you need, ' .
                'then explicitly run bin/cake ainexus clear before rolling back tool correlation.',
            );
        }
    }
}
