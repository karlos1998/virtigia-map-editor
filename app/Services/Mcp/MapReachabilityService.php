<?php

namespace App\Services\Mcp;

use App\Models\BaseItem;
use App\Models\DialogNode;
use App\Models\Door;
use App\Models\HotelRoom;
use App\Models\Map as GameMap;
use App\Models\Npc;
use App\Models\NpcLocation;
use App\Models\RespawnPoint;
use App\Services\GridPathfinder;
use App\Services\NpcTileBlocking;
use Illuminate\Validation\ValidationException;

/**
 * Reachability of one map, read only from the tables that describe it: its collision, the transitions,
 * dialog teleports, teleport items and respawn points that land on it, and the NPCs placed on it.
 */
class MapReachabilityService
{
    private const PATH_POINT_LIMIT = 500;

    private const SAMPLE_LIMIT = 20;

    public function __construct(
        private readonly McpWorldService $worldService,
        private readonly GameContentSearchService $searchService,
        private readonly GridPathfinder $paths,
    ) {}

    public function resolveMap(string $world, ?int $mapId, ?string $mapName): GameMap
    {
        $this->worldService->use($world);
        if ($mapId !== null) {
            $map = GameMap::query()->find($mapId);
            if ($map === null) {
                throw ValidationException::withMessages(['map_id' => "Mapa #{$mapId} nie istnieje w świecie [{$world}]."]);
            }

            return $map;
        }
        $name = trim((string) $mapName);
        if ($name === '') {
            throw ValidationException::withMessages(['map_id' => 'Podaj map_id albo map_name.']);
        }
        $candidates = $this->searchService->search($world, $name, ['maps'], null, 25)['results']['maps'] ?? [];
        $exact = array_values(array_filter($candidates, fn (array $candidate): bool => mb_strtolower(trim($candidate['name'])) === mb_strtolower($name)));
        $matches = count($exact) > 0 ? $exact : $candidates;
        if (count($matches) !== 1) {
            $list = implode(', ', array_map(fn (array $candidate): string => "#{$candidate['id']} {$candidate['name']}", array_slice($matches, 0, 10)));
            throw ValidationException::withMessages(['map_name' => $matches === []
                ? "Nie znaleziono mapy [{$name}]. Użyj search_game_content z types=[maps]."
                : "Nazwa [{$name}] pasuje do wielu map: {$list}. Podaj map_id."]);
        }

        return GameMap::query()->findOrFail($matches[0]['id']);
    }

