<?php

namespace App\Http\Requests;

class UpdateMapParentRequest extends CurrentWorldRequest
{
    public function rules(): array
    {
        return ['parent_map_id' => ['present', 'nullable', 'integer', $this->existsOnCurrentWorld('world_minimap_nodes', 'map_id')]];
    }

    public function messages(): array
    {
        return ['parent_map_id.exists' => 'Wybierz mapę powierzchniową z minimapy świata.'];
    }
}
