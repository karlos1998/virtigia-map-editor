<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class QuestSafetyIssueRequest extends FormRequest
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
            'quest_id' => ['nullable', 'integer', 'min:1'],
            'dialog_id' => ['nullable', 'integer', 'min:1'],
            'issue_id' => ['nullable', 'integer', 'min:1'],
            'code' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', \Illuminate\Validation\Rule::in(['new', 'confirmed', 'intentional', 'false_positive', 'resolved', 'all'])],
            'certainty' => ['nullable', \Illuminate\Validation\Rule::in(['confirmed_in_model', 'suspected'])],
        ];
    }
}
