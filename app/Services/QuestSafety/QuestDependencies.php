<?php

namespace App\Services\QuestSafety;

class QuestDependencies
{
    public function __construct(private readonly MapCorridors $corridors) {}

    /** Rebuild from current providers and topology, including newly added relations, rather than only the previous read set. */
    public function scope(WorldSnapshot $world, int $quest): array
    {
        $data = $world->data;
        $dialogs = array_fill_keys($world->relatedDialogs($quest), true);
        $questDialogs = $dialogs;
        $quests = [$quest => true];
        $items = $counters = $anchors = $bases = $shops = $maps = [];
        $read = function (mixed $value, bool $includeRewards = true) use (&$read, &$items, &$counters, &$anchors, &$quests, $world): void {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $entry) {
                if ($key === 'addItems' && ! $includeRewards) {
                    continue;
                }
                if (in_array($key, ['items', 'equippedItems', 'addItems'], true)) {
                    foreach ((array) ($entry['value'] ?? []) as $item) {
                        if (is_numeric($item)) {
                            $items[(int) $item] = true;
                        }
                    }
                }
                if (in_array($key, ['dialogCounter', 'addDialogCounter', 'resetDialogCounter'], true) && isset($entry['value'])) {
                    $counters[(int) $entry['value']] = true;
                }
                if ($key === 'teleportation' && isset($entry['mapId'])) {
                    $anchors[(int) $entry['mapId']] = true;
                }
                $read($entry, $includeRewards);
            }
            foreach ($world->refs($value) as $id) {
                $quests[$id] = true;
            }
        };
        $graph = [];
        $directed = [];
        $link = function (int $from, int $to) use (&$graph, &$directed): void {
            $graph[$from][$to] = $graph[$to][$from] = true;
            $directed[$from][$to] = true;
        };
        foreach ($data['doors'] as $door) {
            $link((int) $door['map_id'], (int) $door['go_map_id']);
        }
        $publicTransport = $deposits = [];
        $publicNodes = $this->publicNodes($world);
        foreach ($data['nodes'] as $node) {
            if ($node['type'] === 'teleportation' && isset($publicNodes[$node['id']])) {
                $publicTransport[$node['dialog_id']][] = $node['action_data']['teleportation']['mapId'] ?? null;
            }
            foreach ($node['options'] as $option) {
                if (isset($publicNodes[$node['id']]) && $world->refs($option) === [] && in_array($option['additional_action'] ?? null, ['SHOW_DEPOSIT', 'SHOW_CLAN_DEPOSIT'], true)) {
                    $deposits[$node['dialog_id']] = true;
                }
            }
        }
        foreach ($data['npcs'] as $npc) {
            foreach ($publicTransport[$npc['dialog_id'] ?? 0] ?? [] as $to) {
                if ($to !== null) {
                    foreach ($npc['locations'] as $location) {
                        $link((int) $location['map_id'], (int) $to);
                    }
                }
            }
        }
        $external = $externalBases = $externalShops = [];
        foreach ($data['npcs'] as $npc) {
            if (! array_filter($npc['locations'], fn ($l) => ! ($data['maps'][$l['map_id']]['is_internal'] ?? false))) {
                continue;
            }
            $externalBases[$npc['base_npc_id']] = true;
            foreach ($world->nodesByDialog[$npc['dialog_id'] ?? 0] ?? [] as $node) {
                if ($node['type'] === 'shop' && isset($node['shop_id'])) {
                    $externalShops[$node['shop_id']] = true;
                }
            }
        }
        foreach ($data['loot'] as $loot) {
            if (isset($externalBases[$loot['base_npc_id']])) {
                $external[$loot['base_item_id']] = true;
            }
        }
        foreach ($data['shop_items'] as $slot) {
            if (isset($externalShops[$slot['shop_id']])) {
                $external[$slot['item_id']] = true;
            }
        }
        foreach ($data['renewable_items'] as $source) {
            if (! ($data['maps'][$source['map_id']]['is_internal'] ?? false)) {
                $external[$source['base_item_id']] = true;
            }
        }
        foreach ($data['items'] as $item) {
            if (isset($external[$item['id']], $item['attributes']['teleportTo']) && ($item['category'] ?? null) === 'consumable') {
                $items[$item['id']] = true;
                $to = $item['attributes']['teleportTo'];
                if (isset($to[0])) {
                    $anchors[(int) $to[0]] = true;
                }
            }
        }
        $passes = 0;
        $deadline = microtime(true) + 10;
        $navigator = new WorldNavigator($world, new \App\Services\GridPathfinder);
        foreach ($data['steps'] as $step) {
            if ($step['quest_id'] !== $quest) {
                continue;
            }
            foreach ($step['auto_progress']['mobs'] ?? [] as $target) {
                if (isset($target['base_npc_id'])) {
                    $bases[$target['base_npc_id']] = true;
                }
                foreach ($data['species'] ?? [] as $species) {
                    if (isset($target['mob_species_id']) && $target['mob_species_id'] === $species['mob_species_id']) {
                        $bases[$species['base_npc_id']] = true;
                    }
                }
            }
        }
        do {
            if (++$passes > 64 || microtime(true) > $deadline) {
                return ['world' => $world, 'hash' => hash('sha256', 'full-world:'.$world->data['hash']), 'keys' => ['scope' => 'full_world_dependency_budget'], 'uncertainty' => ['dependency_scope_budget']];
            }
            $before = serialize([$dialogs, $quests, $items, $counters, $anchors, $bases, $shops, $maps]);
            foreach ($data['nodes'] as $node) {
                foreach ([$node['additional_actions'], ...array_column($node['options'], 'additional_actions')] as $actions) {
                    if (array_intersect_key(array_fill_keys((array) ($actions['addItems']['value'] ?? []), true), $items) !== []) {
                        $dialogs[$node['dialog_id']] = true;
                    }
                }
                if (isset($dialogs[$node['dialog_id']])) {
                    $read($node, isset($questDialogs[$node['dialog_id']]));
                    if (isset($node['shop_id'])) {
                        $shops[$node['shop_id']] = true;
                    }
                    foreach ($world->edgesByNode[$node['id']] ?? [] as $edge) {
                        $read($edge['rules']);
                        if (isset($data['nodes'][$edge['target_node_id']])) {
                            $dialogs[$data['nodes'][$edge['target_node_id']]['dialog_id']] = true;
                        }
                    }
                    foreach ($node['options'] as $option) {
                        foreach ($world->edgesByOption[$option['id']] ?? [] as $edge) {
                            $read($edge['rules']);
                            if (isset($data['nodes'][$edge['target_node_id']])) {
                                $dialogs[$data['nodes'][$edge['target_node_id']]['dialog_id']] = true;
                            }
                        }
                    }
                    if ($node['type'] === 'teleportation' && isset($node['action_data']['teleportation']['mapId'])) {
                        foreach ($data['npcs'] as $npc) {
                            if (($npc['dialog_id'] ?? null) === $node['dialog_id']) {
                                foreach ($npc['locations'] as $location) {
                                    $link((int) $location['map_id'], (int) $node['action_data']['teleportation']['mapId']);
                                }
                            }
                        }
                    }
                }
            }
            foreach (array_keys($items) as $item) {
                if (isset($data['items'][$item]['attributes']['teleportTo'][0])) {
                    $anchors[(int) $data['items'][$item]['attributes']['teleportTo'][0]] = true;
                }
            }
            foreach ($data['loot'] as $loot) {
                if (isset($items[$loot['base_item_id']])) {
                    $bases[$loot['base_npc_id']] = true;
                }
            }
            foreach ($data['shop_items'] as $slot) {
                if (! isset($items[$slot['item_id']])) {
                    continue;
                }
                $shops[$slot['shop_id']] = true;
                $currency = $data['shops'][$slot['shop_id']]['currency_item_id'] ?? null;
                if ($currency !== null) {
                    $items[$currency] = true;
                }
                foreach ($data['nodes'] as $node) {
                    if (($node['shop_id'] ?? null) === $slot['shop_id']) {
                        $dialogs[$node['dialog_id']] = true;
                    }
                }
            }
            foreach ($data['renewable_items'] as $source) {
                if (isset($items[$source['base_item_id']])) {
                    $anchors[$source['map_id']] = true;
                }
            }
            foreach ($data['npcs'] as $npc) {
                if (isset($dialogs[$npc['dialog_id'] ?? 0]) || isset($bases[$npc['base_npc_id']])) {
                    $bases[$npc['base_npc_id']] = true;
                    foreach ($npc['locations'] as $location) {
                        $anchors[$location['map_id']] = true;
                    }
                }
            }
            $maps = $this->corridors->select($graph, array_fill_keys(array_map(fn ($id) => 'm:'.$id, array_keys($anchors)), true));
            $anchors += $this->corridors->bypasses($graph, $maps, $data['doors'], $navigator->region(...));
            $reachable = $this->reachable($directed, array_keys($maps));
            foreach ($data['npcs'] as $npc) {
                foreach ($npc['locations'] as $location) {
                    if (isset($reachable[$location['map_id']]) && isset($deposits[$npc['dialog_id'] ?? 0])) {
                        $dialogs[$npc['dialog_id']] = true;
                    }
                    if (isset($reachable[$location['map_id']]) && isset($publicTransport[$npc['dialog_id'] ?? 0])) {
                        $dialogs[$npc['dialog_id']] = true;
                    }
                }
            }
            foreach ($directed as $from => $targets) {
                foreach (array_keys($targets) as $to) {
                    if (isset($reachable[$from]) && ! isset($directed[$to][$from])) {
                        $anchors[$from] = $anchors[$to] = true;
                    }
                }
            }
            foreach (array_keys($maps) as $id) {
                $respawn = $data['respawns'][$data['maps'][$id]['respawn_point_id'] ?? 0] ?? ($data['default_respawn'] ?? null);
                if ($respawn !== null) {
                    $anchors[$respawn['map_id']] = true;
                }
            }
            foreach ($data['doors'] as $door) {
                if (isset($maps[$door['map_id']], $maps[$door['go_map_id']]) && isset($door['required_base_item_id'])) {
                    $items[$door['required_base_item_id']] = true;
                }
            }
        } while ($before !== serialize([$dialogs, $quests, $items, $counters, $anchors, $bases, $shops, $maps]));

