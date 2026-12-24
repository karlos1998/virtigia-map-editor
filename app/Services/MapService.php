<?php

namespace App\Services;

use App\Enums\MapGroup;
use App\Facades\AssetUrl;
use App\Http\Resources\DoorResource;
use App\Http\Resources\MapResource;
use App\Models\Door;
use App\Models\Map;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Karlos3098\LaravelPrimevueTableService\Services\BaseService;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableDropdownColumn;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableTextColumn;
use Karlos3098\LaravelPrimevueTableService\Services\TableService;
use League\Flysystem\FilesystemException;

final class MapService extends BaseService
{
    public const MODERN_BATTLEGROUND_DIRECTORY = 'img/battlegrounds/modern';

    public const MODERN_BATTLEGROUND_FILENAME_PATTERN = '/\Am[1-9][0-9]*\.jpg\z/';

    public function __construct(
        private readonly Map $mapModel,
        private readonly AssetService $assetService,
        private readonly MapImageOptimizer $mapImageOptimizer,
        private readonly RespawnPointService $respawnPointService,
        private readonly ThumbnailService $thumbnailService,
    ) {}

    /**
     * Get dialog nodes that teleport to the specified map
     */
    public function getDialogNodesTeleportingToMap(Map $map): Collection
    {
        return \App\Models\DialogNode::with('dialog')
            ->where('type', 'teleportation')
            ->whereRaw('JSON_EXTRACT(action_data, "$.teleportation.mapId") = ?', [$map->id])
            ->get();
    }

    /**
     * Get base items that teleport to the specified map
     */
    public function getItemsTeleportingToMap(Map $map): Collection
    {
        return \App\Models\BaseItem::whereRaw('JSON_EXTRACT(attributes, "$.teleportTo[0]") = ?', [$map->id])
            ->get();
    }

    /**
     * @param  array{missing_battleground?: bool, is_city?: bool|null, map_group?: string|null, parent_map_id?: int|null}  $filters
     *
     * @throws \Exception
     */
    public function getAll(array $filters = []): \Illuminate\Http\Resources\Json\AnonymousResourceCollection
    {
        $mapsQuery = $this->mapModel->newQuery()->with(['parentMap:id,name', 'respawnPoint']);

        $this->applyFilters($mapsQuery, $filters);

        return $this->fetchData(
            MapResource::class,
            $mapsQuery,
            new TableService(
                columns: [
                    'id' => new TableTextColumn(
                        placeholder: 'Wpisz szukane id',
                        sortable: true,
                    ),
                    'path' => new TableTextColumn(
                        placeholder: 'Nazwa grafiki',
                        sortable: true,
                        queryPaths: ['src'],
                        sortPath: 'src',
                    ),
                    'respawn_point' => new TableDropdownColumn(
                        placeholder: 'Punkt odrodzenia',
                        options: $this->respawnPointService->getRespawnPointsSelectOptions(),
                        sortable: true,
                        sortPath: 'respawn_point_id',
                    ),
                ],
                globalFilterColumns: ['name', 'src']
            )
        );
    }

    /**
     * @param  array{missing_battleground?: bool, is_city?: bool|null, map_group?: string|null, parent_map_id?: int|null}  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (isset($filters['parent_map_id'])) {
            if ($filters['parent_map_id'] === -1) {
                $query->whereNull('parent_map_id');
            } else {
                $query->where('parent_map_id', $filters['parent_map_id']);
            }
        }

        if (isset($filters['map_group'])) {
            $query->where('map_group', $filters['map_group']);
        }

        if (isset($filters['is_city'])) {
            $query->where('is_city', $filters['is_city']);
        }

        if (($filters['missing_battleground'] ?? false) !== true) {
            return;
        }

        $query->where(function (Builder $query): void {
            $query
                ->whereNull('battleground')
                ->orWhere('battleground', '')
                ->orWhereNull('battleground2')
                ->orWhere('battleground2', '');
        });
    }

    public function search(string $search = ''): Collection
    {
        return $this->mapModel->where('name', 'like', '%'.$search.'%')->limit(10)->get();
    }

    /**
     * @throws ValidationException
     */
    public function store(string $imgBase64, string $fileName, string $name, ?string $world = null): Map
    {
        $world ??= (string) session('world');
        $imageData = $this->assetService->storeFromBase64('img/locations/'.$world.'/', $imgBase64, $fileName);

        return $this->createMap($imageData['width'], $imageData['height'], $fileName, $name, $world);
    }

