<?php

namespace App\Services;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Arr;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\Watcher;

class TelescopeFailedJobWatcher extends Watcher
{
    public function register(mixed $app): void
    {
        $app['events']->listen(JobFailed::class, [$this, 'recordFailedJob']);
    }

    /** Record failures independently: rejected pending entries cannot receive Telescope updates. */
    public function recordFailedJob(JobFailed $event): void
    {
        if (! Telescope::isRecording()) {
            return;
        }
        $payload = $event->job->payload();
        Telescope::recordJob(IncomingEntry::make([
            'status' => 'failed',
            'connection' => $event->connectionName,
            'queue' => $event->job->getQueue(),
            'name' => $payload['displayName'] ?? $payload['job'] ?? 'Unknown job',
            'tries' => $payload['maxTries'] ?? null,
            'timeout' => $payload['timeout'] ?? null,
            'data' => [],
            'exception' => [
                'message' => $event->exception->getMessage(),
                'trace' => array_map(fn (array $frame): array => Arr::except($frame, ['args']), $event->exception->getTrace()),
                'line' => $event->exception->getLine(),
                'line_preview' => [],
            ],
        ])->tags(['failed']));
    }
}