    /**
     * @return array{
     *     map: array{id: int, name: string, width: int, height: int, collision: string, is_teleport_locked: bool},
     *     geometry: string,
     *     npcs: array<int, array<string, mixed>>,
     *     transitions: array<int, array<string, mixed>>,
     *     internal_transitions: array<int, array<string, mixed>>,
     *     entrances: array<int, array<string, mixed>>
     * }
     */
    public function context(GameMap $map): array
    {
        $grid = ['width' => (int) $map->x, 'height' => (int) $map->y, 'collision' => (string) $map->col];
        $geometry = $this->paths->flood($grid, ['x' => -1, 'y' => -1])['status'] === 'unknown_geometry' ? 'unknown_geometry' : 'ready';

        $npcs = NpcLocation::query()
            ->where('map_id', $map->id)
            ->with(['npc:id,base_npc_id,enabled', 'npc.base:id,name,type,category'])
            ->orderBy('id')
            ->get()
            ->filter(fn (NpcLocation $location): bool => $location->npc !== null && (bool) ($location->npc->enabled ?? true))
            ->map(fn (NpcLocation $location): array => [
                'location_id' => (int) $location->id,
                'npc_id' => (int) $location->npc_id,
                'base_npc_id' => $location->npc->base_npc_id === null ? null : (int) $location->npc->base_npc_id,
                'name' => $location->npc->base?->name,
                'type' => (int) ($location->npc->base?->type ?? 0),
                'category' => NpcTileBlocking::isMob($location->npc->base?->category) ? 'MOB' : 'NPC',
                'x' => (int) $location->x,
                'y' => (int) $location->y,
                'blocks_tile' => NpcTileBlocking::blocksTile($location->npc->base?->type),
                'blocks_route' => NpcTileBlocking::blocksRoute($location->npc->base?->type, $location->npc->base?->category),
            ])
            ->values()
            ->all();

        $doors = Door::query()
            ->with(['map:id,name', 'targetMap:id,name', 'requiredBaseItem:id,name'])
            ->where(function ($query) use ($map): void {
                $query->where('map_id', $map->id)->orWhere('go_map_id', $map->id);
            })
            ->orderBy('id')
            ->get();
        $hotelRooms = HotelRoom::query()->whereIn('door_id', $doors->pluck('id'))->pluck('id', 'door_id');
        $serializeDoor = fn (Door $door): array => [
            'id' => (int) $door->id,
            'map_id' => (int) $door->map_id,
            'map_name' => $door->map?->name,
            'x' => (int) $door->x,
            'y' => (int) $door->y,
            'go_map_id' => (int) $door->go_map_id,
            'go_map_name' => $door->targetMap?->name,
            'go_x' => (int) $door->go_x,
            'go_y' => (int) $door->go_y,
            'min_level' => $door->min_lvl === null ? null : (int) $door->min_lvl,
            'max_level' => $door->max_lvl === null ? null : (int) $door->max_lvl,
            'required_base_item' => $door->requiredBaseItem === null ? null : ['id' => (int) $door->requiredBaseItem->id, 'name' => $door->requiredBaseItem->name],
            'hotel_room_id' => $hotelRooms->get($door->id),
        ];

        $entrances = [];
        $internal = [];
        foreach ($doors as $door) {
            if ((int) $door->go_map_id !== (int) $map->id) {
                continue;
            }
            $serialized = $serializeDoor($door);
            if ((int) $door->map_id === (int) $map->id) {
                $internal[] = $serialized;

                continue;
            }
            $entrances[] = [
                'key' => 'transition:'.$door->id,
                'type' => 'transition',
                'id' => (int) $door->id,
                'landing' => ['x' => (int) $door->go_x, 'y' => (int) $door->go_y],
                'source' => ['map_id' => (int) $door->map_id, 'map_name' => $door->map?->name, 'x' => (int) $door->x, 'y' => (int) $door->y],
                'requirements' => [
                    'min_level' => $serialized['min_level'],
                    'max_level' => $serialized['max_level'],
                    'required_base_item' => $serialized['required_base_item'],
                    'hotel_room_id' => $serialized['hotel_room_id'],
                ],
            ];
        }

        $teleportNodes = DialogNode::query()
            ->where('type', 'teleportation')
            ->orderBy('id')
            ->get(['id', 'source_dialog_id', 'action_data'])
            ->filter(fn (DialogNode $node): bool => (int) data_get($node->action_data, 'teleportation.mapId', 0) === (int) $map->id
                && is_numeric(data_get($node->action_data, 'teleportation.x'))
                && is_numeric(data_get($node->action_data, 'teleportation.y')));
        $hosts = Npc::query()
            ->whereIn('dialog_id', $teleportNodes->pluck('source_dialog_id')->unique()->values())
            ->with(['base:id,name', 'locations:id,npc_id,map_id,x,y', 'locations.map:id,name'])
            ->get(['id', 'dialog_id', 'base_npc_id', 'enabled'])
            ->groupBy('dialog_id');
        foreach ($teleportNodes as $node) {
            $entrances[] = [
                'key' => 'dialog_teleport:'.$node->id,
                'type' => 'dialog_teleport',
                'id' => (int) $node->id,
                'landing' => ['x' => (int) data_get($node->action_data, 'teleportation.x'), 'y' => (int) data_get($node->action_data, 'teleportation.y')],
                'source' => [
                    'dialog_id' => (int) $node->source_dialog_id,
                    'npcs' => $hosts->get($node->source_dialog_id, collect())->map(fn (Npc $npc): array => [
                        'npc_id' => (int) $npc->id,
                        'name' => $npc->base?->name,
                        'enabled' => (bool) ($npc->enabled ?? true),
                        'maps' => $npc->locations->map(fn (NpcLocation $location): array => ['map_id' => (int) $location->map_id, 'map_name' => $location->map?->name, 'x' => (int) $location->x, 'y' => (int) $location->y])->values()->all(),
                    ])->values()->all(),
                ],
                'requirements' => ['dialog_rules' => 'not_evaluated'],
            ];
        }

        $teleportItems = BaseItem::query()
            ->where('attributes', 'like', '%teleportTo%')
            ->orderBy('id')
            ->get(['id', 'name', 'category', 'attributes'])
            ->filter(function (BaseItem $item) use ($map): bool {
                $target = $item->attributes['teleportTo'] ?? null;

                return is_array($target) && count($target) >= 3 && (int) $target[0] === (int) $map->id && is_numeric($target[1]) && is_numeric($target[2]);
            });
        foreach ($teleportItems as $item) {
            $target = $item->attributes['teleportTo'];
            $entrances[] = [
                'key' => 'item_teleport:'.$item->id,
                'type' => 'item_teleport',
                'id' => (int) $item->id,
                'landing' => ['x' => (int) $target[1], 'y' => (int) $target[2]],
                'source' => ['base_item_id' => (int) $item->id, 'name' => $item->name, 'category' => $item->category?->value],
                'requirements' => [
                    'need_level' => isset($item->attributes['needLevel']) ? (int) $item->attributes['needLevel'] : null,
                    'need_professions' => array_values((array) ($item->attributes['needProfessions'] ?? [])),
                    'required_base_item' => ['id' => (int) $item->id, 'name' => $item->name],
                ],
            ];
        }

        $respawns = RespawnPoint::query()->where('map_id', $map->id)->withCount('maps')->orderBy('id')->get();
        foreach ($respawns as $respawn) {
            $entrances[] = [
                'key' => 'respawn:'.$respawn->id,
                'type' => 'respawn',
                'id' => (int) $respawn->id,
                'landing' => ['x' => (int) $respawn->x, 'y' => (int) $respawn->y],
                'source' => ['respawn_point_id' => (int) $respawn->id, 'used_by_map_count' => (int) $respawn->maps_count],
                'requirements' => [],
            ];
        }

        return [
            'map' => [...$grid, 'id' => (int) $map->id, 'name' => $map->name, 'is_teleport_locked' => (bool) $map->is_teleport_locked],
            'geometry' => $geometry,
            'npcs' => $npcs,
            'transitions' => $doors->where('map_id', $map->id)->map($serializeDoor)->values()->all(),
            'internal_transitions' => $internal,
            'entrances' => $entrances,
        ];
    }

