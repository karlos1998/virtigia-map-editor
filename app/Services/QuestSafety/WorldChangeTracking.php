<?php

namespace App\Services\QuestSafety;

use Illuminate\Database\Connection;

class WorldChangeTracking
{
    /** Database triggers cover query-builder bulk edits as well as ORM/MCP and direct SQL writes. */
    public function install(Connection $connection): void
    {
        foreach (WorldLoader::TABLES as $table) {
            if (! $connection->getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $name = $this->name($table, $event);
                $grammar = $connection->getQueryGrammar();
                $trigger = $grammar->wrap($name);
                $source = $grammar->wrapTable($table);
                $state = $grammar->wrapTable('quest_safety_state');
                $connection->unprepared('DROP TRIGGER IF EXISTS '.$trigger);
                $statement = 'UPDATE '.$state.' SET change_sequence = change_sequence + 1, is_dirty = 1 WHERE id = 1';
                $sql = 'CREATE TRIGGER '.$trigger.' AFTER '.$event.' ON '.$source;
                $sql .= $connection->getDriverName() === 'sqlite' ? ' BEGIN '.$statement.'; END' : ' FOR EACH ROW '.$statement;
                $connection->unprepared($sql);
            }
        }
    }

    public function remove(Connection $connection): void
    {
        foreach (WorldLoader::TABLES as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $connection->unprepared('DROP TRIGGER IF EXISTS '.$connection->getQueryGrammar()->wrap($this->name($table, $event)));
            }
        }
    }

    private function name(string $table, string $event): string
    {
        return 'quest_audit_'.substr(hash('sha256', $table.':'.$event), 0, 24);
    }
}
