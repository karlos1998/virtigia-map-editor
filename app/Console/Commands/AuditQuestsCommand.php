<?php

namespace App\Console\Commands;

use App\Jobs\PlanQuestSafetyAudit;
use App\Services\QuestSafety\QuestAuditSettings;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Console\Command;

class AuditQuestsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'quests:audit {world?} {--quest=} {--force}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Queue state-space and spatial safety audits of quests';

    /**
     * Execute the console command.
     */
    public function handle(WorldTemplateConnectionResolver $resolver): int
    {
        if (! QuestAuditSettings::enabled()) {
            $this->warn(QuestAuditSettings::DISABLED_MESSAGE);

            return self::SUCCESS;
        }

        foreach ($this->argument('world') ? [$this->argument('world')] : $resolver->visibleSlugs() as $world) {
            if ($resolver->connectionNameFor($world) === null) {
                $this->error('Nieznany świat.');

                return self::FAILURE;
            }
            PlanQuestSafetyAudit::dispatch($world, $this->option('quest') ? (int) $this->option('quest') : null, (bool) $this->option('force'));
            $this->info($world.': zlecono audyt questów.');
        }

        return self::SUCCESS;
    }
}