    /**
     * @param  array<string, mixed>  $entrance
     * @return array{status: string, reasons: array<int, string>}
     */
    public function access(array $entrance, ?int $level, ?string $profession): array
    {
        $requirements = $entrance['requirements'];
        $denied = [];
        $conditions = [];
        if ($entrance['type'] === 'transition') {
            if ($level !== null && ($requirements['min_level'] ?? 0) > $level) {
                $denied[] = 'requires_level';
            }
            if ($level !== null && ($requirements['max_level'] ?? 0) > 0 && $requirements['max_level'] < $level) {
                $denied[] = 'above_max_level';
            }
            if ($requirements['hotel_room_id'] !== null) {
                $conditions[] = 'requires_hotel_key';
            } elseif ($requirements['required_base_item'] !== null) {
                $conditions[] = 'requires_item';
            }
        }
        if ($entrance['type'] === 'item_teleport') {
            if ($level !== null && ($requirements['need_level'] ?? 0) > $level) {
                $denied[] = 'requires_level';
            }
            if ($profession !== null && $requirements['need_professions'] !== [] && ! in_array($profession, $requirements['need_professions'], true)) {
                $denied[] = 'requires_profession';
            }
            $conditions[] = 'requires_item';
        }

        return match (true) {
            $denied !== [] => ['status' => 'denied', 'reasons' => $denied],
            $conditions !== [] => ['status' => 'conditional', 'reasons' => $conditions],
            default => ['status' => 'usable', 'reasons' => []],
        };
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function checkReachability(array $context, int $x, int $y, ?int $level, ?string $profession, int $radius = 0): array
    {
        $map = $context['map'];
        $result = [
            'map' => ['id' => $map['id'], 'name' => $map['name'], 'width' => $map['width'], 'height' => $map['height']],
            'goal' => ['x' => $x, 'y' => $y, 'interaction_radius' => $radius],
            'player' => ['level' => $level, 'profession' => $profession],
            'movement_model' => 'BFS po 4 sąsiadach jak klik myszą w kliencie. Kolizja 1 i kafelki NPC (BaseNPC typu innego niż 4, bez mobów, które można zabić) blokują drogę. Wejście przez przejście działa z kafelka przejścia lub sąsiedniego.',
        ];
        if (! $this->inBounds($map, $x, $y)) {
            return [...$result, 'reachable' => false, 'status' => 'invalid_goal', 'reasons' => ['invalid_goal'],
                'message' => "Punkt ({$x},{$y}) leży poza mapą {$map['width']}×{$map['height']} (współrzędne liczone od 0)."];
        }
        if ($context['geometry'] !== 'ready') {
            return [...$result, 'reachable' => false, 'status' => 'unknown_geometry', 'reasons' => ['unknown_geometry'],
                'message' => 'Mapa nie ma poprawnego ciągu kolizji (szerokość × wysokość znaków 0/1), więc nie można wyznaczyć drogi.'];
        }

        $index = $y * $map['width'] + $x;
        $goalNpcs = array_values(array_filter($context['npcs'], fn (array $npc): bool => $npc['x'] === $x && $npc['y'] === $y));
        $reasons = [];
        if ($map['collision'][$index] !== '0') {
            $reasons[] = 'goal_on_collision';
        }
        if ($radius === 0 && array_filter($goalNpcs, fn (array $npc): bool => $npc['blocks_route']) !== []) {
            $reasons[] = 'goal_occupied_by_npc';
        }
        $result['goal_tile'] = ['walkable' => $map['collision'][$index] === '0', 'npcs' => $goalNpcs];

        $routeBlocked = $this->blockedTiles($context, fn (array $npc): bool => $npc['blocks_route']);
        $mobBlocked = $this->blockedTiles($context, fn (array $npc): bool => $npc['blocks_tile']);
        $routeIndex = new MapRegionIndex($this->paths, $map, $routeBlocked);
        $openIndex = new MapRegionIndex($this->paths, $map, []);

        $entrances = [];
        $closest = null;
        foreach ($context['entrances'] as $entrance) {
            $access = $this->access($entrance, $level, $profession);
            $closure = $this->closure($routeIndex, $entrance['landing'], $context['internal_transitions'], $level);
            $row = [...$entrance, 'access' => $access['status'], 'access_reasons' => $access['reasons'], 'landing_valid' => $closure !== null, 'reaches_goal' => false];
            if ($closure === null) {
                $row['landing_problem'] = $this->landingProblem($routeIndex, $entrance['landing']);
                $entrances[] = $row;

                continue;
            }
            $hit = $this->closureApproach($routeIndex, $closure, $x, $y, $radius);
            if ($hit !== null) {
                $row['reaches_goal'] = true;
                $row['via_internal_transitions'] = array_column($hit['via'], 'id');
                $row['entry'] = $hit['entry'];
            } elseif ($access['status'] !== 'denied') {
                $candidate = $this->closureClosest($routeIndex, $closure, $x, $y);
                if ($candidate !== null && ($closest === null || $candidate['distance'] < $closest['distance'])) {
                    $closest = [...$candidate, 'entrance' => $entrance['key']];
                }
            }
            $entrances[] = $row;
        }
        $result['entrances'] = $entrances;
        $result['entrance_count'] = count($entrances);

        $reaching = array_values(array_filter($entrances, fn (array $row): bool => $row['reaches_goal']));
        $usable = array_values(array_filter($reaching, fn (array $row): bool => $row['access'] === 'usable'));
        $conditional = array_values(array_filter($reaching, fn (array $row): bool => $row['access'] === 'conditional'));
        $result['reaching_entrances'] = array_column($reaching, 'key');

        $example = $usable !== [] ? $this->examplePath($map, $usable, $routeBlocked, $x, $y, $radius)
            : ($conditional !== [] ? $this->examplePath($map, $conditional, $routeBlocked, $x, $y, $radius) : null);
        if ($example !== null) {
            $result['example_path'] = $example;
            $mobsOnPath = $this->npcsOnPath($context, $example['path'], fn (array $npc): bool => $npc['blocks_tile'] && ! $npc['blocks_route']);
            $mobIndex = new MapRegionIndex($this->paths, $map, $mobBlocked);
            $withoutFighting = false;
            foreach ($usable !== [] ? $usable : $conditional as $row) {
                $closure = $this->closure($mobIndex, $row['landing'], $context['internal_transitions'], $level);
                if ($closure !== null && $this->closureApproach($mobIndex, $closure, $x, $y, $radius) !== null) {
                    $withoutFighting = true;
                    break;
                }
            }
            $result['reachable_without_fighting'] = $withoutFighting;
            if (! $withoutFighting) {
                $result['mobs_on_example_path'] = $mobsOnPath;
            }
        }

        if ($usable !== []) {
            return [...$result, 'reachable' => true, 'status' => 'reachable', 'reasons' => [],
                'message' => 'Cel jest osiągalny z '.count($usable).' wejść bez dodatkowych wymagań.'.(($result['reachable_without_fighting'] ?? true) ? '' : ' Moby stoją jednak na każdej drodze i trzeba je najpierw pokonać.')];
        }
        if ($conditional !== []) {
            $needs = array_values(array_unique(array_merge(...array_column($conditional, 'access_reasons'))));

            return [...$result, 'reachable' => false, 'status' => 'reachable_with_requirements', 'reasons' => $needs,
                'message' => 'Cel jest osiągalny tylko przez wejścia z wymaganiami: '.implode(', ', $needs).'.'];
        }

        if ($context['entrances'] === []) {
            $reasons[] = 'no_entrances';
        }
        $denied = array_values(array_filter($reaching, fn (array $row): bool => $row['access'] === 'denied'));
        foreach ($denied as $row) {
            array_push($reasons, ...$row['access_reasons']);
        }
        if ($entrances !== [] && array_filter($entrances, fn (array $row): bool => $row['landing_valid']) === []) {
            $reasons[] = 'invalid_landing';
        }
        $blockingNpcs = [];
        if ($reaching === [] && ! in_array('goal_on_collision', $reasons, true)) {
            foreach ($context['entrances'] as $entrance) {
                if ($this->access($entrance, $level, $profession)['status'] === 'denied') {
                    continue;
                }
                $route = $this->paths->find($map, $entrance['landing'], ['x' => $x, 'y' => $y], [], $radius);
                if ($route['status'] === 'reachable') {
                    $blockingNpcs = $this->npcsOnPath($context, $route['path'], fn (array $npc): bool => $npc['blocks_route']);
                    $reasons[] = 'blocked_by_npc';
                    break;
                }
            }
            if ($blockingNpcs === [] && $this->openlyReachable($openIndex, $context, $x, $y, $radius, $level) === false) {
                $reasons[] = 'blocked_by_collision';
            }
        }
        $result['closest_reachable_tile'] = $closest;
        $result['blocking_npcs'] = $blockingNpcs;

        return [...$result, 'reachable' => false, 'status' => 'unreachable', 'reasons' => array_values(array_unique($reasons)),
            'message' => $this->unreachableMessage(array_values(array_unique($reasons)), $closest)];
    }

    /**
     * Validate proposed blocking placements (mobs) against every map entrance.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array{x: int, y: int, blocks_tile?: bool, category?: string, label?: string}>  $placements
     * @param  array<int, int>  $ignoredLocationIds
     * @return array<string, mixed>
     */
    public function checkPlacements(array $context, array $placements, ?int $level = null, int $minSpacing = 0, array $ignoredLocationIds = []): array
    {
        $map = $context['map'];
        $result = ['map' => ['id' => $map['id'], 'name' => $map['name'], 'width' => $map['width'], 'height' => $map['height']], 'min_spacing' => $minSpacing];
        if ($context['geometry'] !== 'ready') {
            return [...$result, 'checked' => false, 'valid' => false, 'status' => 'unknown_geometry', 'errors' => ['Mapa nie ma poprawnego ciągu kolizji, osiągalności nie da się sprawdzić.'], 'warnings' => [], 'placements' => []];
        }
        $npcs = array_values(array_filter($context['npcs'], fn (array $npc): bool => ! in_array($npc['location_id'], $ignoredLocationIds, true)));
        $context['npcs'] = $npcs;
        $entrances = array_values(array_filter($context['entrances'], fn (array $entrance): bool => $this->access($entrance, $level, null)['status'] !== 'denied'));
        if ($entrances === []) {
            return [...$result, 'checked' => false, 'valid' => false, 'status' => 'no_entrances', 'errors' => ['Na mapę nie prowadzi żadne dostępne wejście (przejście, teleport, przedmiot ani respawn), więc nie da się sprawdzić osiągalności.'], 'warnings' => [], 'placements' => []];
        }

        $width = $map['width'];
        $baseline = $this->blockedTiles($context, fn (array $npc): bool => $npc['blocks_tile']);
        $after = $baseline;
        $occupiedNpcTiles = [];
        foreach ($npcs as $npc) {
            $occupiedNpcTiles[$npc['y'] * $width + $npc['x']] = $npc;
        }
        $doorTiles = [];
        foreach ($context['transitions'] as $transition) {
            $doorTiles[$transition['y'] * $width + $transition['x']] = $transition['id'];
        }
        $landingTiles = [];
        foreach ($entrances as $entrance) {
            $landingTiles[$entrance['landing']['y'] * $width + $entrance['landing']['x']][] = $entrance['key'];
        }

        $rows = [];
        $placementTiles = [];
        foreach ($placements as $position => $placement) {
            $x = (int) $placement['x'];
            $y = (int) $placement['y'];
            $row = ['index' => $position, 'x' => $x, 'y' => $y, 'label' => $placement['label'] ?? null, 'blocks_tile' => $placement['blocks_tile'] ?? true, 'category' => $placement['category'] ?? 'MOB', 'errors' => [], 'warnings' => []];
            if (! $this->inBounds($map, $x, $y)) {
                $row['errors'][] = 'out_of_bounds';
                $rows[] = $row;

                continue;
            }
            $tile = $y * $width + $x;
            if ($map['collision'][$tile] !== '0') {
                $row['errors'][] = 'tile_blocked_by_collision';
            }
            if (isset($occupiedNpcTiles[$tile])) {
                $row['errors'][] = 'tile_occupied_by_npc';
            }
            if (isset($placementTiles[$tile])) {
                $row['errors'][] = 'duplicate_tile';
            }
            if (isset($doorTiles[$tile])) {
                $row['errors'][] = 'tile_is_transition';
            }
            if ($row['blocks_tile'] && isset($landingTiles[$tile])) {
                $row['errors'][] = 'blocks_entrance_landing';
                $row['blocked_entrances'] = $landingTiles[$tile];
            }
            $placementTiles[$tile] = $position;
            if ($row['blocks_tile']) {
                $after[$tile] = 'placement:'.$position;
            }
            $rows[] = $row;
        }

        $before = $this->reachability($map, $entrances, $context, $baseline, $level);
        $afterState = $this->reachability($map, $entrances, $context, $after, $level);

        foreach ($rows as &$row) {
            if (in_array('out_of_bounds', $row['errors'], true)) {
                continue;
            }
            $approach = $this->adjacentIn($map, $afterState['tiles'], $row['x'], $row['y']);
            $row['approach_tile'] = $approach;
            if ($approach === null) {
                $row['errors'][] = $this->adjacentIn($map, $before['tiles'], $row['x'], $row['y']) === null ? 'unreachable' : 'enclosed_by_other_placements';
            }
            if ($minSpacing > 0) {
                $neighbours = [];
                foreach ($rows as $other) {
                    if ($other['index'] !== $row['index'] && max(abs($other['x'] - $row['x']), abs($other['y'] - $row['y'])) < $minSpacing) {
                        $neighbours[] = 'placement:'.$other['index'];
                    }
                }
                foreach ($npcs as $npc) {
                    if ($npc['category'] === 'MOB' && max(abs($npc['x'] - $row['x']), abs($npc['y'] - $row['y'])) < $minSpacing) {
                        $neighbours[] = 'npc:'.$npc['npc_id'];
                    }
                }
                if ($neighbours !== []) {
                    $row['warnings'][] = 'too_close';
                    $row['too_close_to'] = $neighbours;
                }
            }
        }
        unset($row);

        $cutOff = $this->cutOff($map, $context, $entrances, $before, $afterState, array_keys($placementTiles));
        $culprits = [];
        if ($cutOff['transitions'] !== [] || $cutOff['npcs'] !== [] || $cutOff['entrances'] !== []) {
            foreach ($rows as $row) {
                if (! $row['blocks_tile'] || $row['errors'] !== [] && in_array('out_of_bounds', $row['errors'], true)) {
                    continue;
                }
                $single = $baseline;
                $single[$row['y'] * $width + $row['x']] = 'placement:'.$row['index'];
                $alone = $this->cutOff($map, $context, $entrances, $before, $this->reachability($map, $entrances, $context, $single, $level), [$row['y'] * $width + $row['x']]);
                if ($alone['transitions'] !== [] || $alone['npcs'] !== [] || $alone['entrances'] !== []) {
                    $culprits[$row['index']] = $alone;
                }
            }
        }
        foreach ($rows as &$row) {
            if (isset($culprits[$row['index']])) {
                $row['errors'][] = 'cuts_off_route';
                $row['cuts_off'] = [
                    'transition_ids' => array_column($culprits[$row['index']]['transitions'], 'id'),
                    'npc_location_ids' => array_column($culprits[$row['index']]['npcs'], 'location_id'),
                    'entrances' => $culprits[$row['index']]['entrances'],
                ];
            }
        }
        unset($row);

        $errors = [];
        $warnings = [];
        foreach ($rows as $row) {
            foreach ($row['errors'] as $code) {
                $errors[] = 'Pozycja '.($row['index'] + 1)." ({$row['x']},{$row['y']}): ".$this->placementMessage($code);
            }
            foreach ($row['warnings'] as $code) {
                $warnings[] = 'Pozycja '.($row['index'] + 1)." ({$row['x']},{$row['y']}): ".$this->placementMessage($code);
            }
        }
        $described = $this->describeCutOff($cutOff);
        array_push($errors, ...$described['errors']);
        array_push($warnings, ...$described['warnings']);
        if ($culprits === [] && ($cutOff['transitions'] !== [] || $cutOff['npcs'] !== [] || $cutOff['entrances'] !== [])) {
            $warnings[] = 'Odcięcie powoduje dopiero kombinacja kilku pozycji, żadna pojedyncza nie zamyka drogi.';
        }

        return [...$result,
            'checked' => true,
            'valid' => $errors === [],
            'status' => $errors === [] ? 'ok' : 'problems',
            'errors' => $errors,
            'warnings' => $warnings,
            'placements' => $rows,
            'cut_off' => $cutOff,
            'reachable_tiles_before' => count($before['tiles']),
            'reachable_tiles_after' => count($afterState['tiles']),
            'entrances_considered' => array_column($entrances, 'key'),
            'blocking_rule' => 'Każdy BaseNPC typu innego niż 4 (także żywy mob) blokuje swój kafelek. Mob jest osiągalny, gdy gracz stanie na sąsiednim kafelku (Chebyshev ≤ 1).',
        ];
    }

    /**
     * Free reachable tiles in an area that can hold a blocking mob without disconnecting anything.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array{x: int, y: int}>  $placements
     * @param  array{x1: int, y1: int, x2: int, y2: int}|null  $area
     * @return array<string, mixed>
     */
    public function suggestPlacements(array $context, array $placements, ?array $area, int $count, int $minSpacing, ?int $level = null): array
    {
        $map = $context['map'];
        if ($context['geometry'] !== 'ready') {
            return ['tiles' => [], 'message' => 'Mapa nie ma poprawnego ciągu kolizji.'];
        }
        $entrances = array_values(array_filter($context['entrances'], fn (array $entrance): bool => $this->access($entrance, $level, null)['status'] !== 'denied'));
        if ($entrances === []) {
            return ['tiles' => [], 'message' => 'Na mapę nie prowadzi żadne dostępne wejście.'];
        }
        $width = $map['width'];
        $blocked = $this->blockedTiles($context, fn (array $npc): bool => $npc['blocks_tile']);
        $anchors = [];
        foreach ($placements as $placement) {
            $blocked[(int) $placement['y'] * $width + (int) $placement['x']] = 'placement';
            $anchors[] = ['x' => (int) $placement['x'], 'y' => (int) $placement['y']];
        }
        foreach ($context['npcs'] as $npc) {
            if ($npc['category'] === 'MOB') {
                $anchors[] = ['x' => $npc['x'], 'y' => $npc['y']];
            }
        }
        $avoid = [];
        $mark = function (int $x, int $y, int $radius) use (&$avoid, $map): void {
            for ($dy = -$radius; $dy <= $radius; $dy++) {
                for ($dx = -$radius; $dx <= $radius; $dx++) {
                    if ($this->inBounds($map, $x + $dx, $y + $dy)) {
                        $avoid[($y + $dy) * $map['width'] + $x + $dx] = true;
                    }
                }
            }
        };
        foreach ($context['transitions'] as $transition) {
            $mark($transition['x'], $transition['y'], 1);
        }
        foreach ($entrances as $entrance) {
            $mark($entrance['landing']['x'], $entrance['landing']['y'], 1);
        }
        foreach ($context['npcs'] as $npc) {
            $mark($npc['x'], $npc['y'], 1);
        }

        $area ??= ['x1' => 0, 'y1' => 0, 'x2' => $map['width'] - 1, 'y2' => $map['height'] - 1];
        [$x1, $x2] = [max(0, min($area['x1'], $area['x2'])), min($map['width'] - 1, max($area['x1'], $area['x2']))];
        [$y1, $y2] = [max(0, min($area['y1'], $area['y2'])), min($map['height'] - 1, max($area['y1'], $area['y2']))];

        $chosen = [];
        for ($round = 0; $round < 3; $round++) {
            $state = $this->reachability($map, $entrances, $context, $blocked + $this->tilesOf($chosen, $width), $level);
            $candidates = [];
            for ($y = $y1; $y <= $y2; $y++) {
                for ($x = $x1; $x <= $x2; $x++) {
                    $tile = $y * $width + $x;
                    if (isset($state['tiles'][$tile]) && ! isset($avoid[$tile]) && ! isset($blocked[$tile])) {
                        $candidates[$tile] = ['x' => $x, 'y' => $y];
                    }
                }
            }
            foreach ($chosen as $point) {
                unset($candidates[$point['y'] * $width + $point['x']]);
            }
            while (count($chosen) < $count && $candidates !== []) {
                $best = null;
                $bestScore = -1;
                foreach ($candidates as $tile => $point) {
                    $score = PHP_INT_MAX;
                    foreach ([...$anchors, ...$chosen] as $other) {
                        $score = min($score, max(abs($other['x'] - $point['x']), abs($other['y'] - $point['y'])));
                    }
                    if ($score === PHP_INT_MAX) {
                        $score = 1000000 - abs($point['x'] - intdiv($x1 + $x2, 2)) - abs($point['y'] - intdiv($y1 + $y2, 2));
                    }
                    if ($score < $minSpacing) {
                        unset($candidates[$tile]);

                        continue;
                    }
                    if ($score > $bestScore) {
                        $best = $tile;
                        $bestScore = $score;
                    }
                }
                if ($best === null) {
                    break;
                }
                $point = $candidates[$best];
                unset($candidates[$best]);
                if (! $this->isSimpleTile($map, $blocked + $this->tilesOf($chosen, $width), $point['x'], $point['y'])) {
                    continue;
                }
                $chosen[] = $point;
            }
            $check = $this->checkPlacements($context, [...$placements, ...$chosen], $level, $minSpacing);
            $rejected = [];
            foreach ($check['placements'] as $row) {
                if ($row['index'] >= count($placements) && $row['errors'] !== []) {
                    $rejected[] = $row['index'] - count($placements);
                }
            }
            if ($rejected === [] && $check['valid']) {
                break;
            }
            foreach ($rejected as $position) {
                $mark($chosen[$position]['x'], $chosen[$position]['y'], 0);
                unset($chosen[$position]);
            }
            $chosen = array_values($chosen);
            if ($rejected === []) {
                break;
            }
        }

        $validation = $chosen === [] ? null : $this->checkPlacements($context, [...$placements, ...$chosen], $level, $minSpacing);

        return [
            'area' => ['x1' => $x1, 'y1' => $y1, 'x2' => $x2, 'y2' => $y2],
            'requested' => $count,
            'tiles' => $chosen,
            'validation' => $validation === null ? null : ['valid' => $validation['valid'], 'errors' => $validation['errors'], 'warnings' => $validation['warnings']],
            'message' => count($chosen) < $count
                ? 'Znaleziono '.count($chosen)." z {$count} wolnych, osiągalnych kafelków z odstępem {$minSpacing}. Zmniejsz odstęp albo poszerz obszar."
                : 'Kafelki są osiągalne z wejść na mapę, nie stoją przy przejściach, lądowaniach ani NPC i nie rozcinają obszaru.',
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, int>
     */
    private function blockedTiles(array $context, callable $blocks): array
    {
        $blocked = [];
        foreach ($context['npcs'] as $npc) {
            if ($blocks($npc)) {
                $blocked[$npc['y'] * $context['map']['width'] + $npc['x']] = $npc['npc_id'];
            }
        }

        return $blocked;
    }

    /**
     * Regions reachable from a landing, following same-map transitions that need neither an item nor a hotel key.
     *
     * @param  array{x: int, y: int}  $landing
     * @param  array<int, array<string, mixed>>  $internalTransitions
     * @return array<int, array{entry: array{x: int, y: int}, via: array<int, array<string, mixed>>}>|null
     */
    private function closure(MapRegionIndex $index, array $landing, array $internalTransitions, ?int $level): ?array
    {
        $root = $index->region($landing['x'], $landing['y']);
        if ($root === null) {
            return null;
        }
        $regions = [$root => ['entry' => $landing, 'via' => []]];
        $queue = [$root];
        for ($head = 0; $head < count($queue); $head++) {
            $region = $queue[$head];
            foreach ($internalTransitions as $transition) {
                if ($transition['required_base_item'] !== null || $transition['hotel_room_id'] !== null) {
                    continue;
                }
                if ($level !== null && (($transition['min_level'] ?? 0) > $level || (($transition['max_level'] ?? 0) > 0 && $transition['max_level'] < $level))) {
                    continue;
                }
                if ($index->approach($region, $transition['x'], $transition['y'], 1) === null) {
                    continue;
                }
                $next = $index->region($transition['go_x'], $transition['go_y']);
                if ($next !== null && ! isset($regions[$next])) {
                    $regions[$next] = ['entry' => ['x' => $transition['go_x'], 'y' => $transition['go_y']], 'via' => [...$regions[$region]['via'], $transition]];
                    $queue[] = $next;
                }
            }
        }

        return $regions;
    }

    /**
     * @param  array<int, array{entry: array{x: int, y: int}, via: array<int, array<string, mixed>>}>  $closure
     * @return array{entry: array{x: int, y: int}, via: array<int, array<string, mixed>>, approach: array{x: int, y: int}}|null
     */
    private function closureApproach(MapRegionIndex $index, array $closure, int $x, int $y, int $radius): ?array
    {
        foreach ($closure as $region => $info) {
            $approach = $index->approach($region, $x, $y, $radius);
            if ($approach !== null) {
                return [...$info, 'approach' => $approach];
            }
        }

        return null;
    }

    /**
     * @param  array<int, array{entry: array{x: int, y: int}, via: array<int, array<string, mixed>>}>  $closure
     * @return array{x: int, y: int, distance: int}|null
     */
    private function closureClosest(MapRegionIndex $index, array $closure, int $x, int $y): ?array
    {
        $best = null;
        foreach (array_keys($closure) as $region) {
            foreach ($index->tiles($region) as $tile => $_) {
                $point = ['x' => $tile % $index->width(), 'y' => intdiv($tile, $index->width())];
                $distance = max(abs($point['x'] - $x), abs($point['y'] - $y));
                if ($best === null || $distance < $best['distance']) {
                    $best = [...$point, 'distance' => $distance];
                }
            }
        }

        return $best;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, mixed>  $blocked
     * @return array<string, mixed>|null
     */
    private function examplePath(array $map, array $rows, array $blocked, int $x, int $y, int $radius): ?array
    {
        $best = null;
        foreach (array_slice($rows, 0, 10) as $row) {
            $route = $this->paths->find($map, $row['entry'], ['x' => $x, 'y' => $y], $blocked, $radius);
            if ($route['status'] === 'reachable' && ($best === null || count($route['path']) < count($best['path']))) {
                $best = ['entrance' => $row['key'], 'from' => $row['entry'], 'via_internal_transitions' => $row['via_internal_transitions'], 'path' => $route['path']];
            }
        }
        if ($best === null) {
            return null;
        }

        return [...$best, 'steps' => count($best['path']) - 1, 'truncated' => count($best['path']) > self::PATH_POINT_LIMIT, 'path' => array_slice($best['path'], 0, self::PATH_POINT_LIMIT)];
    }

    /**
     * @param  array<int, array{x: int, y: int}>  $path
     * @return array<int, array<string, mixed>>
     */
    private function npcsOnPath(array $context, array $path, callable $filter): array
    {
        $onPath = [];
        foreach ($path as $point) {
            $onPath[$point['x'].':'.$point['y']] = true;
        }

        return array_values(array_filter($context['npcs'], fn (array $npc): bool => $filter($npc) && isset($onPath[$npc['x'].':'.$npc['y']])));
    }

    private function openlyReachable(MapRegionIndex $index, array $context, int $x, int $y, int $radius, ?int $level): bool
    {
        foreach ($context['entrances'] as $entrance) {
            $closure = $this->closure($index, $entrance['landing'], $context['internal_transitions'], $level);
            if ($closure !== null && $this->closureApproach($index, $closure, $x, $y, $radius) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @param array{x: int, y: int} $landing */
    private function landingProblem(MapRegionIndex $index, array $landing): string
    {
        return match (true) {
            ! $index->inBounds($landing['x'], $landing['y']) => 'landing_out_of_bounds',
            ! $index->isWalkable($landing['x'], $landing['y']) => 'landing_on_collision',
            default => 'landing_occupied_by_npc',
        };
    }

    /**
     * Union of tiles reachable from all entrances, plus per-entrance closures for cut-off detection.
     *
     * @param  array<int, array<string, mixed>>  $entrances
     * @param  array<int, mixed>  $blocked
     * @return array{tiles: array<int, true>, by_entrance: array<string, array<int, true>|null>}
     */
    private function reachability(array $map, array $entrances, array $context, array $blocked, ?int $level): array
    {
        $index = new MapRegionIndex($this->paths, $map, $blocked);
        $tiles = [];
        $byEntrance = [];
        $cache = [];
        foreach ($entrances as $entrance) {
            $closure = $this->closure($index, $entrance['landing'], $context['internal_transitions'], $level);
            if ($closure === null) {
                $byEntrance[$entrance['key']] = null;

                continue;
            }
            $key = implode(',', array_keys($closure));
            if (! isset($cache[$key])) {
                $set = [];
                foreach (array_keys($closure) as $region) {
                    $set += array_fill_keys(array_keys($index->tiles($region)), true);
                }
                $cache[$key] = $set;
            }
            $byEntrance[$entrance['key']] = $cache[$key];
            $tiles += $cache[$key];
        }

        return ['tiles' => $tiles, 'by_entrance' => $byEntrance];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entrances
     * @param  array{tiles: array<int, true>, by_entrance: array<string, array<int, true>|null>}  $before
     * @param  array{tiles: array<int, true>, by_entrance: array<string, array<int, true>|null>}  $after
     * @param  array<int, int>  $placementTiles
     * @return array{transitions: array<int, array<string, mixed>>, npcs: array<int, array<string, mixed>>, entrances: array<int, string>, tile_count: int, sample_tiles: array<int, array{x: int, y: int}>}
     */
    private function cutOff(array $map, array $context, array $entrances, array $before, array $after, array $placementTiles): array
    {
        $placed = array_fill_keys($placementTiles, true);
        $lostTransitions = [];
        $lostNpcs = [];
        $lostEntrances = [];
        $lostTiles = [];
        foreach ($entrances as $entrance) {
            $old = $before['by_entrance'][$entrance['key']] ?? null;
            if ($old === null) {
                continue;
            }
            $new = $after['by_entrance'][$entrance['key']] ?? null;
            if ($new === null) {
                $lostEntrances[] = $entrance['key'];

                continue;
            }
            foreach ($context['transitions'] as $transition) {
                if ($this->adjacentIn($map, $old, $transition['x'], $transition['y'], true) !== null && $this->adjacentIn($map, $new, $transition['x'], $transition['y'], true) === null) {
                    $lostTransitions[$transition['id']] = $transition;
                }
            }
            foreach ($context['npcs'] as $npc) {
                if ($this->adjacentIn($map, $old, $npc['x'], $npc['y'], true) !== null && $this->adjacentIn($map, $new, $npc['x'], $npc['y'], true) === null) {
                    $lostNpcs[$npc['location_id']] = $npc;
                }
            }
            foreach (array_diff_key($old, $new, $placed) as $tile => $_) {
                $lostTiles[$tile] = true;
            }
        }
        $sample = array_map(fn (int $tile): array => ['x' => $tile % $map['width'], 'y' => intdiv($tile, $map['width'])], array_slice(array_keys($lostTiles), 0, self::SAMPLE_LIMIT));

        return [
            'transitions' => array_values($lostTransitions),
            'npcs' => array_values($lostNpcs),
            'entrances' => $lostEntrances,
            'tile_count' => count($lostTiles),
            'sample_tiles' => $sample,
        ];
    }

    /**
     * A tile of the set within Chebyshev distance 1 of the point (optionally the point itself).
     *
     * @param  array<int, true>  $tiles
     * @return array{x: int, y: int}|null
     */
    private function adjacentIn(array $map, array $tiles, int $x, int $y, bool $includeCenter = false): ?array
    {
        foreach ([[0, -1], [1, 0], [0, 1], [-1, 0], [1, -1], [1, 1], [-1, 1], [-1, -1], [0, 0]] as [$dx, $dy]) {
            if ($dx === 0 && $dy === 0 && ! $includeCenter) {
                continue;
            }
            $a = $x + $dx;
            $b = $y + $dy;
            if ($this->inBounds($map, $a, $b) && isset($tiles[$b * $map['width'] + $a])) {
                return ['x' => $a, 'y' => $b];
            }
        }

        return null;
    }

    /**
     * Blocking a "simple" tile cannot disconnect its walkable 4-neighbours: they stay joined around its 3×3 ring.
     *
     * @param  array<int, mixed>  $blocked
     */
    private function isSimpleTile(array $map, array $blocked, int $x, int $y): bool
    {
        $ring = [[0, -1], [1, -1], [1, 0], [1, 1], [0, 1], [-1, 1], [-1, 0], [-1, -1]];
        $open = [];
        foreach ($ring as $position => [$dx, $dy]) {
            $a = $x + $dx;
            $b = $y + $dy;
            $open[$position] = $this->inBounds($map, $a, $b) && $map['collision'][$b * $map['width'] + $a] === '0' && ! isset($blocked[$b * $map['width'] + $a]);
        }
        $arcs = [];
        $arc = -1;
        $start = array_search(false, $open, true);
        if ($start === false) {
            return true;
        }
        for ($step = 1; $step <= 8; $step++) {
            $position = ($start + $step) % 8;
            if (! $open[$position]) {
                continue;
            }
            if (! $open[($position + 7) % 8]) {
                $arc++;
            }
            $arcs[$position] = $arc;
        }
        $orthogonalArcs = [];
        foreach ([0, 2, 4, 6] as $position) {
            if ($open[$position]) {
                $orthogonalArcs[$arcs[$position]] = true;
            }
        }

        return count($orthogonalArcs) <= 1;
    }

    /**
     * @param  array<int, array{x: int, y: int}>  $points
     * @return array<int, string>
     */
    private function tilesOf(array $points, int $width): array
    {
        $tiles = [];
        foreach ($points as $point) {
            $tiles[$point['y'] * $width + $point['x']] = 'suggestion';
        }

        return $tiles;
    }

    private function inBounds(array $map, int $x, int $y): bool
    {
        return $x >= 0 && $y >= 0 && $x < $map['width'] && $y < $map['height'];
    }

    /** @param array<int, string> $reasons */
    private function unreachableMessage(array $reasons, ?array $closest): string
    {
        $labels = [
            'goal_on_collision' => 'cel leży na kafelku z kolizją',
            'goal_occupied_by_npc' => 'na celu stoi blokujący NPC (sprawdź z interaction_radius=1)',
            'no_entrances' => 'na mapę nie prowadzi żadne wejście',
            'invalid_landing' => 'każde wejście ląduje na zablokowanym kafelku',
            'requires_level' => 'jedyne wejścia prowadzące do celu wymagają innego poziomu',
            'above_max_level' => 'gracz przekracza maksymalny poziom jedynych wejść',
            'requires_profession' => 'jedyny teleport do celu jest dla innej profesji',
            'blocked_by_npc' => 'drogę zamykają blokujący NPC',
            'blocked_by_collision' => 'cel jest odcięty kolizją od wszystkich wejść',
        ];
        $text = implode('; ', array_map(fn (string $reason): string => $labels[$reason] ?? $reason, $reasons));
        $closestText = $closest === null ? '' : " Najbliższy osiągalny kafelek: ({$closest['x']},{$closest['y']}), odległość {$closest['distance']}.";

        return 'Cel jest nieosiągalny'.($text === '' ? '.' : ": {$text}.").$closestText;
    }

    /**
     * @param  array{transitions: array<int, array<string, mixed>>, npcs: array<int, array<string, mixed>>, entrances: array<int, string>, tile_count: int}  $cutOff
     * @return array{errors: array<int, string>, warnings: array<int, string>}
     */
    public function describeCutOff(array $cutOff): array
    {
        $errors = [];
        $warnings = [];
        if ($cutOff['transitions'] !== []) {
            $errors[] = 'Rozstawienie odcina przejścia: '.implode(', ', array_map(fn (array $transition): string => "#{$transition['id']} ({$transition['x']},{$transition['y']}) → {$transition['go_map_name']}", $cutOff['transitions'])).'.';
        }
        if ($cutOff['npcs'] !== []) {
            $errors[] = 'Rozstawienie odcina NPC: '.implode(', ', array_map(fn (array $npc): string => "{$npc['name']} #{$npc['npc_id']} ({$npc['x']},{$npc['y']})", $cutOff['npcs'])).'.';
        }
        if ($cutOff['entrances'] !== []) {
            $errors[] = 'Rozstawienie zamyka wejścia na mapę: '.implode(', ', $cutOff['entrances']).'.';
        }
        if ($cutOff['tile_count'] > 0) {
            $warnings[] = "Rozstawienie odcina {$cutOff['tile_count']} wcześniej osiągalnych kafelków.";
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    public function placementMessage(string $code): string
    {
        return [
            'out_of_bounds' => 'pozycja poza mapą.',
            'tile_blocked_by_collision' => 'kafelek ma kolizję.',
            'tile_occupied_by_npc' => 'kafelek zajmuje już NPC.',
            'duplicate_tile' => 'kafelek użyty więcej niż raz.',
            'tile_is_transition' => 'na kafelku jest przejście.',
            'blocks_entrance_landing' => 'kafelek jest miejscem lądowania wejścia na mapę.',
            'unreachable' => 'mob jest nieosiągalny z żadnego wejścia na mapę.',
            'enclosed_by_other_placements' => 'mob zostaje zamknięty przez pozostałe nowe pozycje.',
            'cuts_off_route' => 'ta pozycja sama odcina przejście, NPC albo wejście na mapę.',
            'too_close' => 'za blisko innego moba (min_spacing).',
        ][$code] ?? $code;
    }
}
