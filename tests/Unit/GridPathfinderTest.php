<?php

namespace Tests\Unit;

use App\Services\GridPathfinder;
use PHPUnit\Framework\TestCase;

class GridPathfinderTest extends TestCase
{
    /**
     * A basic unit test example.
     */
    public function test_it_uses_four_direction_steps_and_reports_partial_routes_as_blocked(): void
    {
        $paths = new GridPathfinder;
        $map = ['width' => 5, 'height' => 3, 'collision' => '00000'.'00100'.'00000'];
        $result = $paths->find($map, ['x' => 0, 'y' => 1], ['x' => 4, 'y' => 1]);
        $this->assertSame('reachable', $result['status']);
        foreach (array_chunk($result['path'], 2) as $pair) {
            if (count($pair) === 2) {
                $this->assertSame(1, abs($pair[0]['x'] - $pair[1]['x']) + abs($pair[0]['y'] - $pair[1]['y']));
            }
        }
        $result = $paths->find(['width' => 5, 'height' => 1, 'collision' => '00000'], ['x' => 0, 'y' => 0], ['x' => 4, 'y' => 0], [2 => true]);
        $this->assertSame('blocked', $result['status']);
        $this->assertSame([], $result['path']);
        $this->assertSame(['x' => 1, 'y' => 0], $result['closest']);
    }

    public function test_unknown_collisions_and_invalid_starts_are_not_assumed_walkable(): void
    {
        $paths = new GridPathfinder;
        $this->assertSame('unknown_geometry', $paths->find(['width' => 2, 'height' => 2, 'collision' => '00'], ['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1])['status']);
        $this->assertSame('invalid_start', $paths->find(['width' => 2, 'height' => 2, 'collision' => '1000'], ['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1])['status']);
        $this->assertSame('reachable', $paths->find(['width' => 2, 'height' => 2, 'collision' => '0011'], ['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1], [], 1)['status']);
    }
}
