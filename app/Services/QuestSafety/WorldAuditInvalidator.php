<?php

namespace App\Services\QuestSafety;

use Illuminate\Database\Connection;

class WorldAuditInvalidator
{
    public function invalidate(Connection $connection): void
    {
        if (! $connection->getSchemaBuilder()->hasTable('quest_safety_state')) {
            return;
        }
        // Keep invalidation in the writer's transaction: rollback restores both data and freshness.
        $values = ['is_dirty' => true];
        if ($connection->getSchemaBuilder()->hasColumn('quest_safety_state', 'change_sequence')) {
            $values['change_sequence'] = $connection->raw('change_sequence + 1');
        }
        $connection->table('quest_safety_state')->where('id', 1)->update($values);
    }
}
