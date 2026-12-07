<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class McpToolCall extends Model
{
    /** @use HasFactory<\Database\Factories\McpToolCallFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'world', 'tool', 'category', 'succeeded', 'duration_ms', 'argument_bytes', 'input_fields', 'operation_count', 'targets', 'change_set_id'];

    protected function casts(): array
    {
        return ['succeeded' => 'boolean', 'duration_ms' => 'integer', 'argument_bytes' => 'integer', 'input_fields' => 'integer', 'operation_count' => 'integer', 'targets' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
