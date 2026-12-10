<?php

namespace App\Services;

use BackedEnum;

class NpcTileBlocking
{
    public const DECORATIVE_LAYER_TYPE = 4;

    /**
     * The client blocks the occupied tile of every BaseNPC except a decorative layer (type 4), including living mobs.
     */
    public static function blocksTile(mixed $type): bool
    {
        return (int) ($type ?? 0) !== self::DECORATIVE_LAYER_TYPE;
    }

    /**
     * Permanent route blockers used by the quest audit: mobs can be killed, so only non-layer NPCs wall off a route.
     */
    public static function blocksRoute(mixed $type, mixed $category): bool
    {
        if ($category instanceof BackedEnum) {
            $category = $category->value;
        }

        return self::blocksTile($type) && ($category ?? 'NPC') !== 'MOB';
    }

    public static function isMob(mixed $category): bool
    {
        if ($category instanceof BackedEnum) {
            $category = $category->value;
        }

        return $category === 'MOB';
    }
}
