<?php

namespace App\Services\QuestSafety;

use App\Services\GridPathfinder;

class WorldNavigator
{
    private array $regions = [];

    private array $tileRegions = [];

    private array $closures = [];

    private array $blockers = [];

    public array $unknown = [];

    private int $tiles = 0;

    public function __construct(private readonly WorldSnapshot $world, private readonly GridPathfinder $paths, private readonly int $tileLimit = 1000000) {}

    public function blockers(int $mapId): array
    {
        if (isset($this->blockers[$mapId])) {
            return $this->blockers[$mapId];
        }
        $blocked = [];
        $map = $this->world->data['maps'][$mapId] ?? [];
        foreach ($this->world->npcsByMap[$mapId] ?? [] as $npc) {
            if (($npc['base']['type'] ?? null) === null) {
                $this->unknown['npc_type'] = true;
            }
            if ((int) ($npc['base']['type'] ?? 0) === 4 || ($npc['base']['category'] ?? 'NPC') === 'MOB') {
                continue;
            }
            $p = $npc['location'];
            $blocked[$p['y'] * ($map['width'] ?? 0) + $p['x']] = $npc['id'];
        }

        return $this->blockers[$mapId] = $blocked;
    }

    public function region(array $point): ?string
    {
        $mapId = $point['map_id'];
        $map = $this->world->data['maps'][$mapId] ?? [];
        if ($point['x'] < 0 || $point['y'] < 0 || $point['x'] >= ($map['width'] ?? 0) || $point['y'] >= ($map['height'] ?? 0)) {
            $this->unknown['invalid_coordinates:'.$mapId] = true;

            return null;
        }
        $index = $point['y'] * ($map['width'] ?? 0) + $point['x'];
        if (isset($this->tileRegions[$mapId][$index])) {
            return $this->tileRegions[$mapId][$index];
        }
        if ($this->tiles >= $this->tileLimit) {
            $this->unknown['geometry_budget'] = true;

            return null;
        }
        $flood = $this->paths->flood($map, $point, $this->blockers($mapId));
        if ($flood['status'] !== 'ready') {
            $this->unknown[$mapId.':'.$flood['status']] = true;

            return null;
        }
        $key = $mapId.':'.min(array_keys($flood['tiles']));
        $this->regions[$key] = ['point' => $point, 'map' => $map, 'flood' => $flood];
        $this->tiles += count($flood['tiles']);
        foreach ($flood['tiles'] as $tile => $_) {
            $this->tileRegions[$mapId][$tile] = $key;
        }

        return $key;
    }

    public function near(string $region, array $goal, int $radius = 1): ?array
    {
        $info = $this->regions[$region];
        if (($goal['map_id'] ?? $info['point']['map_id']) !== $info['point']['map_id']) {
            return null;
        }
        for ($dy = -$radius; $dy <= $radius; $dy++) {
            for ($dx = -$radius; $dx <= $radius; $dx++) {
                $x = $goal['x'] + $dx;
                $y = $goal['y'] + $dy;
                if ($x < 0 || $y < 0 || $x >= $info['map']['width'] || $y >= $info['map']['height']) {
                    continue;
                }
                if (array_key_exists($y * $info['map']['width'] + $x, $info['flood']['tiles'])) {
                    return ['map_id' => $info['point']['map_id'], 'x' => $x, 'y' => $y];
                }
            }
        }

        return null;
    }

