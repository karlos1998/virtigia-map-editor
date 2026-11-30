<?php

return [
    'max_depth' => (int) env('MAP_PARENT_MAX_DEPTH', 5),
    'chunk_size' => (int) env('MAP_PARENT_CHUNK_SIZE', 200),
];
