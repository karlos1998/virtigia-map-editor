<?php

namespace App\Http\Resources;

use App\Enums\MinigameOutcome;
use App\Models\Map;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DialogNodeResource extends JsonResource
{
    /**
     * Static property to hold preloaded maps
     */
    public static $maps = [];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'type' => $this->resource->type,
            'position' => $this->resource->position,
            $this->mergeWhen($this->resource->type == 'special', fn () => [
                'data' => [
                    'dialog_id' => $this->resource->source_dialog_id,
                    'label' => 'Nazwa Npc',
                    'content' => $this->resource->content,
                    'options' => DialogNodeOptionResource::collection($this->resource->options),
                    'action_data' => $this->resource->action_data,
                    'additional_actions' => $this->resource->additional_actions,
                ],
            ]),
            $this->mergeWhen($this->resource->type == 'profession', fn () => [
                'data' => [
                    'dialog_id' => $this->resource->source_dialog_id,
                    'options' => DialogNodeOptionResource::collection($this->resource->options),
                ],
            ]),

            $this->mergeWhen($this->resource->type == 'shop', fn () => [
                'data' => [
                    'dialog_id' => $this->resource->source_dialog_id,
                    'shop' => $this->when($this->resource->shop()->exists(), fn () => [
                        'id' => $this->resource->shop->id,
                        'name' => $this->resource->shop->name,
                        'items_count' => $this->resource->shop->items()->count(),
                    ]),
                ],
            ]),

            $this->mergeWhen($this->resource->type == 'hotel', fn () => [
                'data' => [
                    'dialog_id' => $this->resource->source_dialog_id,
                    'hotel' => $this->when($this->resource->hotel()->exists(), fn () => [
                        'id' => $this->resource->hotel->id,
                        'name' => $this->resource->hotel->name,
                        'rooms_count' => $this->resource->hotel->rooms()->count(),
                    ]),
                ],
            ]),

            $this->mergeWhen($this->resource->type == 'teleportation', function () {
                $teleportation = $this->resource->action_data['teleportation'] ?? null;

                if ($teleportation && isset($teleportation['mapId'])) {
                    // Use preloaded maps if available, otherwise fall back to Map::find
                    if (isset(self::$maps[$teleportation['mapId']])) {
                        $teleportation['mapName'] = self::$maps[$teleportation['mapId']]->name;
                    } else {
                        $teleportation['mapName'] = Map::find($teleportation['mapId'])?->name;
                    }
                }

                return [
                    'data' => [
                        'dialog_id' => $this->resource->source_dialog_id,
                        'action_data' => [
                            'teleportation' => $teleportation,
                        ],
                    ],
                ];
            }),

            $this->mergeWhen($this->resource->type == 'start', function () {
                return [
                    'data' => [
                        'dialog_id' => $this->resource->source_dialog_id,
                        'edges' => $this->resource->getEdges()->map(function ($edge) {
                            return [
                                'edge_id' => $edge->id,
                                'source_handle' => $edge->source_handle,
                                'node' => $this->when($edge->targetNode, function () use ($edge) {
                                    return [
                                        'id' => $edge->targetNode->id,
                                        'type' => $edge->targetNode->type,
                                        'content' => $edge->targetNode->content,
                                    ];
                                }),
                                'rules' => $edge->rules,
                            ];
                        }),
                    ],
                ];
            }),

            $this->mergeWhen($this->resource->type == 'randomizer', function () {
                return [
                    'dragHandle' => '.node-drag-handle',
                    'data' => [
                        'dialog_id' => $this->resource->source_dialog_id,
                        'edges' => $this->resource->getEdges()->map(function ($edge) {
                            return [
                                'edge_id' => $edge->id,
                                'source_handle' => $edge->source_handle,
                                'node' => $this->when($edge->targetNode, function () use ($edge) {
                                    return [
                                        'id' => $edge->targetNode->id,
                                        'type' => $edge->targetNode->type,
                                        'content' => $edge->targetNode->content,
                                    ];
                                }),
                                'rules' => $edge->rules,
                            ];
                        }),
                    ],
                ];
            }),

            $this->mergeWhen($this->resource->type == 'minigame', function () {
                return [
                    'dragHandle' => '.node-drag-handle',
                    'data' => [
                        'dialog_id' => $this->resource->source_dialog_id,
                        'outcome_handles' => [
                            'success' => MinigameOutcome::SUCCESS->value,
                            'failure' => MinigameOutcome::FAILURE->value,
                        ],
                        'action_data' => [
                            'minigame' => $this->resource->action_data['minigame'] ?? [
                                'type' => 'pipes',
                                'difficulty' => 1,
                            ],
                        ],
                        'edges' => $this->resource->getEdges()->map(function ($edge) {
                            return [
                                'edge_id' => $edge->id,
                                'source_handle' => $edge->source_handle,
                                'node' => $this->when($edge->targetNode, function () use ($edge) {
                                    return [
                                        'id' => $edge->targetNode->id,
                                        'type' => $edge->targetNode->type,
                                        'content' => $edge->targetNode->content,
                                    ];
                                }),
                                'rules' => $edge->rules,
                            ];
                        }),
                    ],
                ];
            }),
        ];
    }
}
