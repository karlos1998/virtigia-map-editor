<?php

namespace App\Services;

class GridPathfinder
{
    /** Four-neighbour BFS, like the client. A partial path is explicitly never a successful route. */
    public function find(array $map, array $start, array $goal, array $blocked = [], int $interactionRadius = 0): array
    {
        if ($goal['x'] < 0 || $goal['y'] < 0 || $goal['x'] >= ($map['width'] ?? 0) || $goal['y'] >= ($map['height'] ?? 0)) {
            return ['status' => 'invalid_goal', 'path' => [], 'closest' => null];
        }
        $flood = $this->flood($map, $start, $blocked);
        if ($flood['status'] !== 'ready') {
            return ['status' => $flood['status'], 'path' => [], 'closest' => null];
        }
        $best = null;
        $distance = PHP_INT_MAX;
        foreach ($flood['tiles'] as $index => $parent) {
            $point = ['x' => $index % $map['width'], 'y' => intdiv($index, $map['width'])];
            $delta = max(abs($point['x'] - $goal['x']), abs($point['y'] - $goal['y']));
            if ($delta < $distance) {
                $best = $point;
                $distance = $delta;
            }
            if ($delta <= $interactionRadius) {
                return ['status' => 'reachable', 'path' => $this->path($flood, $point, $map['width']), 'closest' => $point];
            }
        }

        return ['status' => 'blocked', 'path' => [], 'closest' => $best];
    }

    /** @return array{status: string, tiles: array<int, ?int>, start?: int} */
    public function flood(array $map, array $start, array $blocked = []): array
    {
        $width = (int) ($map['width'] ?? 0);
        $height = (int) ($map['height'] ?? 0);
        $collision = $map['collision'] ?? null;
        if ($width < 1 || $height < 1 || $width * $height > 1048576 || ! is_string($collision) || strlen($collision) !== $width * $height || strspn($collision, '01') !== strlen($collision)) {
            return ['status' => 'unknown_geometry', 'tiles' => []];
        }
        $origin = $start['y'] * $width + $start['x'];
        if ($start['x'] < 0 || $start['y'] < 0 || $start['x'] >= $width || $start['y'] >= $height || $collision[$origin] !== '0' || isset($blocked[$origin])) {
            return ['status' => 'invalid_start', 'tiles' => []];
        }
        $parents = [$origin => null];
        $queue = [$origin];
        for ($head = 0; $head < count($queue); $head++) {
            $current = $queue[$head];
            $x = $current % $width;
            $y = intdiv($current, $width);
            foreach ([[0, -1], [1, 0], [0, 1], [-1, 0]] as [$dx,$dy]) {
                $a = $x + $dx;
                $b = $y + $dy;
                $next = $b * $width + $a;
                if ($a >= 0 && $b >= 0 && $a < $width && $b < $height && ! array_key_exists($next, $parents) && ! isset($blocked[$next]) && $collision[$next] === '0') {
                    $parents[$next] = $current;
                    $queue[] = $next;
                }
            }
        }

        return ['status' => 'ready', 'tiles' => $parents, 'start' => $origin];
    }

    public function path(array $flood, array $goal, int $width): array
    {
        $index = $goal['y'] * $width + $goal['x'];
        if (! array_key_exists($index, $flood['tiles'])) {
            return [];
        }
        $path = [];
        while ($index !== null) {
            $path[] = ['x' => $index % $width, 'y' => intdiv($index, $width)];
            $index = $flood['tiles'][$index];
        }

        return array_reverse($path);
    }
}
