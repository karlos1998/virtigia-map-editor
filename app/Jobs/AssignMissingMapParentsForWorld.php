<?php

namespace App\Jobs;

use App\Services\MapParentService;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;

class AssignMissingMapParentsForWorld implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public array $backoff = [10, 30, 60];

    public int $uniqueFor = 3600;

    public int $tries = 3;

    public function __construct(public readonly string $world) {}

    public function uniqueId(): string
    {
        return $this->world;
    }

    public function handle(MapParentService $service, WorldTemplateConnectionResolver $resolver): void
    {
        $connection = $resolver->connectionNameFor($this->world);
        if ($connection === null) {
            return;
        }
        $jobs = [];
        foreach (array_chunk($service->assignments($connection), max(1, (int) config('map_parents.chunk_size', 200)), true) as $assignments) {
            $jobs[] = new AssignMapParentsChunk($this->world, $assignments);
        }
        if ($jobs !== []) {
            Bus::batch($jobs)->name('Assign missing map parents '.$this->world)->dispatch();
        }
    }

    public function failed(\Throwable $exception): void
    {
        \Illuminate\Support\Facades\Log::error('Map parent assignment failed.', ['world' => $this->world, 'exception' => $exception]);
    }
}
