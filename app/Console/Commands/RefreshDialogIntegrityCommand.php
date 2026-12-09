<?php

namespace App\Console\Commands;

use App\Services\DialogIntegrityService;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RefreshDialogIntegrityCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'dialog-integrity:refresh {world? : World template slug}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Analyze interrupted dialogue exchanges and store administrator warnings';

    /**
     * Execute the console command.
     */
    public function handle(DialogIntegrityService $service, WorldTemplateConnectionResolver $resolver): int
    {
        foreach ($this->argument('world') ? [$this->argument('world')] : $resolver->visibleSlugs() as $world) {
            $name = $resolver->connectionNameFor($world);
            if ($name === null) {
                $this->error("Nieznany świat: {$world}");

                return self::FAILURE;
            }
            $connection = DB::connection($name);
            if (! $service->available($connection)) {
                $this->error("{$world}: brak tabeli dialog_integrity_reports. Uruchom migracje remote.");

                return self::FAILURE;
            }
            $this->info("{$world}: zmienionych raportów: ".$service->refresh($connection));
        }

        return self::SUCCESS;
    }
}
