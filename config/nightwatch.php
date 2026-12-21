<?php

return [
    'enabled' => filled(env('NIGHTWATCH_TOKEN')) && env('NIGHTWATCH_ENABLED', true),
];
