<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuestRepairPlanEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'revision' => 'integer', 'created_at' => 'datetime:Y-m-d H:i:s'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(QuestRepairPlan::class, 'plan_id');
    }
}
