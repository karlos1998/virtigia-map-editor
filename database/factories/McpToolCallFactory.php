<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\McpToolCall> */
class McpToolCallFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'world' => 'retro',
            'tool' => 'draft_change_set',
            'category' => 'changes',
            'succeeded' => true,
            'duration_ms' => 100,
            'argument_bytes' => 200,
            'input_fields' => 2,
            'operation_count' => 0,
            'targets' => [],
        ];
    }
}
