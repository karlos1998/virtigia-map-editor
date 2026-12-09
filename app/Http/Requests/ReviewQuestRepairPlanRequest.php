<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReviewQuestRepairPlanRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'selected' => ['sometimes', 'array', 'min:1', 'max:20'],
            'selected.*' => ['required', 'string', 'distinct', 'max:80'],
            'accept_uncertainty' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:5000'],
            'apply_confirmed' => [$this->routeIs('quest-repairs.apply') ? 'required' : 'sometimes', 'boolean', \Illuminate\Validation\Rule::when($this->routeIs('quest-repairs.apply'), ['accepted'])],
        ];
    }
}
