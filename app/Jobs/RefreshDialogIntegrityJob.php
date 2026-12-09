<?php

namespace App\Jobs;

use App\Services\DialogIntegrityService;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class RefreshDialogIntegrityJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public int $timeout = 60;

    public function __construct(public readonly string $world) {}

    public function uniqueId(): string
    {
        return $this->world;
    }

    /**
     * Execute the job.
     */
    public function handle(DialogIntegrityService $service, WorldTemplateConnectionResolver $resolver): void
    {
        $connection = $resolver->connectionNameFor($this->world);
        if ($connection !== null) {
            $service->refresh(DB::connection($connection));
        }
    }
}
