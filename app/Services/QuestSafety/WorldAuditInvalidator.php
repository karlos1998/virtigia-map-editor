<?php

namespace App\Services\QuestSafety;

use App\Models\QuestSafety\QuestSafetyState;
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
        QuestSafetyState::row($connection)->toBase()->update($values);
    }
}
