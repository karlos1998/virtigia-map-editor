<?php

namespace App\Services\QuestSafety;

use App\Services\GridPathfinder;

class SpatialAudit
{
    public function __construct(private readonly GridPathfinder $paths) {}

    public function inspect(WorldSnapshot $world, int $questId, array $dialogs, array $settings = [], array $checkpoint = []): array
    {
        $started = microtime(true);
        $elapsed = (float) ($checkpoint['elapsed'] ?? 0);
        $cache = $checkpoint['probes'] ?? [];
        $deadline = microtime(true) + (float) ($settings['max_spatial_seconds'] ?? 10);
        $probesUsed = 0;
        $navigator = new WorldNavigator($world, $this->paths);
        $entries = [];
        $issues = [];
        $unknown = $checkpoint['unknown'] ?? [];
        $canPause = fn () => ($settings['checkpointed'] ?? false) && $elapsed + microtime(true) - $started < (float) ($settings['max_seconds'] ?? 300);
        $pause = function () use (&$cache, &$unknown, $navigator, $elapsed, $started): array {
            return ['paused' => true, 'checkpoint' => ['probes' => $cache, 'unknown' => array_values(array_unique([...$unknown, ...array_keys($navigator->unknown)])), 'elapsed' => $elapsed + microtime(true) - $started]];
        };
        foreach ($world->data['doors'] as $door) {
            $entries[$door['go_map_id']][] = ['map_id' => $door['go_map_id'], 'x' => $door['go_x'], 'y' => $door['go_y'], 'source' => 'door #'.$door['id']];
        }
        foreach ($world->data['respawns'] as $respawn) {
            $entries[$respawn['map_id']][] = [...$respawn, 'source' => 'respawn'];
        }
        foreach ($world->data['nodes'] as $node) {
            if ($node['type'] !== 'teleportation') {
                continue;
            }
            $p = $node['action_data']['teleportation'] ?? [];
            if (! isset($p['mapId'],$p['x'],$p['y'])) {
                continue;
            }
            $point = ['map_id' => $p['mapId'], 'x' => $p['x'], 'y' => $p['y'], 'source' => 'dialog node #'.$node['id']];
            $entries[$p['mapId']][] = $point;
            if (in_array($node['dialog_id'], $dialogs, true)) {
                $key = 'teleport:'.$node['id'];
                if (! isset($cache[$key])) {
                    if (microtime(true) > $deadline) {
                        if ($canPause()) {
                            return $pause();
                        }$unknown[] = 'spatial_time_budget';

                        continue;
                    }
                    $map = $world->map($p['mapId']);
                    $probe = $this->paths->flood($map, $point, $navigator->blockers($p['mapId']));
                    $cache[$key] = ['status' => $probe['status']];
                }
                $probe = $cache[$key];
                if ($probe['status'] !== 'ready') {
                    $issues[] = $this->issue($questId, 'invalid_teleport_landing', $node['dialog_id'], $node['id'], null, $point,
                        'Teleport ląduje na zablokowanym polu albo poza znaną siatką mapy.', [['position' => $point, 'status' => $probe['status']]], 'suspected');
                }
            }
        }
        foreach ($world->data['npcs'] as $npc) {
            if (microtime(true) > $deadline) {
                if ($canPause()) {
                    return $pause();
                }
                $unknown[] = 'spatial_time_budget';
                break;
            }
            if (! in_array($npc['dialog_id'], $dialogs, true)) {
                continue;
            }
            $locations = [];
            $anyReachable = false;
            foreach ($npc['locations'] as $locationIndex => $location) {
                $map = $world->map($location['map_id']);
                if (($map['is_internal'] ?? false)) {
                    continue;
                }
                $probes = [];
                $incomplete = false;
                foreach ($entries[$location['map_id']] ?? [] as $entryIndex => $entry) {
                    $key = 'npc:'.$npc['id'].':'.$locationIndex.':'.$entryIndex;
                    if (isset($cache[$key])) {
                        if ($cache[$key]['status'] === 'reachable') {
                            $anyReachable = true;
                            break;
                        }
                        $probes[] = $cache[$key];
                        if ($cache[$key]['status'] !== 'blocked') {
                            $incomplete = true;
                        }

continue;
                    }
                    if (microtime(true) > $deadline || ++$probesUsed > (int) ($settings['max_spatial_probes'] ?? 2000)) {
                        if ($canPause()) {
                            return $pause();
                        }
                        $unknown[] = 'spatial_probe_budget';
                        $incomplete = true;
                        break;
                    }
                    $route = $this->paths->find($map, $entry, $location, $navigator->blockers($location['map_id']), 1);
                    if ($route['status'] === 'reachable') {
                        $cache[$key] = ['status' => 'reachable'];
                        $anyReachable = true;
                        break;
                    }
                    if ($route['status'] !== 'blocked') {
                        $incomplete = true;
                    }
                    $withoutNpcs = $this->paths->find($map, $entry, $location, [], 1);
                    $blockers = [];
                    foreach ($withoutNpcs['path'] as $point) {
                        $id = $navigator->blockers($location['map_id'])[$point['y'] * ($map['width'] ?? 0) + $point['x']] ?? null;
                        if ($id !== null) {
                            $blockers[] = $id;
                        }
                    }
                    $cache[$key] = ['entry' => $entry, 'status' => $route['status'], 'closest' => $route['closest'], 'blocking_npc_ids' => array_values(array_unique($blockers)), 'path_ignoring_npcs' => $withoutNpcs['path']];
                    $probes[] = $cache[$key];
                }
                if ($anyReachable) {
                    break;
                }
                if ($probes === []) {
                    $unknown[] = 'no_known_entry:'.$location['map_id'];

                    continue;
                }
                $locations[] = ['position' => $location, 'probes' => $probes, 'incomplete' => $incomplete];
            }
            if (! $anyReachable && $locations !== []) {
                $issues[] = $this->issue($questId, 'npc_unreachable_from_entries', $npc['dialog_id'], null, $npc['id'], $locations[0]['position'],
                    'Nie ma dojścia do NPC z żadnego znanego wejścia. Uwzględniono stałe kolizje i NPC blokujących pola; moby potraktowano optymistycznie jako możliwe do pokonania. Teleporty dialogowe uwzględniono jako potencjalne wejścia.',
                    $locations, collect($locations)->contains(fn ($l) => $l['incomplete']) ? 'suspected' : 'confirmed_in_model');
            }
        }

        foreach ($issues as &$issue) {
            if ($navigator->unknown !== []) {
                $issue['certainty'] = 'suspected';
                $issue['assumptions'] = array_keys($navigator->unknown);
            }
            $issue['return_diagnostics'] = [];
            foreach ($issue['routes'] as $location) {
                foreach ($location['probes'] ?? [] as $probe) {
                    $names = [];
                    foreach ($probe['blocking_npc_ids'] as $id) {
                        $names[$id] = $world->data['npcs'][$id]['base']['name'] ?? 'NPC';
                    }
                    $issue['return_diagnostics'][] = ['npc_id' => $issue['npc_id'], 'name' => $world->data['npcs'][$issue['npc_id']]['base']['name'] ?? 'NPC', 'target' => $location['position'], 'entry' => $probe['entry'], 'blocking_npcs' => $names, 'path_ignoring_npcs' => $probe['path_ignoring_npcs'], 'route' => ['status' => $probe['status'], 'path' => []]];
                }
            }
        }
        unset($issue);

        return ['issues' => $issues, 'uncertainty' => array_values(array_unique([...$unknown, ...array_keys($navigator->unknown)]))];
    }

    private function issue(int $quest, string $code, ?int $dialog, ?int $node, ?int $npc, array $position, string $message, array $routes, string $certainty): array
    {
        return ['fingerprint' => hash('sha256', json_encode([$quest, $code, $dialog, $node, $npc, $position])), 'code' => $code, 'severity' => 'error', 'certainty' => $certainty, 'quest_id' => $quest, 'dialog_id' => $dialog, 'node_id' => $node, 'npc_id' => $npc, 'step_id' => null,
            'title' => $code === 'invalid_teleport_landing' ? 'Nieprawidłowe miejsce lądowania' : 'NPC odcięty od znanych wejść', 'message' => $message, 'position' => $position, 'routes' => $routes, 'trace' => [], 'assumptions' => [], 'professions' => []];
    }
}
