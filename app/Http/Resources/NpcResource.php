<?php

namespace App\Http\Resources;

use App\Facades\AssetUrl;
use App\Models\Npc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read Npc $resource
 */
class NpcResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,

            'base_npc_id' => $this->resource->base_npc_id,
            'name' => $this->resource->base->name,
            'src' => AssetUrl::npc($this->resource->base->src),
            'lvl' => $this->resource->base->lvl,
            'category' => $this->resource->base->category,
            'rank' => $this->resource->base->rank,
            'is_aggressive' => $this->resource->base->is_aggressive,
            'type' => $this->resource->base->type,
            'draw_offset_x' => $this->resource->base->draw_offset_x ?? 0,
            'draw_offset_y' => $this->resource->base->draw_offset_y ?? 0,
            'group_id' => $this->resource->group_id,
            'in_group' => $this->resource->group_id > 0,
            'enabled' => $this->resource->enabled,
            'auto_start_dialog' => $this->resource->auto_start_dialog,
            'auto_start_dialog_range' => $this->resource->auto_start_dialog_range,
            'tags' => $this->whenLoaded('tags', fn () => $this->resource->tags->map(fn ($assignment) => $assignment->tag->value)->values()),

            $this->mergeWhen($this->resource->pivot?->x !== null && $this->resource->pivot?->y !== null, fn () => [
                'location' => [
                    'id' => $this->resource->pivot->id,
                    'map_id' => $this->resource->pivot->map_id,
                    'x' => $this->resource->pivot->x,
                    'y' => $this->resource->pivot->y,
                ],
            ]),

            'locations' => $this->whenLoaded('locations', fn () => NpcLocationResource::collection($this->resource->locations)),

            'dialog' => $this->whenLoaded('dialog', fn () => DialogResource::make($this->resource->dialog)),
        ];
    }
}
