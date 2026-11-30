<?php

namespace App\Models;

use App\Enums\NpcTag;

class NpcTagAssignment extends DynamicModel
{
    protected $table = 'npc_tags';

    public $timestamps = false;

    protected $fillable = ['tag'];

    protected $casts = ['tag' => NpcTag::class];
}
