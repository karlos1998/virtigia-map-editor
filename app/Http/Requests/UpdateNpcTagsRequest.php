<?php

namespace App\Http\Requests;

use App\Enums\NpcTag;
use Illuminate\Validation\Rule;

class UpdateNpcTagsRequest extends CurrentWorldRequest
{
    public function rules(): array
    {
        return [
            'tags' => ['present', 'array', 'max:8'],
            'tags.*' => ['required', 'string', 'distinct', Rule::enum(NpcTag::class)],
        ];
    }

    /** @return list<string> */
    public function tags(): array
    {
        return $this->validated('tags');
    }
}
