<?php

namespace App\Jobs;

use App\Services\QuestSafety\RepairWorkflow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SimulateQuestRepairPlan implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    public function __construct(public readonly int $planId, public readonly int $revision) {}

    /**
     * Execute the job.
     */
    public function handle(RepairWorkflow $workflow): void
    {
        try {
            $workflow->simulate($this->planId, $this->revision);
        } catch (Throwable $e) {
            $workflow->failed($this->planId, $this->revision);
            report($e);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(RepairWorkflow::class)->failed($this->planId, $this->revision);
    }
}
