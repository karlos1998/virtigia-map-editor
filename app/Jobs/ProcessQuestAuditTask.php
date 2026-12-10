<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessQuestAuditTask implements ShouldQueue
{
    use Queueable;

    public int $timeout = 45;

    public int $tries = 3;

    public function __construct(public readonly int $taskId, public readonly string $token) {}

    /**
     * Execute the job.
     */
    public function handle(\App\Services\QuestSafety\AuditBatches $batches): void
    {
        $batches->process($this->taskId, $this->token);
    }

    public function failed(?\Throwable $exception): void
    {
        app(\App\Services\QuestSafety\AuditBatches::class)->fail($this->taskId, $this->token, $exception?->getMessage() ?? 'Przerwano zadanie.');
    }

    public function tags(): array
    {
        return ['quest-audit', 'task:'.$this->taskId];
    }
}