        $scoped = $data;
        unset($scoped['hash']);
        $scoped['quests'] = array_intersect_key($data['quests'], $quests);
        $scoped['steps'] = array_filter($data['steps'], fn ($s) => isset($quests[$s['quest_id']]));
        $scoped['dialogs'] = array_intersect_key($data['dialogs'] ?? [], $dialogs);
        $scoped['nodes'] = array_filter($data['nodes'], fn ($n) => isset($dialogs[$n['dialog_id']]));
        $scoped['edges'] = array_filter($data['edges'], fn ($e) => isset($scoped['nodes'][$e['source_node_id'] ?? ($world->options[$e['source_option_id']]['node_id'] ?? 0)]));
        $scoped['maps'] = array_intersect_key($data['maps'], $maps);
        $scoped['npcs'] = [];
        foreach ($data['npcs'] as $id => $npc) {
            $npc['locations'] = array_values(array_filter($npc['locations'], fn ($l) => isset($maps[$l['map_id']])));
            if ($npc['locations'] !== []) {
                $scoped['npcs'][$id] = $npc;
            }
        }
        $scoped['doors'] = array_filter($data['doors'], fn ($d) => isset($maps[$d['map_id']], $maps[$d['go_map_id']]));
        $scoped['items'] = array_intersect_key($data['items'], $items);
        $scoped['shops'] = array_intersect_key($data['shops'] ?? [], $shops);
        $scoped['shop_items'] = array_filter($data['shop_items'], fn ($s) => isset($items[$s['item_id']], $shops[$s['shop_id']]));
        $scoped['loot'] = array_filter($data['loot'], fn ($l) => isset($items[$l['base_item_id']], $bases[$l['base_npc_id']]));
        $scoped['renewable_items'] = array_filter($data['renewable_items'], fn ($r) => isset($items[$r['base_item_id']], $maps[$r['map_id']]));
        $scoped['counters'] = array_intersect_key($data['counters'] ?? [], $counters);
        $scoped['respawns'] = array_filter($data['respawns'], fn ($r) => isset($maps[$r['map_id']]));
        $scoped['species'] = array_filter($data['species'] ?? [], fn ($s) => isset($bases[$s['base_npc_id']]));
        $scoped['quest_seasons'] = array_filter($data['quest_seasons'] ?? [], fn ($s) => isset($quests[$s['quest_id']]));
        $scoped['npc_seasons'] = array_filter($data['npc_seasons'] ?? [], fn ($s) => isset($bases[$s['base_npc_id']]));
        $seasons = array_fill_keys([...array_column($scoped['quest_seasons'], 'seasonal_event_id'), ...array_column($scoped['npc_seasons'], 'seasonal_event_id')], true);
        $scoped['seasons'] = array_intersect_key($data['seasons'] ?? [], $seasons);
        $fingerprint = $scoped;
        foreach (['edges', 'doors', 'loot', 'shop_items', 'renewable_items', 'species', 'quest_seasons', 'npc_seasons'] as $collection) {
            $fingerprint[$collection] = [];
            foreach ($scoped[$collection] as $row) {
                $identity = $row['id'] ?? hash('sha256', json_encode($this->canonical($row), JSON_THROW_ON_ERROR));
                $fingerprint[$collection][$identity] = $row;
            }
        }
        foreach (array_keys($maps) as $id) {
            if (isset($fingerprint['maps'][$id])) {
                $fingerprint['maps'][$id]['collision'] = $world->geometryHash($id);
            }
        }
        $hash = hash('sha256', json_encode($this->canonical($fingerprint), JSON_THROW_ON_ERROR));
        $keys = [];
        foreach (['quests', 'dialogs', 'maps', 'npcs', 'items', 'counters', 'shops'] as $kind) {
            $keys[$kind] = $kind === 'dialogs' ? array_keys($dialogs) : array_keys($scoped[$kind]);
            sort($keys[$kind]);
        }

