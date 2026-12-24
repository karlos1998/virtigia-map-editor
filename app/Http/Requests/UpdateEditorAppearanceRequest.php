<?php

namespace App\Http\Requests;

use App\Enums\EditorAppearance;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEditorAppearanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'appearance' => ['required', Rule::enum(EditorAppearance::class)],
        ];
    }

    public function appearance(): EditorAppearance
    {
        return EditorAppearance::from($this->validated('appearance'));
    }
}
