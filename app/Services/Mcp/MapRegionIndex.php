<?php

namespace App\Services\Mcp;

use App\Services\GridPathfinder;

/**
 * Lazily flood-filled walkable regions of one map for one fixed set of blocked tiles.
 */
class MapRegionIndex
{
    /** @var array<int, int> */
    private array $tileRegions = [];

    /** @var array<int, array{status: string, tiles: array<int, ?int>, start?: int}> */
    private array $floods = [];

    /**
     * @param  array{width: int, height: int, collision: string}  $map
     * @param  array<int, mixed>  $blocked
     */
    public function __construct(
        private readonly GridPathfinder $paths,
        public readonly array $map,
        public readonly array $blocked,
    ) {}

    public function width(): int
    {
        return $this->map['width'];
    }

    public function inBounds(int $x, int $y): bool
    {
        return $x >= 0 && $y >= 0 && $x < $this->map['width'] && $y < $this->map['height'];
    }

    public function isWalkable(int $x, int $y): bool
    {
        return $this->inBounds($x, $y) && $this->map['collision'][$y * $this->map['width'] + $x] === '0';
    }

    public function isPassable(int $x, int $y): bool
    {
        return $this->isWalkable($x, $y) && ! isset($this->blocked[$y * $this->map['width'] + $x]);
    }

    public function region(int $x, int $y): ?int
    {
        if (! $this->isPassable($x, $y)) {
            return null;
        }
        $index = $y * $this->map['width'] + $x;
        if (isset($this->tileRegions[$index])) {
            return $this->tileRegions[$index];
        }
        $flood = $this->paths->flood($this->map, ['x' => $x, 'y' => $y], $this->blocked);
        if ($flood['status'] !== 'ready') {
            return null;
        }
        $this->floods[$index] = $flood;
        foreach ($flood['tiles'] as $tile => $_) {
            $this->tileRegions[$tile] = $index;
        }

        return $index;
    }

    /** @return array<int, ?int> */
    public function tiles(int $region): array
    {
        return $this->floods[$region]['tiles'] ?? [];
    }

    public function regionOfTile(int $index): ?int
    {
        return $this->tileRegions[$index] ?? null;
    }

    /**
     * A tile of the region within Chebyshev distance $radius of the point, preferring the point itself.
     *
     * @return array{x: int, y: int}|null
     */
    public function approach(int $region, int $x, int $y, int $radius): ?array
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        for ($dy = -$radius; $dy <= $radius; $dy++) {
            for ($dx = -$radius; $dx <= $radius; $dx++) {
                $a = $x + $dx;
                $b = $y + $dy;
                if (! $this->inBounds($a, $b) || ($this->tileRegions[$b * $this->map['width'] + $a] ?? null) !== $region) {
                    continue;
                }
                $distance = abs($dx) + abs($dy);
                if ($distance < $bestDistance) {
                    $best = ['x' => $a, 'y' => $b];
                    $bestDistance = $distance;
                }
            }
        }

        return $best;
    }
}
