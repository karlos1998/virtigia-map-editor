<?php

namespace App\Jobs;

use App\Services\QuestSafety\QuestSafetyService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PlanQuestSafetyAudit implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public int $timeout = 60;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $world, public readonly ?int $questId = null, public readonly bool $force = false) {}

    public function uniqueId(): string
    {
        return $this->world.':'.($this->questId ?? 'all');
    }

    /**
     * Execute the job.
     */
    public function handle(QuestSafetyService $service): void
    {
        $service->plan($this->world, $this->questId, $this->force);
    }
}
