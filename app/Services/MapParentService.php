<?php

namespace App\Services;

use App\Models\Door;
use App\Models\Map;
use App\Models\WorldMinimapNode;
use Illuminate\Validation\ValidationException;

class MapParentService
{
    /** @return array<int, int> Map IDs mapped directly to their surface map. */
    public function assignments(string $connection): array
    {
        $maps = Map::on($connection)->select(['id', 'x', 'y', 'parent_map_id'])->get()->keyBy('id');
        $roots = WorldMinimapNode::on($connection)->orderBy('map_id')->pluck('map_id')->unique()->filter(fn ($id) => $maps->has($id));
        $rootIds = array_fill_keys($roots->all(), true);
        $frontier = $roots->mapWithKeys(fn ($id) => [(int) $id => (int) $id])->all();
        $visited = $rootIds;
        $assignments = [];
        $chunkSize = max(1, (int) config('map_parents.chunk_size', 200));
        for ($depth = 0; $depth < max(0, (int) config('map_parents.max_depth', 5)) && $frontier !== []; $depth++) {
            $next = [];
            foreach (array_chunk(array_keys($frontier), $chunkSize) as $sourceIds) {
                $doors = Door::on($connection)->whereIn('map_id', $sourceIds)->orderBy('id')->get(['id', 'map_id', 'go_map_id', 'x', 'y'])->groupBy('map_id');
                foreach ($sourceIds as $sourceId) {
                    $source = $maps->get($sourceId);
                    foreach ($doors->get($sourceId, collect()) as $door) {
                        if ($door->x <= 0 || $door->y <= 0 || $door->x >= $source->x - 1 || $door->y >= $source->y - 1) {
                            continue;
                        }
                        $target = $maps->get($door->go_map_id);
                        if ($target === null || isset($visited[$target->id])) {
                            continue;
                        }
                        $visited[$target->id] = true;
                        $parentId = $target->parent_map_id ?? $frontier[$sourceId];
                        if (! isset($rootIds[$parentId])) {
                            continue;
                        }
                        $next[$target->id] = (int) $parentId;
                        if ($target->parent_map_id === null) {
                            $assignments[$target->id] = (int) $parentId;
                        }
                    }
                }
            }
            $frontier = $next;
        }

        return $assignments;
    }

    /** @return array<int, array{id: int, label: string}> */
    public function options(): array
    {
        return WorldMinimapNode::query()->with('map:id,name')->get()->pluck('map')->filter()->unique('id')->sortBy('name')->map(fn (Map $map) => [
            'id' => (int) $map->id,
            'label' => $map->name.' ['.$map->id.']',
        ])->values()->all();
    }

    public function update(Map $map, ?int $parentId): void
    {
        if ($parentId !== null && ($parentId === $map->id || WorldMinimapNode::query()->where('map_id', $map->id)->exists())) {
            throw ValidationException::withMessages(['parent_map_id' => 'Mapa powierzchniowa nie może mieć mapy nadrzędnej.']);
        }
        $map->update(['parent_map_id' => $parentId]);
    }
}
