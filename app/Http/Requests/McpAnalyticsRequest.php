<?php

namespace App\Http\Requests;

class McpAnalyticsRequest extends DashboardRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'tool' => ['nullable', 'string', 'max:128'],
        ];
    }

    public function userId(): ?int
    {
        return isset($this->validated()['user_id']) ? (int) $this->validated()['user_id'] : null;
    }

    public function tool(): ?string
    {
        return $this->validated()['tool'] ?? null;
    }
}