    /** Directed transitions only; keys are checked but not consumed by physical map entrances. */
    public function reachable(array $state): array
    {
        $root = $this->region($state['position']);
        if ($root === null) {
            return ['regions' => [], 'npcs' => [], 'routes' => []];
        }
        $keys = [];
        foreach ($this->world->data['doors'] as $door) {
            $key = $door['required_base_item_id'] ?? null;
            if ($key !== null) {
                $keys[$key] = ($state['items'][$key] ?? 0) > 0;
            }
        }
        $cacheKey = $root.':'.$state['level'].':'.json_encode($keys);
        if (isset($this->closures[$cacheKey])) {
            return $this->closures[$cacheKey];
        }
        $regions = [$root => true];
        $queue = [$root];
        $routes = [$root => []];
        $npcs = [];
        $regionEdges = [];
        for ($head = 0; $head < count($queue); $head++) {
            if ($head >= 1024) {
                $this->unknown['world_route_budget'] = true;
                break;
            }
            $region = $queue[$head];
            $info = $this->regions[$region];
            $mapId = $info['point']['map_id'];
            foreach ($this->world->npcsByMap[$mapId] ?? [] as $npc) {
                if ((int) ($npc['base']['type'] ?? 0) === 4) {
                    continue;
                }
                $near = $this->near($region, $npc['location']);
                if ($near !== null) {
                    $npcs[$npc['id'].':'.$mapId.':'.$npc['location']['x'].':'.$npc['location']['y']] = [...$npc, 'approach' => $near, 'route' => $routes[$region]];
                }
            }
            foreach ($this->world->doorsByMap[$mapId] ?? [] as $door) {
                if ($this->near($region, $door, 0) === null || (($door['min_lvl'] ?? 0) > $state['level']) || (($door['max_lvl'] ?? 0) > 0 && $door['max_lvl'] < $state['level'])) {
                    continue;
                }
                if (isset($door['required_base_item_id']) && ($state['items'][$door['required_base_item_id']] ?? 0) < 1) {
                    continue;
                }
                if (($door['hotel_room_id'] ?? null) !== null) {
                    $this->unknown['hotel_rental'] = true;

                    continue;
                }
                $landing = ['map_id' => $door['go_map_id'], 'x' => $door['go_x'], 'y' => $door['go_y']];
                $next = $this->region($landing);
                if ($next !== null) {
                    $regionEdges[$region][$next] = true;
                }
                if ($next !== null && ! isset($regions[$next])) {
                    $regions[$next] = true;
                    $queue[] = $next;
                    $routes[$next] = [...$routes[$region], ['type' => 'door', 'id' => $door['id'], 'from' => ['map_id' => $mapId, 'x' => $door['x'], 'y' => $door['y']], 'to' => $landing, 'required_item' => $door['required_base_item_id'] ?? null]];
                }
            }
        }
        if (count($this->closures) > 256) {
            $this->closures = [];
        }

        $reverse = [];
        foreach ($regionEdges as $from => $targets) {
            foreach (array_keys($targets) as $to) {
                $reverse[$to][$from] = true;
            }
        }
        $canReturn = [$root => true];
        $back = [$root];
        for ($i = 0; $i < count($back); $i++) {
            foreach (array_keys($reverse[$back[$i]] ?? []) as $parent) {
                if (! isset($canReturn[$parent])) {
                    $canReturn[$parent] = true;
                    $back[] = $parent;
                }
            }
        }

        return $this->closures[$cacheKey] = ['regions' => $regions, 'npcs' => array_values($npcs), 'routes' => $routes, 'can_return' => $canReturn];
    }

    public function witness(array $start, array $goal, int $radius = 1): array
    {
        if ($start['map_id'] !== $goal['map_id']) {
            return ['status' => 'different_maps', 'path' => []];
        }

        return $this->paths->find($this->world->data['maps'][$start['map_id']] ?? [], $start, $goal, $this->blockers($start['map_id']), $radius);
    }

    public function representative(string $region): array
    {
        return $this->regions[$region]['point'];
    }

    public function seed(array $location): ?array
    {
        $map = $this->world->data['maps'][$location['map_id']] ?? [];
        for ($dy = -1; $dy <= 1; $dy++) {
            for ($dx = -1; $dx <= 1; $dx++) {
                $point = ['map_id' => $location['map_id'], 'x' => $location['x'] + $dx, 'y' => $location['y'] + $dy];
                $index = $point['y'] * ($map['width'] ?? 0) + $point['x'];
                if ($point['x'] < 0 || $point['y'] < 0 || $point['x'] >= ($map['width'] ?? 0) || $point['y'] >= ($map['height'] ?? 0) || ($map['collision'][$index] ?? '1') !== '0' || isset($this->blockers($location['map_id'])[$index])) {
                    continue;
                }
                if ($this->region($point) !== null) {
                    return $point;
                }
            }
        }

        return null;
    }

    public function respawn(array $position): ?array
    {
        $map = $this->world->data['maps'][$position['map_id']] ?? [];
        $respawn = $this->world->data['respawns'][$map['respawn_point_id'] ?? 0] ?? ($this->world->data['default_respawn'] ?? null);
        if ($respawn === null) {
            $this->unknown['missing_respawn:'.$position['map_id']] = true;

            return null;
        }

        return ['map_id' => $respawn['map_id'], 'x' => $respawn['x'], 'y' => $respawn['y']];
    }
}