    /**
     * @throws ValidationException
     */
    public function storeUploaded(UploadedFile $image, string $fileName, string $name, ?string $world = null): Map
    {
        $world ??= (string) session('world');
        $optimizedImage = $this->mapImageOptimizer->optimize($image);
        $this->assetService->store('img/locations/'.$world.'/', $optimizedImage['contents'], $fileName);

        return $this->createMap($optimizedImage['width'], $optimizedImage['height'], $fileName, $name, $world);
    }

    private function createMap(int $pixelWidth, int $pixelHeight, string $fileName, string $name, string $world): Map
    {
        $width = intdiv($pixelWidth, 32);
        $height = intdiv($pixelHeight, 32);

        $map = $this->mapModel->create([
            'name' => $name,
            'src' => $world."/$fileName",
            'x' => $width,
            'y' => $height,
            'col' => str_repeat('0', $width * $height),
            'battleground' => 'farmvillage01.jpg',
            'water' => '',
            'pvp' => 0,
        ]);

        $this->thumbnailService->generateThumbnail($map);

        return $map;
    }

    public function updateCol(Map $map, string $col)
    {
        $map->update(['col' => $col]);
    }

    public function clearCollisions(Map $map)
    {
        $map->update(['col' => str_repeat('0', $map->x * $map->y)]);
    }

    public function updateName(Map $map, string $name)
    {
        $map->update(['name' => $name]);
    }

    public function updatePvp(Map $map, int $pvp)
    {
        $map->update(['pvp' => $pvp]);
    }

    public function updateMapGroup(Map $map, MapGroup $mapGroup): void
    {
        $map->update(['map_group' => $mapGroup]);
    }

    public function updateRespawnPoint(Map $map, int $respawnPointId)
    {
        $map->respawnPoint()->associate($respawnPointId);
        $map->save();
    }

    public function updateBattleground(Map $map, string $battleground)
    {
        $map->update(['battleground' => $battleground]);
    }

    public function updateBattleground2(Map $map, ?string $battleground2): void
    {
        $map->update(['battleground2' => $battleground2]);
    }

    /** @return list<array{file: string, src: string}> */
    public function modernBattlegroundOptions(): array
    {
        try {
            $files = Storage::disk('s3')->files(self::MODERN_BATTLEGROUND_DIRECTORY);
        } catch (FilesystemException $exception) {
            report($exception);

            return [];
        }

        natsort($files);
        $options = [];
        foreach ($files as $path) {
            $filename = basename($path);
            if (preg_match(self::MODERN_BATTLEGROUND_FILENAME_PATTERN, $filename)) {
                $options[] = ['file' => $filename, 'src' => AssetUrl::fromPath($path)];
            }
        }

        return $options;
    }

    /** @param array<string, array<string, bool|float|string>>|null $weatherSettings */
    public function updateWeatherSettings(Map $map, ?array $weatherSettings): void
    {
        $map->update(['weather_settings' => $weatherSettings]);
    }

    public function updateBattleground3(Map $map, string $battleground3): void
    {
        $map->update(['battleground3' => $battleground3]);
    }

    public function updateWater(Map $map, ?string $water)
    {
        $map->update(['water' => $water ?? '']);
    }

    /**
     * Update the map image
     *
     * @throws ValidationException
     * @throws \Exception
     */
    public function updateImage(Map $map, string $imgBase64, string $fileName): void
    {
        // Store the new image
        $imageData = $this->assetService->storeFromBase64('img/locations/'.session('world').'/', $imgBase64, $fileName);

        // Validate that the dimensions match the map's dimensions
        $width = $imageData['width'] / 32;
        $height = $imageData['height'] / 32;

        if ($width != $map->x || $height != $map->y) {
            throw ValidationException::withMessages([
                'img' => 'The image dimensions do not match the map dimensions.',
            ]);
        }

        // Update the map's src
        $map->update([
            'src' => session('world')."/$fileName",
        ]);

        $this->thumbnailService->generateThumbnail($map);
    }

    public function replaceImageForWorld(Map $map, string $image, string $world, array &$uploadedAssets): void
    {
        $contents = base64_decode(substr($image, strpos($image, ',') + 1), true);
        $info = $contents === false ? false : @getimagesizefromstring($contents);
        if ($info === false || ! in_array($info['mime'], ['image/png', 'image/jpeg'], true)
            || $info[0] !== $map->x * 32 || $info[1] !== $map->y * 32) {
            throw ValidationException::withMessages(['image' => 'Grafika musi mieć dokładne wymiary mapy i format PNG albo JPEG.']);
        }

        $extension = $info['mime'] === 'image/png' ? 'png' : 'jpg';
        $name = 'mcp-image-'.\Illuminate\Support\Str::uuid().'.'.$extension;
        $src = $world.'/'.$name;
        $uploadedAssets[] = 'img/locations/'.$src;
        $this->assetService->store('img/locations/'.$world.'/', $contents, $name);
        $map->update(['src' => $src]);
        $oldThumbnail = $map->thumbnail_src;
        try {
            if (! $this->thumbnailService->generateThumbnail($map, $world)
                || ! Storage::disk('s3')->exists('img/locations/'.$map->thumbnail_src)) {
                throw new \RuntimeException('Nie udało się utworzyć miniatury mapy.');
            }
        } finally {
            if ($map->thumbnail_src && $map->thumbnail_src !== $oldThumbnail) {
                $uploadedAssets[] = 'img/locations/'.$map->thumbnail_src;
            }
        }
    }

