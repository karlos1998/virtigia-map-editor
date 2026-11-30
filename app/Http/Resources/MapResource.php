<?php

namespace App\Http\Resources;

use App\Enums\MapGroup;
use App\Facades\AssetUrl;
use App\Models\Map;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read Map $resource
 */
class MapResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'parent_map_id' => $this->resource->parent_map_id,
            'parent_map' => $this->whenLoaded('parentMap', fn () => ['id' => $this->resource->parentMap->id, 'name' => $this->resource->parentMap->name]),
            'is_city' => (bool) $this->resource->is_city,
            'path' => $this->resource->src,
            'src' => AssetUrl::map($this->resource->src),
            'thumbnail_src' => $this->resource->thumbnail_src ? AssetUrl::map($this->resource->thumbnail_src) : AssetUrl::map($this->resource->src),
            'battleground' => $this->resource->battleground,
            'battleground2' => $this->resource->battleground2,
            'battleground3' => $this->resource->battleground3,
            'weather_settings' => $this->resource->weather_settings,
            'respawn_point' => RespawnPointResource::make($this->resource->respawnPoint),
            'is_teleport_locked' => $this->resource->is_teleport_locked,
            'is_grouping_locked' => $this->resource->is_grouping_locked,
            'is_internal' => (bool) $this->resource->is_internal,
            'map_group' => $this->resource->map_group?->value ?? MapGroup::NO_GROUP->value,
        ];
    }
}
