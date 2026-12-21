<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class NightwatchTest extends TestCase
{
    public function test_nightwatch_is_registered_without_sending_test_data(): void
    {
        $commands = Artisan::all();

        $this->assertArrayHasKey('nightwatch:agent', $commands);
        $this->assertArrayHasKey('nightwatch:status', $commands);
        $this->assertFalse(config('nightwatch.enabled'));
        $this->assertFalse(config('nightwatch.capture_request_payload'));
    }
}
