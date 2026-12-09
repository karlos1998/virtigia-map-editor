<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QuestRepairPlan extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['revision' => 1, 'status' => 'draft'];

    protected function casts(): array
    {
        return ['groups' => 'array', 'selected' => 'array', 'simulation' => 'array', 'approved_at' => 'datetime', 'revision' => 'integer', 'analyzer_version' => 'integer'];
    }
}
