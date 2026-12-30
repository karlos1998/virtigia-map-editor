<?php

use App\Jobs\CheckBaseItemsBatchJob;
use App\Jobs\CheckBaseNpcsBatchJob;
use App\Jobs\CombineNpcsIntoGroupsJob;
use App\Jobs\DispatchFindNearestRespForMaps;
use App\Jobs\FillMissingTeleportMapNamesForWorldJob;
use App\Jobs\PlanQuestSafetyAudit;
use App\Jobs\RecordQueueHeartbeatJob;
use App\Jobs\RefreshBaseItemDuplicateViewJob;
use App\Jobs\RefreshBaseItemUsageViewBatchJob;
use App\Jobs\RefreshDialogQuestAvailabilityJob;
use App\Jobs\RefreshQuestStepGuideViewBatchJob;
use App\Jobs\RefreshQuestWalkthroughsJob;
use App\Jobs\ResetAggressiveNpcsJob;
use App\Services\QuestSafety\QuestAuditSettings;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::job(new CombineNpcsIntoGroupsJob)->hourly();

Schedule::command('horizon:snapshot')->everyFiveMinutes();

Schedule::command('telescope:prune-bounded')->everyTenMinutes()->withoutOverlapping(10);

Schedule::command('queue:prune-failed --hours=6')->hourly();
Schedule::command('world-template-updates:prune')->everyTenMinutes()->withoutOverlapping();
Schedule::command('assets:prune-operations')->hourly()->withoutOverlapping();
Schedule::call(function (): void {
    if (\Illuminate\Support\Facades\Schema::hasTable('quest_audit_batches')) {
        app(\App\Services\QuestSafety\AuditBatches::class)->recover();
    }
})->name('quest-audits:recover')->everyMinute()->when(QuestAuditSettings::enabled(...))->withoutOverlapping();
Schedule::call(function (): void {
    if (\Illuminate\Support\Facades\Schema::hasTable('quest_audit_batches')) {
        app(\App\Services\QuestSafety\AuditBatches::class)->prune();
    }
})->name('quest-audits:prune')->hourly()->when(QuestAuditSettings::enabled(...))->withoutOverlapping();

Schedule::job(new RecordQueueHeartbeatJob)->everyTenMinutes();

Schedule::job(new DispatchFindNearestRespForMaps)->everyFourHours();

Schedule::job(new ResetAggressiveNpcsJob)->hourly();

Schedule::job(new CheckBaseItemsBatchJob)->hourly();
Schedule::job(new CheckBaseNpcsBatchJob)->hourly();
foreach (app(WorldTemplateConnectionResolver::class)->visibleSlugs() as $world) {
    Schedule::job(new \App\Jobs\AssignMissingMapParentsForWorld($world))->hourly();
    Schedule::job(new FillMissingTeleportMapNamesForWorldJob($world))->hourly();
    Schedule::job(new RefreshBaseItemUsageViewBatchJob($world))->hourly();
    Schedule::job(new RefreshBaseItemDuplicateViewJob($world))->everyThirtyMinutes();
    Schedule::job(new RefreshQuestStepGuideViewBatchJob($world))->hourly();
    Schedule::job(new RefreshQuestWalkthroughsJob($world))->hourly();
    Schedule::job(new RefreshDialogQuestAvailabilityJob($world))->hourly();
    Schedule::job(new \App\Jobs\RefreshDialogIntegrityJob($world))->everyThirtyMinutes();
    Schedule::job(new PlanQuestSafetyAudit($world))->everyThirtyMinutes()->when(QuestAuditSettings::enabled(...));
}
