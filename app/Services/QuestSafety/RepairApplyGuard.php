<?php

namespace App\Services\QuestSafety;

use App\Jobs\PlanQuestSafetyAudit;
use App\Models\AiChangeSet;
use App\Models\QuestRepairPlan;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RepairApplyGuard
{
    public function __construct(private readonly WorldLoader $loader, private readonly QuestSafetyService $safety) {}

    /** Called inside the existing world write transaction for both UI and MCP application. */
    public function assertApplicable(AiChangeSet $changeSet, Connection $connection): void
    {
        if (! Schema::hasTable('quest_repair_plans')) {
            return;
        }
        $plan = QuestRepairPlan::query()->where('change_set_id', $changeSet->id)->first();
        if ($plan === null) {
            return;
        }
        $connection->table('quest_safety_state')->where('id', 1)->lockForUpdate()->first();
        $hash = hash('sha256', json_encode($changeSet->operations, JSON_THROW_ON_ERROR));
        if ($plan->status !== 'approved' || $plan->world !== $changeSet->world || $plan->approved_by !== $changeSet->user_id || ! ($plan->simulation['ready'] ?? false) || $hash !== ($plan->simulation['operations_hash'] ?? null) || $plan->source_hash !== $this->loader->load($connection)->data['hash'] || $plan->config_hash !== $this->safety->configHash() || $plan->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            throw ValidationException::withMessages(['plan' => 'Plan nie jest już zatwierdzony albo dane/operacje zmieniły się po symulacji. Przygotuj ponowną analizę.']);
        }
    }

    public function completed(AiChangeSet $changeSet): void
    {
        if ($changeSet->status !== AiChangeSet::STATUS_APPLIED || ! Schema::hasTable('quest_repair_plans')) {
            return;
        }
        $plan = QuestRepairPlan::query()->where('change_set_id', $changeSet->id)->where('status', 'approved')->first();
        if ($plan === null) {
            return;
        }
        $plan->update(['status' => 'applied']);
        DB::table('quest_repair_plan_events')->insert(['plan_id' => $plan->id, 'revision' => $plan->revision, 'user_id' => $changeSet->user_id, 'event' => 'applied', 'payload' => json_encode(['change_set_id' => $changeSet->id], JSON_THROW_ON_ERROR), 'created_at' => now()]);
        PlanQuestSafetyAudit::dispatch($plan->world, null, true);
    }

    public function reverted(AiChangeSet $changeSet): void
    {
        if ($changeSet->status !== AiChangeSet::STATUS_REVERTED || ! Schema::hasTable('quest_repair_plans')) {
            return;
        }
        $plan = QuestRepairPlan::query()->where('change_set_id', $changeSet->id)->where('status', 'applied')->first();
        if ($plan === null) {
            return;
        }
        $plan->update(['status' => 'reverted']);
        DB::table('quest_repair_plan_events')->insert(['plan_id' => $plan->id, 'revision' => $plan->revision, 'user_id' => $changeSet->user_id, 'event' => 'reverted', 'payload' => json_encode(['change_set_id' => $changeSet->id], JSON_THROW_ON_ERROR), 'created_at' => now()]);
        PlanQuestSafetyAudit::dispatch($plan->world, null, true);
    }
}
