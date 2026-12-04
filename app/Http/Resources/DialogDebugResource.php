<?php

namespace App\Http\Resources;

use App\Models\DialogEdge;
use App\Models\DialogNode;
use App\Models\DialogNodeOption;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DialogDebugResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...$this->resource->getRawOriginal(),
            'nodes' => $this->resource->nodes->map(fn (DialogNode $node): array => [
                ...$this->rawAttributes($node, ['position', 'action_data', 'additional_actions']),
                'options' => $node->options->map(fn (DialogNodeOption $option): array => $this->rawAttributes($option, ['rules', 'additional_actions']))->values()->all(),
            ])->values()->all(),
            'edges' => $this->resource->edges->map(fn (DialogEdge $edge): array => $this->rawAttributes($edge, ['rules']))->values()->all(),
        ];
    }

    /**
     * @param  list<string>  $jsonFields
     * @return array<string, mixed>
     */
    private function rawAttributes(Model $model, array $jsonFields): array
    {
        $attributes = $model->getRawOriginal();

        foreach ($jsonFields as $field) {
            $value = $attributes[$field] ?? null;
            if (is_string($value) && json_validate($value)) {
                $attributes[$field] = json_decode($value);
            }
        }

        return $attributes;
    }
}
