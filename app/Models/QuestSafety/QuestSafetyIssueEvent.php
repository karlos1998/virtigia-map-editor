<?php

namespace App\Models\QuestSafety;

use Illuminate\Database\Eloquent\Model;

class QuestSafetyIssueEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime:Y-m-d H:i:s'];
    }
}
