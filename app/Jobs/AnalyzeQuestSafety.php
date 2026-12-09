<?php

namespace App\Jobs;

use App\Services\QuestSafety\QuestSafetyAnalyzer;
use App\Services\QuestSafety\QuestSafetyService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class AnalyzeQuestSafety implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public int $timeout = 60;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public function __construct(public readonly string $world, public readonly int $questId, public readonly string $sourceHash, public readonly string $configHash) {}

    public function uniqueId(): string
    {
        return $this->world.':'.$this->questId.':'.$this->sourceHash.':'.$this->configHash.':'.QuestSafetyAnalyzer::VERSION;
    }

    /**
     * Execute the job.
     */
    public function handle(QuestSafetyService $service): void
    {
        $service->analyze($this->world, $this->questId, $this->sourceHash, $this->configHash);
    }

    public function failed(?Throwable $exception): void
    {
        app(QuestSafetyService::class)->failed($this->world, $this->questId, $this->sourceHash, $this->configHash);
    }
}
