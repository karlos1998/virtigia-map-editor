<?php

namespace App\Models\QuestSafety;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Single-row freshness marker stored in a world database. World models extend the plain Model on purpose:
 * DynamicModel would write an activity log entry for every audit write.
 */
class QuestSafetyState extends Model
{
    public const ROW_ID = 1;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'quest_safety_state';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_dirty' => 'boolean', 'analyzer_version' => 'integer', 'change_sequence' => 'integer', 'requested_at' => 'datetime:Y-m-d H:i:s'];
    }

    /** @return Builder<self> */
    public static function row(Connection $connection): Builder
    {
        return static::on($connection->getName())->whereKey(self::ROW_ID);
    }
}
