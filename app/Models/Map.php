<?php

namespace App\Models;

use App\Enums\MapGroup;
use App\Enums\PvpType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Map extends DynamicModel
{
    protected $fillable = [
        'is_city',
        'parent_map_id',
        'name',
        'src',
        'x',
        'y',
        'col',
        'battleground',
        'battleground2',
        'battleground3',
        'water',
        'pvp',
        'is_teleport_locked',
        'is_grouping_locked',
        'is_internal',
        'map_group',
        'weather_settings',
    ];

    protected $attributes = ['is_city' => false];

    protected $casts = [
        'is_city' => 'boolean',
        'parent_map_id' => 'integer',
        'weather_settings' => 'array',
        'pvp' => PvpType::class,
        'is_teleport_locked' => 'boolean',
        'is_grouping_locked' => 'boolean',
        'is_internal' => 'boolean',
        'map_group' => MapGroup::class,
    ];

    public function parentMap(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_map_id');
    }

    public function npcs()
    {
        return $this->belongsToMany(Npc::class, NpcLocation::class)->withPivot(['id', 'x', 'y']);
    }

    public function doors()
    {
        return $this->hasMany(Door::class);
    }

    public function respawnPoint()
    {
        return $this->belongsTo(RespawnPoint::class);
    }

    public function doorsLeadingToMap()
    {
        return $this->hasMany(Door::class, 'go_map_id')->with(['map', 'requiredBaseItem']);
    }

    public function renewableMapItems()
    {
        return $this->hasMany(RenewableMapItem::class, 'map_id');
    }

    public function trackCheckpoints(): HasMany
    {
        return $this->hasMany(MapTrackCheckpoint::class);
    }
}