        return ['world' => $world->withData([...$scoped, 'hash' => $world->data['hash']]), 'hash' => $hash, 'keys' => $keys];
    }

    private function publicNodes(WorldSnapshot $world): array
    {
        $queue = array_values($world->starts);
        $seen = [];
        for ($i = 0; $i < count($queue); $i++) {
            $id = $queue[$i];
            if (isset($seen[$id])) {
                continue;
            }
            $node = $world->data['nodes'][$id] ?? null;
            if ($node === null || $world->refs([$node['additional_actions'], $node['action_data']]) !== []) {
                continue;
            }
            $seen[$id] = true;
            $edges = $world->edgesByNode[$id] ?? [];
            foreach ($node['options'] as $option) {
                if ($world->refs($option) === []) {
                    $edges = [...$edges, ...($world->edgesByOption[$option['id']] ?? [])];
                }
            }
            foreach ($edges as $edge) {
                if ($world->refs($edge['rules']) === [] && isset($edge['target_node_id'])) {
                    $queue[] = $edge['target_node_id'];
                }
            }
        }

        return $seen;
    }

    private function reachable(array $graph, array $roots): array
    {
        $seen = array_fill_keys($roots, true);
        for ($i = 0; $i < count($roots); $i++) {
            foreach (array_keys($graph[$roots[$i]] ?? []) as $next) {
                if (! isset($seen[$next])) {
                    $seen[$next] = true;
                    $roots[] = $next;
                }
            }
        }

        return $seen;
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        unset($value['created_at'], $value['updated_at']);
        ksort($value);

        return array_map($this->canonical(...), $value);
    }
}
