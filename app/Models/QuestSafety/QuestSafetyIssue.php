<?php

namespace App\Models\QuestSafety;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QuestSafetyIssue extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'is_present' => 'boolean', 'first_seen_at' => 'datetime:Y-m-d H:i:s', 'last_seen_at' => 'datetime:Y-m-d H:i:s', 'resolved_at' => 'datetime:Y-m-d H:i:s'];
    }

    public function events(): HasMany
    {
        return $this->hasMany(QuestSafetyIssueEvent::class, 'issue_id');
    }
}
