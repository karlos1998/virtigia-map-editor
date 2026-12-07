<?php

namespace App\Services\Mcp;

use App\Models\BaseItem;
use App\Models\BaseNpc;
use App\Models\Dialog;
use App\Models\Door;
use App\Models\HotelRoom;
use App\Models\Map;
use App\Models\Npc;
use App\Models\NpcLocation;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MapBundleCopyService
{
    public function __construct(private readonly WorldTemplateConnectionResolver $worlds) {}

    /** @return array<string, mixed> */
    public function plan(array $input, bool $lockLinkedMaps = false): array
    {
        if (array_diff(array_keys($input), ['source_world', 'map_ids', 'map_links', 'dialog_links', 'item_links', 'replace_map_ids', 'npc_links', 'transition_overrides']) !== []) {
            $this->reject('Operacja copy_map_bundle zawiera nieobsługiwane pola.');
        }

        $data = Validator::make($input, [
            'source_world' => ['required', 'string'],
            'map_ids' => ['required', 'array', 'min:1', 'max:30'],
            'map_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'replace_map_ids' => ['sometimes', 'array', 'list', 'max:30'],
            'replace_map_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'map_links' => ['sometimes', 'array', 'max:30'],
            'dialog_links' => ['sometimes', 'array', 'max:100'],
            'item_links' => ['sometimes', 'array', 'max:100'],
            'npc_links' => ['sometimes', 'array', 'max:100'],
            'transition_overrides' => ['sometimes', 'array', 'list', 'max:200'],
            'transition_overrides.*' => ['array:source_id,source_x,source_y,destination_x,destination_y'],
            'transition_overrides.*.source_id' => ['required', 'integer', 'min:1', 'distinct'],
            ...collect(['source_x', 'source_y', 'destination_x', 'destination_y'])->mapWithKeys(fn ($field) => [
                "transition_overrides.*.{$field}" => ['sometimes', 'required', 'integer', 'min:0'],
            ])->all(),
            ...collect(['map_links', 'dialog_links', 'item_links', 'npc_links'])->flatMap(fn ($field) => [
                "{$field}.*" => ['array:source_id,target_id'],
                "{$field}.*.source_id" => ['required', 'integer', 'min:1', 'distinct'],
                "{$field}.*.target_id" => ['required', 'integer', 'min:1'],
            ])->all(),
        ])->validate();

        $source = $this->worlds->resolve(strtolower(trim($data['source_world'])));
        $targetConnection = (new Map)->getConnectionName();
        if ($source === null || $source->connection_name === $targetConnection || ! $this->worlds->registerTemplateConnection($source)) {
            $this->reject('Wybierz dostępny świat źródłowy inny niż docelowy.');
        }

        $connection = $source->connection_name;
        $ids = array_map('intval', $data['map_ids']);
        $maps = Map::on($connection)->whereKey($ids)->orderBy('id')->get()->keyBy('id');
        if (count($maps) !== count($ids)) {
            $this->reject('Brak map źródłowych: '.implode(', ', array_diff($ids, $maps->keys()->all())));
        }
        $replaceIds = array_map('intval', $data['replace_map_ids'] ?? []);
        if (array_diff($replaceIds, $ids) !== []) {
            $this->reject('replace_map_ids musi być podzbiorem map_ids.');
        }
        $targetMaps = Map::query()->whereKey($ids)->orderBy('id')
            ->when($lockLinkedMaps, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        if (array_diff($targetMaps->keys()->all(), $replaceIds) !== [] || array_diff($replaceIds, $targetMaps->keys()->all()) !== []) {
            $this->reject('Zajęte identyfikatory map wymagają dokładnej listy replace_map_ids; wskazane mapy do zastąpienia muszą istnieć.');
        }

        $mapLinks = array_map('intval', array_column($data['map_links'] ?? [], 'target_id', 'source_id'));
        if (array_intersect($ids, array_keys($mapLinks)) !== []) {
            $this->reject('map_links może wskazywać tylko zewnętrzne mapy źródłowe.');
        }
        $linkedMaps = Map::query()->whereKey(array_values($mapLinks))->orderBy('id')
            ->when($lockLinkedMaps, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        if (count($linkedMaps) !== count(array_unique($mapLinks))) {
            $this->reject('Co najmniej jedna zewnętrzna mapa docelowa nie istnieje.');
        }
        $mappedIds = array_combine($ids, $ids) + $mapLinks;
        $dialogLinks = array_map('intval', array_column($data['dialog_links'] ?? [], 'target_id', 'source_id'));
        $itemLinks = array_map('intval', array_column($data['item_links'] ?? [], 'target_id', 'source_id'));
        $targetDialogIds = Dialog::query()->whereKey(array_values($dialogLinks))->pluck('id')->all();
        $targetItemIds = BaseItem::query()->whereKey(array_values($itemLinks))->pluck('id')->all();
        $warnings = [];
        $npcLinks = array_map('intval', array_column($data['npc_links'] ?? [], 'target_id', 'source_id'));
        $linkedNpcs = Npc::query()->whereKey(array_values($npcLinks))->orderBy('id')
            ->when($lockLinkedMaps, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        if (count($linkedNpcs) !== count($npcLinks) || count(array_unique($npcLinks)) !== count($npcLinks)) {
            $this->reject('npc_links musi wskazywać różne, istniejące NPC docelowe.');
        }
        $oldLocations = NpcLocation::query()->whereIn('map_id', $ids)->orderBy('id')
            ->when($lockLinkedMaps, fn ($query) => $query->lockForUpdate())->get();
        $oldDoors = Door::query()->where(fn ($query) => $query->whereIn('map_id', $replaceIds)->orWhereIn('go_map_id', $replaceIds))
            ->orderBy('id')->when($lockLinkedMaps, fn ($query) => $query->lockForUpdate())->get();
        if (HotelRoom::query()->whereIn('door_id', $oldDoors->modelKeys())
            ->when($lockLinkedMaps, fn ($query) => $query->lockForUpdate())->get()->isNotEmpty()) {
            $this->reject('Nie można zastąpić przejścia przypisanego do pokoju hotelowego.');
        }
        foreach ($oldDoors as $door) {
            if ($door->required_base_item_id || (int) $door->min_lvl !== 0 || (int) $door->max_lvl !== 0) {
                $this->reject("Istniejące przejście {$door->id} ma wymagania klucza lub poziomu. Nie można ich usunąć przez zastąpienie pakietu.");
            }
            if (array_diff([(int) $door->map_id, (int) $door->go_map_id], [...$ids, ...array_values($mapLinks)]) !== []) {
                $this->reject("Istniejące przejście {$door->id} prowadzi poza mapy pakietu i jawnie powiązane mapy zewnętrzne.");
            }
        }

        $mapRows = [];
        foreach ($maps as $map) {
            $row = Arr::only($map->getAttributes(), [...$map->getFillable(), 'id', 'thumbnail_src', 'welcome']);
            $length = $map->x * $map->y;
            $collision = (string) $map->col;
            $paddingLength = strlen($collision) - $length;
            if ($length > 0 && $paddingLength > 0 && strspn(substr($collision, $length), '0') === $paddingLength) {
                $collision = substr($collision, 0, $length);
                $warnings[] = $paddingLength === 2
                    ? "Mapa {$map->id}: usunięto dwa nadmiarowe zera z końca kolizji."
                    : "Mapa {$map->id}: usunięto {$paddingLength} nadmiarowych zer z końca kolizji.";
            }
            if ($length < 1 || strlen($collision) !== $length || strspn($collision, '01') !== $length) {
                $this->reject("Mapa {$map->id} ma nieprawidłową kolizję.");
            }

            $row['col'] = $collision;
            $row['parent_map_id'] = $mappedIds[$map->parent_map_id] ?? null;
            if (($map->parent_map_id && $row['parent_map_id'] === null) || $map->respawn_point_id) {
                $warnings[] = "Mapa {$map->id}: pominięto niepowiązaną mapę nadrzędną lub punkt odrodzenia.";
            }
            if ($source->slug === 'classic' && (int) ($row['pvp'] ?? 0) === 2) {
                $row['pvp'] = 3;
            }
            $mapRows[] = $row;
        }

        $locations = NpcLocation::on($connection)->whereIn('map_id', $ids)->orderBy('id')->get();
        $npcs = Npc::on($connection)->whereKey($locations->pluck('npc_id')->unique()->all())->orderBy('id')->get()->keyBy('id');
        if (array_diff(array_keys($npcLinks), $npcs->keys()->all()) !== []) {
            $this->reject('npc_links może wskazywać tylko źródłowe NPC znajdujące się w kopiowanym pakiecie.');
        }
        $bases = BaseNpc::on($connection)->whereKey($npcs->pluck('base_npc_id')->unique()->all())->orderBy('id')->get()->keyBy('id');
        $npcRows = [];
        foreach ($npcs as $npc) {
            if (isset($npcLinks[$npc->id])) {
                continue;
            }
            if (! isset($bases[$npc->base_npc_id])) {
                $this->reject("NPC {$npc->id} nie ma BaseNPC w świecie źródłowym.");
            }
            $row = Arr::only($npc->getAttributes(), ['id', 'base_npc_id', 'enabled', 'auto_start_dialog', 'auto_start_dialog_range']);
            $row['dialog_id'] = $dialogLinks[$npc->dialog_id] ?? null;
            if ($npc->dialog_id && ($row['dialog_id'] === null || ! in_array($row['dialog_id'], $targetDialogIds, true))) {
                $this->reject("NPC {$npc->id} wymaga mapowania dialogu {$npc->dialog_id} w dialog_links.");
            }
            if ($npc->group_id) {
                $warnings[] = "NPC {$npc->id}: pominięto grupę ze świata źródłowego.";
            }
            $npcRows[] = $row;
        }

        $baseRows = $bases->only(array_column($npcRows, 'base_npc_id'))
            ->map(fn (BaseNpc $base): array => Arr::only($base->getAttributes(), [...$base->getFillable(), 'id']))->values()->all();
        $locationRows = [];
        foreach ($locations as $location) {
            $this->assertTile($maps[$location->map_id], (int) $location->x, (int) $location->y);
            if (substr((string) $maps[$location->map_id]->col, $location->y * $maps[$location->map_id]->x + $location->x, 1) === '1') {
                $warnings[] = "Zachowano źródłowe rozmieszczenie NPC {$location->npc_id} na zablokowanym polu {$location->map_id} ({$location->x},{$location->y}), np. na meblu.";
            }
            if (! isset($npcs[$location->npc_id])) {
                $this->reject("Rozmieszczenie {$location->id} nie wskazuje istniejącego NPC.");
            }
            $locationRows[] = Arr::only($location->getAttributes(), ['map_id', 'npc_id', 'x', 'y']);
        }

        $doors = Door::on($connection)->where(fn ($query) => $query->whereIn('map_id', $ids)->orWhereIn('go_map_id', $ids))->orderBy('id')->get();
        $hotelDoors = HotelRoom::on($connection)->whereIn('door_id', $doors->modelKeys())->pluck('door_id')->all();
        $doorRows = [];
        $overrides = collect($data['transition_overrides'] ?? [])->keyBy('source_id');
        $usedOverrides = [];
        foreach ($doors as $door) {
            $from = $mappedIds[$door->map_id] ?? null;
            $to = $mappedIds[$door->go_map_id] ?? null;
            if ($from === null || $to === null) {
                $warnings[] = "Pominięto przejście {$door->id}: {$door->map_id} → {$door->go_map_id} (brak mapowania zewnętrznego).";

                continue;
            }
            if (in_array($door->id, $hotelDoors, true)) {
                $this->reject("Przejście {$door->id} należy do pokoju hotelowego.");
            }
            $override = $overrides->get($door->id, []);
            $door->x = $override['source_x'] ?? $door->x;
            $door->y = $override['source_y'] ?? $door->y;
            $door->go_x = $override['destination_x'] ?? $door->go_x;
            $door->go_y = $override['destination_y'] ?? $door->go_y;
            $usedOverrides[] = $door->id;
            $this->assertTile($maps[$from] ?? $linkedMaps[$from], (int) $door->x, (int) $door->y);
            $this->assertTile($maps[$to] ?? $linkedMaps[$to], (int) $door->go_x, (int) $door->go_y);
            if (! isset($maps[$from])) {
                $tile = ['map_id' => $from, 'x' => $door->x, 'y' => $door->y];
                if (Door::query()->where($tile)->whereNotIn('id', $oldDoors->modelKeys())->exists()) {
                    $this->reject("Pole wejściowe na mapie {$from} ({$door->x},{$door->y}) jest zajęte.");
                }
            }

            $requiredItem = $itemLinks[$door->required_base_item_id] ?? null;
            if ($door->required_base_item_id && ($requiredItem === null || ! in_array($requiredItem, $targetItemIds, true))) {
                $this->reject("Przejście {$door->id} wymaga mapowania przedmiotu {$door->required_base_item_id} w item_links.");
            }
            $doorRows[] = [
                'map_id' => $from, 'x' => $door->x, 'y' => $door->y,
                'go_map_id' => $to, 'go_x' => $door->go_x, 'go_y' => $door->go_y,
                'min_lvl' => (int) $door->min_lvl ?: null,
                'max_lvl' => (int) $door->max_lvl ?: null,
                'required_base_item_id' => $requiredItem,
            ];
        }
        if ($overrides->keys()->diff($usedOverrides)->isNotEmpty()) {
            $this->reject('transition_overrides wskazuje niekopiowane przejście źródłowe.');
        }

        $this->validateFinalPlacements($maps, $linkedMaps, $oldLocations, $locationRows, $doorRows, $npcLinks, $npcs, $bases);
        $replacement = [
            'maps' => $targetMaps->map->getAttributes()->values()->all(),
            'doors' => $oldDoors->map->getAttributes()->all(),
            'locations' => $oldLocations->map->getAttributes()->all(),
            'npcs' => $linkedNpcs->map->getAttributes()->values()->all(),
            'linked_npc_locations' => NpcLocation::query()->whereIn('npc_id', array_values($npcLinks))->orderBy('id')
                ->when($lockLinkedMaps, fn ($query) => $query->lockForUpdate())->get()->map->getAttributes()->all(),
            'external_maps' => $linkedMaps->map->getAttributes()->values()->all(),
        ];

        foreach ($mapRows as $row) {
            $this->assertAsset('locations', $row['src']);
        }
        foreach ($baseRows as $row) {
            $this->assertAsset('npc', $row['src']);
        }

        $warnings[] = 'Kopia obejmuje mapy, grafiki, ustawienia BaseNPC, rozmieszczenie i przejścia. Loot, ataki specjalne, gatunki, tagi i inne powiązania świata nie są importowane.';
        $rows = ['maps' => $mapRows, 'base_npcs' => $baseRows, 'npcs' => $npcRows, 'locations' => $locationRows, 'doors' => $doorRows];

        return [
            'rows' => $rows,
            'replacement' => $replacement,
            'npc_links' => $npcLinks,
            'fingerprint' => hash('sha256', json_encode([$rows, $replacement, $npcLinks], JSON_THROW_ON_ERROR)),
            'warnings' => $warnings,
            'summary' => [
                'source_world' => $source->slug,
                'maps' => array_map(fn (array $map): array => Arr::only($map, ['id', 'name', 'x', 'y', 'parent_map_id']), $mapRows),
                'npcs' => array_map(fn (array $npc): array => [...$npc, 'name' => $bases[$npc['base_npc_id']]->name], $npcRows),
                'locations' => $locationRows,
                'external_maps' => $linkedMaps->map(fn (Map $map): array => ['id' => $map->id, 'name' => $map->name])->values()->all(),
                'transitions' => $doorRows,
                'created_map_ids' => array_values(array_diff($ids, $replaceIds)),
                'replaced_map_ids' => $replaceIds,
                'replaced_maps' => $replacement['maps'],
                'removed_transitions' => $replacement['doors'],
                'preserved_locations' => $oldLocations->whereNotIn('npc_id', array_values($npcLinks))->map->getAttributes()->values()->all(),
                'reused_npcs' => $replacement['npcs'],
                'moved_npc_locations' => $replacement['linked_npc_locations'],
                'transition_overrides' => $data['transition_overrides'] ?? [],
            ],
        ];
    }

    /** @return array<string, list<int>> */
    public function copy(array $plan, string $world, array &$uploadedAssets): array
    {
        $rows = $plan['rows'];
        $replacedIds = array_column($plan['replacement']['maps'], 'id');
        Door::query()->whereKey(array_column($plan['replacement']['doors'], 'id'))->delete();
        NpcLocation::query()->whereIn('npc_id', array_values($plan['npc_links']))->whereIn('map_id', array_column($rows['maps'], 'id'))->delete();
        $prefix = $world.'/mcp-copy-'.Str::uuid();
        foreach ($rows['maps'] as &$row) {
            $row = $this->copyMapAssets($row, $prefix.'/map-'.$row['id'], $prefix.'/thumbnail-'.$row['id'], $uploadedAssets);
        }
        unset($row);
        $parents = [];
        foreach ($rows['maps'] as $row) {
            $parents[$row['id']] = $row['parent_map_id'];
            $row['parent_map_id'] = null;
            if (in_array($row['id'], $replacedIds, true)) {
                Map::query()->whereKey($row['id'])->getQuery()->update([...Arr::except($row, ['id']), 'updated_at' => now()]);
            } else {
                Map::query()->getQuery()->insert($this->timestamped($row));
            }
        }
        foreach (array_filter($parents) as $mapId => $parentId) {
            Map::query()->whereKey($mapId)->update(['parent_map_id' => $parentId]);
        }

        $baseIds = [];
        foreach ($rows['base_npcs'] as $row) {
            $sourceId = $row['id'];
            unset($row['id']);
            $row['src'] = $this->copyAsset('npc', $row['src'], $prefix.'/base-'.$sourceId, $uploadedAssets);
            $baseIds[$sourceId] = (int) BaseNpc::query()->getQuery()->insertGetId($this->timestamped($row));
        }

        $npcIds = $plan['npc_links'];
        $createdNpcIds = [];
        foreach ($rows['npcs'] as $row) {
            $sourceId = $row['id'];
            unset($row['id']);
            $row['base_npc_id'] = $baseIds[$row['base_npc_id']];
            $npcIds[$sourceId] = (int) Npc::query()->getQuery()->insertGetId($this->timestamped($row));
            $createdNpcIds[] = $npcIds[$sourceId];
        }
        foreach ($rows['locations'] as $row) {
            $row['npc_id'] = $npcIds[$row['npc_id']];
            NpcLocation::query()->getQuery()->insert($this->timestamped($row));
        }

        $doorIds = [];
        foreach ($rows['doors'] as $row) {
            $doorIds[] = (int) Door::query()->getQuery()->insertGetId($this->timestamped($row));
        }

        return [
            'maps' => array_values(array_diff(array_keys($parents), $replacedIds)),
            'base_npcs' => array_values($baseIds),
            'npcs' => $createdNpcIds,
            'map_transitions' => $doorIds,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Map>  $maps
     * @param  \Illuminate\Support\Collection<int, Map>  $linkedMaps
     * @param  \Illuminate\Support\Collection<int, NpcLocation>  $oldLocations
     * @param  list<array{map_id: int, npc_id: int, x: int, y: int}>  $locations
     * @param  list<array<string, mixed>>  $doors
     * @param  array<int, int>  $npcLinks
     * @param  \Illuminate\Support\Collection<int, Npc>  $npcs
     * @param  \Illuminate\Support\Collection<int, BaseNpc>  $bases
     */
    private function validateFinalPlacements(
        \Illuminate\Support\Collection $maps,
        \Illuminate\Support\Collection $linkedMaps,
        \Illuminate\Support\Collection $oldLocations,
        array $locations,
        array $doors,
        array $npcLinks,
        \Illuminate\Support\Collection $npcs,
        \Illuminate\Support\Collection $bases,
    ): void {
        $targetNpcIds = array_values(array_unique([...$oldLocations->pluck('npc_id')->all(), ...array_values($npcLinks)]));
        $targetNpcs = Npc::query()->whereKey($targetNpcIds)->with('base')->get()->keyBy('id');
        if ($targetNpcs->count() !== count($targetNpcIds) || $targetNpcs->contains(fn (Npc $npc): bool => $npc->base === null)) {
            $this->reject('Istniejące rozmieszczenie NPC wskazuje nieprawidłowy NPC lub BaseNPC.');
        }
        $occupied = [];
        $externalTiles = [];
        foreach ($doors as $door) {
            foreach ([[$door['map_id'], $door['x'], $door['y']], [$door['go_map_id'], $door['go_x'], $door['go_y']]] as [$mapId, $x, $y]) {
                if (! isset($maps[$mapId])) {
                    $externalTiles[$mapId.':'.$x.':'.$y] = ['map_id' => $mapId, 'x' => $x, 'y' => $y];
                }
            }
        }
        if ($externalTiles !== []) {
            $externalLocations = NpcLocation::query()->where(function ($query) use ($externalTiles): void {
                foreach ($externalTiles as $tile) {
                    $query->orWhere(fn ($query) => $query->where($tile));
                }
            })->with('npc.base')->get();
            foreach ($externalLocations as $location) {
                if ($location->npc?->base === null) {
                    $this->reject("Rozmieszczenie {$location->id} na mapie zewnętrznej wskazuje nieprawidłowy NPC lub BaseNPC.");
                }
                if ((int) $location->npc->base->type !== 4) {
                    $occupied[$location->map_id.':'.$location->x.':'.$location->y] = true;
                }
            }
        }
        foreach ($oldLocations as $location) {
            if (in_array((int) $location->npc_id, $npcLinks, true)) {
                continue;
            }
            $this->assertTile($maps[$location->map_id], $location->x, $location->y);
            if ((int) $targetNpcs[$location->npc_id]->base->type !== 4) {
                $this->assertWalkable($maps[$location->map_id], $location->x, $location->y);
                $occupied[$location->map_id.':'.$location->x.':'.$location->y] = true;
            }
        }
        foreach ($locations as $location) {
            $npcId = $location['npc_id'];
            $base = isset($npcLinks[$npcId]) ? $targetNpcs[$npcLinks[$npcId]]->base : $bases[$npcs[$npcId]->base_npc_id];
            if ((int) $base->type === 4) {
                continue;
            }
            $tile = $location['map_id'].':'.$location['x'].':'.$location['y'];
            if (isset($occupied[$tile])) {
                $this->reject("NPC koliduje z innym NPC na polu {$tile}.");
            }
            $occupied[$tile] = true;
        }
        $doorTiles = [];
        foreach ($doors as $door) {
            $tile = $door['map_id'].':'.$door['x'].':'.$door['y'];
            if (isset($occupied[$tile]) || isset($doorTiles[$tile])) {
                $this->reject("Przejście koliduje z NPC lub innym przejściem na polu {$tile}.");
            }
            $doorTiles[$tile] = true;
            foreach ([[$door['map_id'], $door['x'], $door['y']], [$door['go_map_id'], $door['go_x'], $door['go_y']]] as [$mapId, $x, $y]) {
                if (isset($occupied[$mapId.':'.$x.':'.$y])) {
                    $this->reject("Przejście lub miejsce lądowania koliduje z NPC na polu {$mapId}:{$x}:{$y}.");
                }
                $this->assertWalkable($maps[$mapId] ?? $linkedMaps[$mapId], $x, $y);
            }
        }
    }

    private function assertWalkable(Map $map, int $x, int $y): void
    {
        $this->assertTile($map, $x, $y);
        if (substr((string) $map->col, $y * $map->x + $x, 1) !== '0') {
            $this->reject("Pole ({$x},{$y}) na mapie {$map->id} jest zablokowane.");
        }
    }

    public function cloneMap(Map $source, string $name, string $world, array &$uploadedAssets): Map
    {
        $map = $source->replicate();
        $prefix = $world.'/mcp-clone-'.Str::uuid();
        $assets = $this->copyMapAssets($source->only(['src', 'thumbnail_src']), $prefix, $prefix.'/thumbnail', $uploadedAssets);

        $map->forceFill([...$assets, 'name' => $name])->save();

        return $map;
    }

    private function copyMapAssets(array $row, string $prefix, string $thumbnailPrefix, array &$uploadedAssets): array
    {
        $row['src'] = $this->copyAsset('locations', $row['src'], $prefix, $uploadedAssets);
        $thumbnail = $row['thumbnail_src'] ?? null;
        $row['thumbnail_src'] = $thumbnail && Storage::disk('s3')->exists('img/locations/'.ltrim($thumbnail, '/'))
            ? $this->copyAsset('locations', $thumbnail, $thumbnailPrefix, $uploadedAssets)
            : null;

        return $row;
    }

    private function assertTile(Map $map, int $x, int $y): void
    {
        if ($x < 0 || $y < 0 || $x >= $map->x || $y >= $map->y) {
            $this->reject("Pole ({$x},{$y}) wykracza poza mapę {$map->id}.");
        }
    }

    private function assertAsset(string $directory, ?string $src): void
    {
        if (! $src || ! Storage::disk('s3')->exists("img/{$directory}/".ltrim($src, '/'))) {
            $this->reject("Brakuje grafiki {$directory}/{$src}.");
        }
    }

    private function copyAsset(string $directory, string $src, string $destination, array &$uploadedAssets): string
    {
        $destination .= '/'.basename($src);
        $path = "img/{$directory}/{$destination}";
        $uploadedAssets[] = $path;
        if (! Storage::disk('s3')->copy("img/{$directory}/".ltrim($src, '/'), $path)) {
            $this->reject("Nie udało się skopiować grafiki {$src}.");
        }

        return $destination;
    }

    private function timestamped(array $row): array
    {
        $now = now();

        return $row + ['created_at' => $now, 'updated_at' => $now];
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['map_bundle' => $message]);
    }
}