    public function updateTeleportLocked(Map $map, bool $isTeleportLocked): void
    {
        $map->update(['is_teleport_locked' => $isTeleportLocked]);
    }

    public function updateGroupingLocked(Map $map, bool $isGroupingLocked): void
    {
        $map->update(['is_grouping_locked' => $isGroupingLocked]);
    }

    public function updateInternal(Map $map, bool $isInternal): void
    {
        $map->update(['is_internal' => $isInternal]);
    }

    /**
     * Remove the specified map from storage.
     */
    public function destroy(Map $map): void
    {

        if ($this->getItemsTeleportingToMap($map)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'message' => 'Nie możesz usunąć mapy, na którą prowadzą jakieś przedmioty teleportacyjne',
            ]);
        }

        if ($this->getDialogNodesTeleportingToMap($map)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'message' => 'Nie możesz usunąć mapy, na którą prowadzą dialogi teleportacyjne',
            ]);
        }

        $map->getConnection()->transaction(function () use ($map): void {
            $map->doorsLeadingToMap()->delete();
            $map->doors()->delete();
            $map->delete();
        });
    }

    /**
     * Create a copy of the specified map.
     */
    public function copy(Map $map): Map
    {
        // Create a new map with the same properties
        $newMap = $this->mapModel->create([
            'name' => $map->name.' (kopia)',
            'is_city' => $map->is_city,
            'src' => $map->src,
            'x' => $map->x,
            'y' => $map->y,
            'col' => $map->col,
            'battleground' => $map->battleground,
            'battleground2' => $map->battleground2,
            'battleground3' => $map->battleground3,
            'weather_settings' => $map->weather_settings,
            'water' => $map->water,
            'pvp' => $map->pvp,
            'map_group' => $map->map_group,
        ]);

        // Copy respawn point if exists
        if ($map->respawn_point_id) {
            $newMap->respawnPoint()->associate($map->respawn_point_id);
            $newMap->save();
        }

        // Generate thumbnail for the copied map
        $this->thumbnailService->generateThumbnail($newMap);

        return $newMap;
    }

    /**
     * Get all maps connected to the starting map (ID 1) through doors at the edges.
     * This mirrors the Java logic: traverse maps by edge doors and collect unique maps and doors.
     *
     * @return array{maps: \Illuminate\Http\Resources\Json\AnonymousResourceCollection, doors: \Illuminate\Http\Resources\Json\AnonymousResourceCollection}
     */
    public function getAllConnectedMaps(): array
    {
        $processedMapIds = [];
        $mapIdsToProcess = [1]; // start from map ID 1 (development use)

        $collectedMaps = [];
        $collectedDoors = collect();

        while (! empty($mapIdsToProcess)) {
            $currentMapId = array_shift($mapIdsToProcess);

            if (in_array($currentMapId, $processedMapIds, true)) {
                continue;
            }

            $processedMapIds[] = $currentMapId;

            $map = $this->mapModel->find($currentMapId);
            if (! $map) {
                continue;
            }

            $collectedMaps[] = $map;

            // Find doors located on the edges of the current map
            $edgeDoors = Door::with(['targetMap', 'requiredBaseItem'])
                ->where('map_id', $map->id)
                ->where(function ($q) use ($map) {
                    $q->where('x', 0)
                        ->orWhere('x', $map->x - 1)
                        ->orWhere('y', 0)
                        ->orWhere('y', $map->y - 1);
                })
                ->get();

            $skip = [];
            foreach ($edgeDoors as $door) {
                if (in_array($door->go_map_id, $skip, true)) {
                    continue;
                }

                $skip[] = $door->go_map_id;
                $collectedDoors->push($door);

                if ($door->go_map_id) {
                    $mapIdsToProcess[] = $door->go_map_id;
                }
            }
        }

        return [
            'maps' => MapResource::collection(collect($collectedMaps)),
            'doors' => DoorResource::collection($collectedDoors->unique('id')->values()),
        ];
    }
}
