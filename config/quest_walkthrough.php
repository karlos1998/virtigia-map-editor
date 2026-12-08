<?php

return [
    'duration' => [
        'tiles_per_second' => 8,
        'dialog_turn_seconds' => 5,
        'monster_fight_seconds' => 4,
        // Approximate detours around obstacles; this is not collision-aware pathfinding.
        'walking_distance_multiplier' => 1.3,
        // Travel via a city when the route between maps is not known (one minute each way).
        'cross_map_travel_seconds' => 120,
        'unknown_location_travel_seconds' => 120,
        'tiles_between_monsters' => 8,
    ],
];
