<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QuestRepairPlan extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['revision' => 1, 'status' => 'draft'];

    protected function casts(): array
    {
        return ['groups' => 'array', 'selected' => 'array', 'simulation' => 'array', 'approved_at' => 'datetime', 'revision' => 'integer', 'analyzer_version' => 'integer'];
    }

    public function events(): HasMany
    {
        return $this->hasMany(QuestRepairPlanEvent::class, 'plan_id');
    }

    /** @param array<string, mixed> $payload */
    public function recordEvent(string $event, ?int $userId, array $payload = []): QuestRepairPlanEvent
    {
        return $this->events()->create(['revision' => $this->revision, 'user_id' => $userId, 'event' => $event, 'payload' => $payload]);
    }
}
