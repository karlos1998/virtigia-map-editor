<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LayoutDialogNodesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'sizes' => ['nullable', 'array'],
            'sizes.*.width' => ['required', 'integer', 'between:1,4000'],
            'sizes.*.height' => ['required', 'integer', 'between:1,20000'],
        ];
    }

    /**
     * Rzeczywiste rozmiary kart zmierzone w edytorze, według ID node'a.
     *
     * @return array<int, array{width: int, height: int}>
     */
    public function sizes(): array
    {
        return array_map(
            fn (array $size): array => ['width' => (int) $size['width'], 'height' => (int) $size['height']],
            $this->validated('sizes') ?? [],
        );
    }
}
