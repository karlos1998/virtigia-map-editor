<?php

namespace App\Services\QuestWalkthrough;

class QuestWalkthroughDurationEstimator
{
    /** @param array<string, int|float> $settings */
    public function __construct(private readonly array $settings = []) {}

    /**
     * Estimates the generated route, starting at its first NPC (not the player's current position).
     * Unknown travel, respawns and random drops cannot be measured from a walkthrough alone.
     *
     * @return array<string, mixed>
     */
    public function estimate(array $sections, bool $finished): array
    {
        $travel = $dialog = $combat = $waiting = 0.0;
        $crossMap = $missing = $nextDay = $turns = $kills = 0;
        $position = null;
        $visited = false;
        $speed = $this->setting('tiles_per_second', 8, 0.01);
        $multiplier = $this->setting('walking_distance_multiplier', 1.3, 1);

        $visit = function (array $locations) use (&$position, &$visited, &$travel, &$crossMap, &$missing, $speed, $multiplier): void {
            $locations = array_values(array_filter($locations, fn (array $location): bool => isset($location['map_id'], $location['x'], $location['y'])));
            if ($locations === []) {
                $missing++;
                if ($visited) {
                    $travel += $this->setting('unknown_location_travel_seconds', 120);
                }
                $position = null;
                $visited = true;

                return;
            }
            $cost = function (array $location) use ($position, $speed, $multiplier): float {
                if ($position === null) {
                    return $this->setting('unknown_location_travel_seconds', 120);
                }
                if ($position['map_id'] !== $location['map_id']) {
                    return $this->setting('cross_map_travel_seconds', 120);
                }

                return (abs($position['x'] - $location['x']) + abs($position['y'] - $location['y'])) * $multiplier / $speed;
            };
            usort($locations, fn (array $a, array $b): int => $cost($a) <=> $cost($b));
            $destination = $locations[0];
            if ($visited) {
                $travel += $cost($destination);
                if ($position !== null && $position['map_id'] !== $destination['map_id']) {
                    $crossMap++;
                }
            }
            $position = $destination;
            $visited = true;
        };

        foreach ($sections as $section) {
            if ($section['type'] === 'dialog') {
                $locations = [];
                foreach ($section['npcs'] ?? [] as $npc) {
                    array_push($locations, ...($npc['locations'] ?? []));
                }
                $visit($locations);
                foreach ($section['timeline'] ?? [] as $entry) {
                    if ($entry['type'] === 'choose') {
                        $turns++;
                    }
                    if ($entry['type'] === 'option_action' && in_array($entry['action'] ?? null, ['BATTLE', 'KILL_AND_LOOT'], true)) {
                        $kills++;
                    }
                    if ($entry['type'] === 'teleport') {
                        $position = isset($entry['map_id'], $entry['x'], $entry['y']) ? $entry : null;
                    }
                }
            } elseif ($section['type'] === 'kill') {
                foreach ($section['targets'] ?? [] as $target) {
                    $quantity = max(0, (int) $target['quantity']);
                    if ($quantity === 0) {
                        continue;
                    }
                    $locations = [];
                    foreach ($target['npcs'] ?? [] as $npc) {
                        array_push($locations, ...($npc['locations'] ?? []));
                    }
                    $visit($locations);
                    $kills += $quantity;
                    $travel += max(0, $quantity - 1) * $this->setting('tiles_between_monsters', 8) * $multiplier / $speed;
                }
            } elseif ($section['type'] === 'wait') {
                $waiting += max(0, (int) $section['seconds']);
            } elseif ($section['type'] === 'next_day') {
                $nextDay++;
            }
        }

        $dialog = $turns * $this->setting('dialog_turn_seconds', 5);
        $combat = $kills * $this->setting('monster_fight_seconds', 4);
        $parts = array_map(fn (float $seconds): int => (int) ceil($seconds), [
            'travel_seconds' => $travel, 'dialog_seconds' => $dialog,
            'combat_seconds' => $combat, 'wait_seconds' => $waiting,
        ]);

        return [
            'total_seconds' => array_sum($parts),
            ...$parts,
            'dialog_turns' => $turns,
            'monster_kills' => $kills,
            'fallback_journeys' => $crossMap,
            'missing_locations' => $missing,
            'next_day_waits' => $nextDay,
            'partial' => ! $finished,
            'assumptions' => [
                'tiles_per_second' => $speed,
                'dialog_turn_seconds' => $this->setting('dialog_turn_seconds', 5),
                'monster_fight_seconds' => $this->setting('monster_fight_seconds', 4),
                'cross_map_travel_seconds' => $this->setting('cross_map_travel_seconds', 120),
            ],
        ];
    }

    private function setting(string $key, float $default, float $minimum = 0): float
    {
        $value = $this->settings[$key] ?? $default;

        return is_numeric($value) && is_finite((float) $value) && (float) $value >= $minimum ? (float) $value : $default;
    }
}
