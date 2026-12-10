<?php

namespace App\Services\QuestSafety;

use Illuminate\Database\Connection;

class WorldLoader
{
    public const TABLES = ['quests', 'quest_steps', 'quest_step_auto_progresses', 'quest_step_auto_progress_mobs', 'dialogs', 'dialog_nodes', 'dialog_node_options', 'dialog_edges', 'npcs', 'npc_locations', 'base_npcs', 'maps', 'doors', 'base_items', 'base_npc_loots', 'shop_items', 'shops', 'renewable_map_items', 'respawn_points', 'dialog_counters', 'base_npc_mob_species', 'hotel_rooms', 'seasonal_events', 'quest_seasonal_events', 'base_npc_seasonal_events'];

    public function load(Connection $connection): WorldSnapshot
    {
        return app(SnapshotRepository::class)->current($connection);
    }

    /** Normalize compact, durably captured pages; map collision strings remain lazy. */
    public function normalize(array $tables, array $missing, string $connectionName, string $hash, ?\Closure $geometry = null): WorldSnapshot
    {
        $keyed = fn (string $table): array => array_column($tables[$table], null, 'id');
        $base = $keyed('base_npcs');
        $options = [];
        foreach ($tables['dialog_node_options'] as $option) {
            $option['rules'] = $this->json($option['rules'] ?? null);
            $option['additional_actions'] = $this->json($option['additional_actions'] ?? null);
            $options[$option['node_id']][] = $option;
        }
        $nodes = [];
        foreach ($tables['dialog_nodes'] as $node) {
            $node['dialog_id'] = (int) $node['source_dialog_id'];
            $node['additional_actions'] = $this->json($node['additional_actions'] ?? null);
            $node['action_data'] = $this->json($node['action_data'] ?? null);
            $node['options'] = $options[$node['id']] ?? [];
            usort($node['options'], fn ($a, $b): int => [($a['order'] ?? 0), $a['id']] <=> [($b['order'] ?? 0), $b['id']]);
            $nodes[$node['id']] = $node;
        }
        $locations = [];
        foreach ($tables['npc_locations'] as $location) {
            $locations[$location['npc_id']][] = $location;
        }
        $npcs = [];
        foreach ($tables['npcs'] as $npc) {
            if (! ($npc['enabled'] ?? true)) {
                continue;
            }
            $npc['locations'] = $locations[$npc['id']] ?? [];
            $npc['base'] = $base[$npc['base_npc_id']] ?? [];
            $npcs[$npc['id']] = $npc;
        }
        $maps = [];
        foreach ($tables['maps'] as $map) {
            $maps[$map['id']] = [...$map, 'width' => (int) $map['x'], 'height' => (int) $map['y'], 'collision' => $map['col'] ?? null];
        }
        $items = [];
        foreach ($tables['base_items'] as $item) {
            if (($item['deleted_at'] ?? null) !== null) {
                continue;
            }
            $item['attributes'] = $this->json($item['attributes'] ?? null);
            $items[$item['id']] = $item;
        }
        $steps = $keyed('quest_steps');
        foreach ($tables['quest_step_auto_progresses'] as $progress) {
            $progress['mobs'] = array_values(array_filter($tables['quest_step_auto_progress_mobs'], fn ($mob): bool => $mob['quest_step_auto_progress_id'] === $progress['id']));
            $steps[$progress['quest_step_id']]['auto_progress'] = $progress;
        }
        $edges = array_map(fn ($edge): array => [...$edge, 'rules' => $this->json($edge['rules'] ?? null)], $tables['dialog_edges']);
        $doors = $tables['doors'];
        foreach ($doors as &$door) {
            foreach ($tables['hotel_rooms'] as $room) {
                if ($room['door_id'] === $door['id']) {
                    $door['hotel_room_id'] = $room['id'];
                }
            }
        }
        unset($door);
        $data = ['quests' => $keyed('quests'), 'steps' => $steps, 'nodes' => $nodes, 'edges' => $edges,
            'dialogs' => $keyed('dialogs'), 'npcs' => $npcs, 'maps' => $maps, 'doors' => $doors, 'items' => $items,
            'loot' => $tables['base_npc_loots'], 'shop_items' => $tables['shop_items'], 'renewable_items' => $tables['renewable_map_items'],
            'respawns' => $keyed('respawn_points'), 'species' => $tables['base_npc_mob_species'], 'missing_tables' => $missing,
            'shops' => $keyed('shops'), 'counters' => $keyed('dialog_counters'), 'seasons' => $keyed('seasonal_events'), 'quest_seasons' => $tables['quest_seasonal_events'], 'npc_seasons' => $tables['base_npc_seasonal_events'],
            'default_respawn' => config('quest_safety.default_respawns.'.$connectionName)];
        $data['hash'] = $hash;

        return new WorldSnapshot($data, $geometry);
    }

    public function compact(string $table, array $row): array
    {
        $columns = match ($table) {
            'quests','dialogs' => ['id', 'name'],
            'dialog_nodes' => ['id', 'source_dialog_id', 'type', 'content', 'action_data', 'additional_actions', 'shop_id', 'hotel_id'],
            'dialog_node_options' => ['id', 'node_id', 'label', 'order', 'rules', 'additional_action', 'additional_actions', 'cooldown'],
            'base_npcs' => ['id', 'name', 'type', 'category', 'guaranteed_loot'],
            'npcs' => ['id', 'dialog_id', 'base_npc_id', 'enabled'],
            'npc_locations' => ['id', 'npc_id', 'map_id', 'x', 'y'],
            'dialog_edges' => ['id', 'source_node_id', 'source_option_id', 'target_node_id', 'source_handle', 'target_handle', 'rules'],
            'maps' => ['id', 'name', 'x', 'y', 'is_internal', 'respawn_point_id', 'is_teleport_locked'],
            'base_items' => ['id', 'name', 'category', 'attributes', 'specific_currency_price', 'deleted_at'],
            default => array_keys($row),
        };
        $row = array_intersect_key($row, array_flip($columns));
        unset($row['created_at'], $row['updated_at']);
        if ($table === 'base_items') {
            $row['attributes'] = array_intersect_key($this->json($row['attributes'] ?? null), array_flip(['teleportTo', 'quantity', 'needLevel', 'isNonStoreableInDeposit']));
        }

        return $row;
    }

    private function json(mixed $value): array
    {
        return is_string($value) ? (json_decode($value, true, flags: JSON_THROW_ON_ERROR) ?? []) : (array) ($value ?? []);
    }
}
