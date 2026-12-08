<?php

namespace Tests\Unit;

use App\Services\QuestWalkthrough\QuestWalkthroughDurationEstimator;
use PHPUnit\Framework\TestCase;

class QuestWalkthroughDurationEstimatorTest extends TestCase
{
    public function test_it_counts_each_reading_turn_wait_and_walk_between_npcs_once(): void
    {
        $result = (new QuestWalkthroughDurationEstimator(['walking_distance_multiplier' => 1]))->estimate([
            $this->dialog(1, 0, 0, [['type' => 'choose'], ['type' => 'condition'], ['type' => 'choose']]),
            ['type' => 'wait', 'seconds' => 120],
            $this->dialog(1, 80, 0, [['type' => 'choose']]),
        ], true);
        $this->assertSame(145, $result['total_seconds']);
        $this->assertSame(10, $result['travel_seconds']);
        $this->assertSame(15, $result['dialog_seconds']);
        $this->assertSame(120, $result['wait_seconds']);
        $this->assertSame(0, $result['fallback_journeys']);
    }

    public function test_it_uses_configurable_fallback_and_teleports_update_the_start_of_the_next_walk(): void
    {
        $result = (new QuestWalkthroughDurationEstimator(['cross_map_travel_seconds' => 90, 'walking_distance_multiplier' => 1]))->estimate([
            $this->dialog(1, 0, 0),
            $this->dialog(2, 0, 0, [['type' => 'teleport', 'map_id' => 3, 'x' => 0, 'y' => 0]]),
            $this->dialog(3, 80, 0),
        ], true);
        $this->assertSame(100, $result['travel_seconds']);
        $this->assertSame(1, $result['fallback_journeys']);
    }

    public function test_it_counts_required_kills_dialog_fights_and_movement_between_monsters(): void
    {
        $result = (new QuestWalkthroughDurationEstimator(['walking_distance_multiplier' => 1]))->estimate([
            $this->dialog(1, 0, 0, [['type' => 'option_action', 'action' => 'BATTLE']]),
            ['type' => 'kill', 'targets' => [
                ['quantity' => 3, 'npcs' => [['locations' => [['map_id' => 1, 'x' => 80, 'y' => 0]]]]],
            ]],
        ], true);
        $this->assertSame(4, $result['monster_kills']);
        $this->assertSame(16, $result['combat_seconds']);
        $this->assertSame(12, $result['travel_seconds']);
        $this->assertSame(28, $result['total_seconds']);
    }

    public function test_it_marks_missing_locations_partial_routes_and_unknown_next_day_waits(): void
    {
        $result = (new QuestWalkthroughDurationEstimator)->estimate([
            $this->dialog(1, 0, 0),
            ['type' => 'dialog', 'npcs' => [], 'timeline' => []],
            $this->dialog(2, 1, 1),
            ['type' => 'next_day'],
        ], false);
        $this->assertSame(240, $result['travel_seconds']);
        $this->assertSame(1, $result['missing_locations']);
        $this->assertSame(1, $result['next_day_waits']);
        $this->assertTrue($result['partial']);
        $this->assertSame(0, $result['wait_seconds']);
    }

    public function test_it_handles_invalid_speed_empty_routes_and_multiple_npc_locations(): void
    {
        $estimator = new QuestWalkthroughDurationEstimator(['tiles_per_second' => 0, 'monster_fight_seconds' => -4, 'walking_distance_multiplier' => 1]);
        $this->assertSame(0, $estimator->estimate([], false)['total_seconds']);
        $destination = $this->dialog(2, 0, 0);
        $destination['npcs'][0]['locations'][] = ['map_id' => 1, 'x' => 80, 'y' => 0];
        $result = $estimator->estimate([$this->dialog(1, 0, 0), $destination], true);
        $this->assertSame(10, $result['travel_seconds']);
        $this->assertSame(8.0, $result['assumptions']['tiles_per_second']);
        $this->assertSame(4.0, $result['assumptions']['monster_fight_seconds']);
    }

    private function dialog(int $map, int $x, int $y, array $timeline = []): array
    {
        return ['type' => 'dialog', 'npcs' => [['locations' => [['map_id' => $map, 'x' => $x, 'y' => $y]]]], 'timeline' => $timeline];
    }
}
