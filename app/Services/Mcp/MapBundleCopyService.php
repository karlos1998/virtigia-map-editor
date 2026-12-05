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
        if (array_diff(array_keys($input), ['source_world', 'map_ids', 'map_links', 'dialog_links', 'item_links']) !== []) {
            $this->reject('Operacja copy_map_bundle zawiera nieobsługiwane pola.');
        }

        $data = Validator::make($input, [
            'source_world' => ['required', 'string'],
            'map_ids' => ['required', 'array', 'min:1', 'max:30'],
            'map_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'map_links' => ['sometimes', 'array', 'max:30'],
            'dialog_links' => ['sometimes', 'array', 'max:100'],
            'item_links' => ['sometimes', 'array', 'max:100'],
            ...collect(['map_links', 'dialog_links', 'item_links'])->flatMap(fn ($field) => [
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
        if (Map::query()->whereKey($ids)->exists()) {
            $this->reject('Co najmniej jeden identyfikator kopiowanej mapy jest już zajęty w świecie docelowym.');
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

        $mapRows = [];
        foreach ($maps as $map) {
            $row = Arr::only($map->getAttributes(), [...$map->getFillable(), 'id', 'thumbnail_src', 'welcome']);
            $length = $map->x * $map->y;
            $collision = (string) $map->col;
            if (strlen($collision) === $length + 2 && str_ends_with($collision, '00')) {
                $collision = substr($collision, 0, $length);
                $warnings[] = "Mapa {$map->id}: usunięto dwa nadmiarowe zera z końca kolizji.";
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
        $bases = BaseNpc::on($connection)->whereKey($npcs->pluck('base_npc_id')->unique()->all())->orderBy('id')->get()->keyBy('id');
        $npcRows = [];
        foreach ($npcs as $npc) {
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

        $baseRows = $bases->map(fn (BaseNpc $base): array => Arr::only($base->getAttributes(), [...$base->getFillable(), 'id']))->values()->all();
        $locationRows = [];
        foreach ($locations as $location) {
            $this->assertTile($maps[$location->map_id], (int) $location->x, (int) $location->y);
            if (! isset($npcs[$location->npc_id])) {
                $this->reject("Rozmieszczenie {$location->id} nie wskazuje istniejącego NPC.");
            }
            $locationRows[] = Arr::only($location->getAttributes(), ['map_id', 'npc_id', 'x', 'y']);
        }

        $doors = Door::on($connection)->where(fn ($query) => $query->whereIn('map_id', $ids)->orWhereIn('go_map_id', $ids))->orderBy('id')->get();
        $hotelDoors = HotelRoom::on($connection)->whereIn('door_id', $doors->modelKeys())->pluck('door_id')->all();
        $doorRows = [];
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
            $this->assertTile($maps[$from] ?? $linkedMaps[$from], (int) $door->x, (int) $door->y);
            $this->assertTile($maps[$to] ?? $linkedMaps[$to], (int) $door->go_x, (int) $door->go_y);
            if (! isset($maps[$from])) {
                $tile = ['map_id' => $from, 'x' => $door->x, 'y' => $door->y];
                if (Door::query()->where($tile)->exists() || NpcLocation::query()->where($tile)->exists()) {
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
            'fingerprint' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)),
            'warnings' => $warnings,
            'summary' => [
                'source_world' => $source->slug,
                'maps' => array_map(fn (array $map): array => Arr::only($map, ['id', 'name', 'x', 'y', 'parent_map_id']), $mapRows),
                'npcs' => array_map(fn (array $npc): array => [...$npc, 'name' => $bases[$npc['base_npc_id']]->name], $npcRows),
                'locations' => $locationRows,
                'external_maps' => $linkedMaps->map(fn (Map $map): array => ['id' => $map->id, 'name' => $map->name])->values()->all(),
                'transitions' => $doorRows,
            ],
        ];
    }

    /** @return array<string, list<int>> */
    public function copy(array $plan, string $world, array &$uploadedAssets): array
    {
        $rows = $plan['rows'];
        $prefix = $world.'/mcp-copy-'.Str::uuid();
        foreach ($rows['maps'] as &$row) {
            $row = $this->copyMapAssets($row, $prefix.'/map-'.$row['id'], $prefix.'/thumbnail-'.$row['id'], $uploadedAssets);
        }
        unset($row);
        $parents = [];
        foreach ($rows['maps'] as $row) {
            $parents[$row['id']] = $row['parent_map_id'];
            $row['parent_map_id'] = null;
            Map::query()->getQuery()->insert($this->timestamped($row));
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

        $npcIds = [];
        foreach ($rows['npcs'] as $row) {
            $sourceId = $row['id'];
            unset($row['id']);
            $row['base_npc_id'] = $baseIds[$row['base_npc_id']];
            $npcIds[$sourceId] = (int) Npc::query()->getQuery()->insertGetId($this->timestamped($row));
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
            'maps' => array_keys($parents),
            'base_npcs' => array_values($baseIds),
            'npcs' => array_values($npcIds),
            'map_transitions' => $doorIds,
        ];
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
