<?php

namespace App\Services\Mcp;

use App\Models\BaseNpc;
use App\Models\Map as GameMap;
use App\Models\Npc;
use App\Models\NpcLocation;
use App\Services\GridPathfinder;
use App\Services\NpcTileBlocking;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MobGroupService
{
    public const MAX_PATH_STEPS = 8;

    public function __construct(
        private readonly MapReachabilityService $reachability,
        private readonly GridPathfinder $paths,
    ) {}

    /**
     * Existing spatial operations do not project group geometry; refuse edits that could split a group.
     *
     * @param  array<int, array<string, mixed>>  $operations
     */
    public function assertUngroupedSpatialEdits(array $operations, bool $lock = false): void
    {
        $npcIds = [];
        $mapIds = [];
        foreach ($operations as $operation) {
            if (in_array($operation['type'], ['move_npc_location', 'remove_npc_location'], true) && isset($operation['npc_id'])) {
                $npcIds[] = (int) $operation['npc_id'];
            }
            if ($operation['type'] === 'update_map_collisions' && isset($operation['map_id'])) {
                $mapIds[] = (int) $operation['map_id'];
            }
        }
        if ($npcIds === [] && $mapIds === []) {
            return;
        }
        if ($lock) {
            GameMap::query()->whereKey($mapIds)->orderBy('id')->lockForUpdate()->get();
            $locations = NpcLocation::query()->whereIn('map_id', $mapIds)->orWhereIn('npc_id', $npcIds)->orderBy('id')->lockForUpdate()->get();
            $npcIds = array_unique([...$npcIds, ...$locations->pluck('npc_id')->all()]);
        }
        $query = Npc::query()->where(fn ($query) => $query->whereIn('id', $npcIds)
            ->orWhereHas('locations', fn ($query) => $query->whereIn('map_id', $mapIds)))->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        if ($query->get(['id', 'group_id'])->contains(fn (Npc $npc): bool => $npc->group_id !== null)) {
            throw ValidationException::withMessages(['operations' => 'MCP nie zmienia lokalizacji członków grup ani kolizji map z grupami bojowymi. Najpierw rozłącz odpowiednie grupy lub cofnij commit, który je utworzył, aby nie połączyć mobów przez ścianę.']);
        }
    }

    /**
     * Group-only batches preserve the geometry checked before saving.
     *
     * @param  array<int, array<string, mixed>>  $operations
     * @return array{groups: array<int, array<string, mixed>>, fingerprint: string}
     */
    public function plan(array $operations, bool $lock = false): array
    {
        Validator::make(['operations' => $operations], [
            'operations' => ['required', 'array', 'min:1', 'max:30'],
            'operations.*' => ['required', 'array:type,data'],
            'operations.*.type' => ['required', 'in:create_npc_group'],
            'operations.*.data' => ['required', 'array:map_id,npc_ids'],
            'operations.*.data.map_id' => ['required', 'integer', 'min:1'],
            'operations.*.data.npc_ids' => ['required', 'array', 'list', 'min:2', 'max:10'],
            'operations.*.data.npc_ids.*' => ['required', 'integer', 'min:1'],
        ])->validate();
        $allIds = array_map('intval', array_merge(...array_column(array_column($operations, 'data'), 'npc_ids')));
        if (count($allIds) !== count(array_unique($allIds))) {
            throw ValidationException::withMessages(['npc_ids' => 'Każdy NPC może wystąpić tylko raz w szkicu grup.']);
        }
        $mapIds = array_unique(array_column(array_column($operations, 'data'), 'map_id'));
        if ($lock) {
            GameMap::query()->whereKey($mapIds)->orderBy('id')->lockForUpdate()->get();
            $locations = NpcLocation::query()->whereIn('map_id', $mapIds)->orWhereIn('npc_id', $allIds)->orderBy('id')->lockForUpdate()->get();
            $npcs = Npc::query()->whereKey(array_unique([...$allIds, ...$locations->pluck('npc_id')->all()]))->orderBy('id')->lockForUpdate()->get();
            BaseNpc::query()->whereKey($npcs->pluck('base_npc_id'))->orderBy('id')->lockForUpdate()->get();
        }
        $contexts = [];
        $groups = [];
        foreach ($operations as $index => $operation) {
            $mapId = (int) $operation['data']['map_id'];
            $map = GameMap::query()->find($mapId);
            if ($map === null) {
                throw ValidationException::withMessages(['map_id' => "Mapa #{$mapId} nie istnieje."]);
            }
            $contexts[$mapId] ??= $this->reachability->context($map);
            $report = $this->check($map, array_map('intval', $operation['data']['npc_ids']), $contexts[$mapId]);
            if (! $report['valid']) {
                throw ValidationException::withMessages(['operations' => array_map(fn (string $error): string => 'Grupa '.($index + 1).': '.$error, $report['errors'])]);
            }
            $groups[] = $report;
        }

        return ['groups' => $groups, 'fingerprint' => hash('sha256', json_encode(array_column($groups, 'fingerprint'), JSON_THROW_ON_ERROR))];
    }

    /**
     * @param  array<int, int>  $npcIds
     * @param  array<string, mixed>|null  $context
     * @return array<string, mixed>
     */
    public function check(GameMap $map, array $npcIds, ?array $context = null): array
    {
        $context ??= $this->reachability->context($map);
        $npcs = Npc::query()->with(['base', 'locations' => fn ($query) => $query->orderBy('id')])->whereKey($npcIds)->orderBy('id')->get();
        $errors = [];
        $members = [];
        if (count($npcIds) < 2 || count($npcIds) > 10 || count(array_unique($npcIds)) !== count($npcIds) || $npcs->count() !== count($npcIds)) {
            $errors[] = 'Podaj od 2 do 10 różnych, istniejących NPC.';
        }
        if ($context['geometry'] !== 'ready') {
            $errors[] = 'Mapa nie ma poprawnych danych kolizji.';
        }
        $grid = $context['map'];
        foreach ($npcs as $npc) {
            if ($npc->locations->count() !== 1) {
                $errors[] = "NPC #{$npc->id}: wymagane jest dokładnie jedno wystąpienie moba, aby grupa nie łączyła różnych spawnów.";

                continue;
            }
            $location = $npc->locations->first();
            $memberErrors = [];
            if (! $npc->enabled || ! NpcTileBlocking::isMob($npc->base?->category) || ! NpcTileBlocking::blocksTile($npc->base?->type)) {
                $memberErrors[] = 'wymagany jest aktywny mob';
            }
            if ($npc->group_id !== null) {
                $memberErrors[] = 'mob ma już grupę bojową';
            }
            if ((int) $location->map_id !== (int) $map->id) {
                $memberErrors[] = 'mob znajduje się na innej mapie';
            }
            $x = (int) $location->x;
            $y = (int) $location->y;
            if ($context['geometry'] !== 'ready' || ! $this->passable($grid, [], $x, $y)) {
                $memberErrors[] = 'pole moba jest poza mapą lub na kolizji';
            }
            foreach ($memberErrors as $error) {
                $errors[] = "NPC #{$npc->id}: {$error}.";
            }
            $members[] = ['npc_id' => (int) $npc->id, 'name' => $npc->base?->name, 'group_id' => $npc->group_id,
                'location_id' => (int) $location->id, 'map_id' => (int) $location->map_id, 'x' => $x, 'y' => $y];
        }
        $blocked = [];
        foreach ($context['npcs'] as $npc) {
            if ($npc['blocks_tile'] && ! in_array($npc['npc_id'], $npcIds, true)) {
                $blocked[$npc['y'] * $grid['width'] + $npc['x']] = true;
            }
        }
        $pairs = [];
        if ($errors === []) {
            foreach ($members as $i => $source) {
                foreach (array_slice($members, $i + 1) as $target) {
                    $route = $this->paths->find($grid, $source, $target, $blocked);
                    $steps = $route['status'] === 'reachable' ? count($route['path']) - 1 : null;
                    $clearLine = $this->clearLine($grid, $blocked, $source, $target);
                    $valid = $steps !== null && $steps > 0 && $steps <= self::MAX_PATH_STEPS && $clearLine;
                    $pairs[] = ['npc_ids' => [$source['npc_id'], $target['npc_id']], 'valid' => $valid,
                        'steps' => $steps, 'clear_line' => $clearLine, 'path' => array_slice($route['path'], 0, self::MAX_PATH_STEPS + 1)];
                    if (! $valid) {
                        $errors[] = "NPC #{$source['npc_id']} i #{$target['npc_id']}: brak krótkiej drogi bez kolizji (maksymalnie ".self::MAX_PATH_STEPS.' kroków) lub kolizja/pole innego NPC pomiędzy członkami grupy.';
                    }
                }
            }
        }

        return ['valid' => $errors === [], 'errors' => $errors, 'map' => ['id' => (int) $map->id, 'name' => $map->name],
            'members' => $members, 'pairs' => $pairs, 'max_path_steps' => self::MAX_PATH_STEPS,
            'fingerprint' => hash('sha256', json_encode([$grid, $context['npcs'], $npcs->map(fn (Npc $npc): array => [$npc->getAttributes(), $npc->base?->getAttributes(), $npc->locations->map->getAttributes()->all()])->all()], JSON_THROW_ON_ERROR))];
    }

    /**
     * @param  array<string, mixed>  $grid
     * @param  array<int, bool>  $blocked
     */
    private function passable(array $grid, array $blocked, int $x, int $y): bool
    {
        return $x >= 0 && $y >= 0 && $x < $grid['width'] && $y < $grid['height']
            && ($grid['collision'][$y * $grid['width'] + $x] ?? null) === '0'
            && ! isset($blocked[$y * $grid['width'] + $x]);
    }

    /**
     * Supercover of the segment between tile centres, including both cells at a diagonal corner.
     *
     * @param  array<string, mixed>  $grid
     * @param  array<int, bool>  $blocked
     * @param  array{x: int, y: int}  $source
     * @param  array{x: int, y: int}  $target
     */
    private function clearLine(array $grid, array $blocked, array $source, array $target): bool
    {
        $x = $source['x'];
        $y = $source['y'];
        $nx = abs($target['x'] - $x);
        $ny = abs($target['y'] - $y);
        $sx = $target['x'] <=> $x;
        $sy = $target['y'] <=> $y;
        $ix = 0;
        $iy = 0;
        if (! $this->passable($grid, $blocked, $x, $y)) {
            return false;
        }
        while ($ix < $nx || $iy < $ny) {
            $decision = (1 + 2 * $ix) * $ny - (1 + 2 * $iy) * $nx;
            if ($decision === 0) {
                if (! $this->passable($grid, $blocked, $x + $sx, $y) || ! $this->passable($grid, $blocked, $x, $y + $sy)) {
                    return false;
                }
                $x += $sx;
                $y += $sy;
                $ix++;
                $iy++;
            } elseif ($decision < 0) {
                $x += $sx;
                $ix++;
            } else {
                $y += $sy;
                $iy++;
            }
            if (! $this->passable($grid, $blocked, $x, $y)) {
                return false;
            }
        }

        return true;
    }
}
