<?php

namespace App\Services\QuestSafety;

use App\Jobs\SimulateQuestRepairPlan;
use App\Models\QuestRepairPlan;
use App\Models\User;
use App\Services\Mcp\AiChangeSetService;
use App\Services\Mcp\McpWorldService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RepairWorkflow
{
    public function __construct(private readonly QuestSafetyService $safety, private readonly WorldLoader $loader, private readonly RepairPlanner $planner, private readonly RepairProjection $projection, private readonly QuestSafetyAnalyzer $analyzer, private readonly SpatialAudit $spatial, private readonly McpWorldService $worlds, private readonly ExchangeRiskAudit $exchanges) {}

    public function create(User $user, string $world, int $issueId, ?array $groups = null): QuestRepairPlan
    {
        $world = $this->worlds->use($world);
        $connection = $this->safety->connection($world);
        $issue = $connection->table('quest_safety_issues')->where('id', $issueId)->where('is_present', true)->first();
        abort_if($issue === null, 404);
        $snapshot = $this->loader->load($connection);
        $state = $connection->table('quest_safety_state')->where('id', 1)->first();
        $report = $connection->table('quest_safety_reports')->where('quest_id', $issue->quest_id)->first();
        if ($report === null || $report->source_hash !== $snapshot->data['hash'] || $report->config_hash !== $this->safety->configHash() || (int) $report->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            $this->fail('Raport tego questa nie dotyczy bieżącej wersji świata. Najpierw wykonaj ponowny audyt.');
        }
        if ($state === null || $state->is_dirty || $state->source_hash !== $snapshot->data['hash'] || $state->config_hash !== $this->safety->configHash() || (int) $state->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            $this->fail('Raport świata jest nieaktualny. Najpierw wykonaj ponowny audyt.');
        }
        if ($groups === null) {
            $existing = QuestRepairPlan::query()->where('user_id', $user->id)->where('world', $world)->where('issue_id', $issueId)->where('source_hash', $snapshot->data['hash'])->where('config_hash', $this->safety->configHash())->where('analyzer_version', QuestSafetyAnalyzer::VERSION)->whereIn('status', ['draft', 'testing', 'review', 'approved', 'failed'])->latest('id')->first();
            if ($existing !== null) {
                return $existing;
            }
        }
        $groups = $this->planner->validate($groups ?? $this->planner->suggest($snapshot, json_decode($issue->payload, true, flags: JSON_THROW_ON_ERROR)));
        foreach ($groups as $group) {
            if ($group['operations'] !== []) {
                $this->validateOperations($snapshot, $group['operations']);
            }
        }

        return DB::transaction(function () use ($user, $world, $issue, $snapshot, $groups): QuestRepairPlan {
            $plan = QuestRepairPlan::query()->create(['user_id' => $user->id, 'world' => $world, 'quest_id' => $issue->quest_id, 'issue_id' => $issue->id, 'issue_fingerprint' => $issue->fingerprint, 'source_hash' => $snapshot->data['hash'], 'config_hash' => $this->safety->configHash(), 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'title' => 'Naprawa: '.json_decode($issue->payload, true, flags: JSON_THROW_ON_ERROR)['title'], 'groups' => $groups, 'status' => 'draft']);
            $this->event($plan, 'created', $user->id, ['groups' => $groups]);

            return $plan;
        });
    }

    public function revise(User $user, QuestRepairPlan $plan, int $revision, array $groups): QuestRepairPlan
    {
        $this->authorize($user, $plan);
        $this->worlds->use($plan->world);
        $snapshot = $this->current($plan);
        $groups = $this->planner->validate($groups);
        foreach ($groups as $group) {
            if ($group['operations'] !== []) {
                $this->validateOperations($snapshot, $group['operations']);
            }
        }

        return DB::transaction(function () use ($plan, $revision, $groups, $user): QuestRepairPlan {
            $locked = QuestRepairPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $this->editable($locked, $revision);
            $locked->update(['groups' => $groups, 'selected' => null, 'simulation' => null, 'status' => 'draft', 'revision' => $locked->revision + 1]);
            $this->event($locked, 'revised', $user->id, ['groups' => $groups]);

            return $locked;
        });
    }

    public function requestSimulation(User $user, QuestRepairPlan $plan, int $revision, array $selected): QuestRepairPlan
    {
        $this->authorize($user, $plan);
        $this->planner->select($plan->groups, $selected);
        $updated = DB::transaction(function () use ($plan, $revision, $selected, $user): QuestRepairPlan {
            $locked = QuestRepairPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $this->editable($locked, $revision);
            $this->planner->select($locked->groups, $selected);
            $locked->update(['selected' => array_values($selected), 'simulation' => null, 'status' => 'testing', 'revision' => $locked->revision + 1]);
            $this->event($locked, 'simulation_requested', $user->id, ['selected' => $selected]);

            return $locked;
        });
        SimulateQuestRepairPlan::dispatch($updated->id, $updated->revision);

        return $updated->fresh();
    }

    public function simulate(int $planId, int $revision): void
    {
        $plan = QuestRepairPlan::query()->findOrFail($planId);
        if ($plan->status !== 'testing' || $plan->revision !== $revision) {
            return;
        }
        $this->worlds->use($plan->world);
        $snapshot = $this->current($plan);
        $operations = $this->planner->select($plan->groups, $plan->selected ?? []);
        $projection = $this->validateOperations($snapshot, $operations);
        $related = [$plan->quest_id => true];
        foreach (array_keys($snapshot->data['quests']) as $id) {
            if (array_intersect($snapshot->relatedDialogs($id), $projection['dialog_ids']) !== []) {
                $related[$id] = true;
            }
        }
        $limit = (int) config('quest_safety.repair_max_quests', 4);
        $questIds = array_keys($related);
        $unchecked = array_slice($questIds, $limit);
        $questIds = array_slice($questIds, 0, $limit);
        $comparison = [];
        $newConfirmed = [];
        $needsAck = $unchecked !== [];
        $settings = [...config('quest_safety', []), 'max_seconds' => (float) config('quest_safety.repair_seconds_per_quest', 8), 'max_spatial_seconds' => 2, 'max_states' => 10000];
        foreach ($questIds as $questId) {
            $before = $this->report($snapshot, $questId, $settings);
            $after = $this->report($projection['world'], $questId, $settings);
            $beforeIssues = array_column($before['issues'], null, 'fingerprint');
            $afterIssues = array_column($after['issues'], null, 'fingerprint');
            $introduced = array_diff_key($afterIssues, $beforeIssues);
            foreach ($introduced as $finding) {
                if ($finding['certainty'] === 'confirmed_in_model') {
                    $newConfirmed[] = ['quest_id' => $questId, 'code' => $finding['code'], 'title' => $finding['title']];
                }
            }
            $removed = array_diff_key($beforeIssues, $afterIssues);
            $targetBefore = isset($beforeIssues[$plan->issue_fingerprint]);
            $targetAfter = isset($afterIssues[$plan->issue_fingerprint]);
            if (! $before['complete'] || ! $after['complete'] || $introduced !== [] || ($questId === $plan->quest_id && (! $targetBefore || $targetAfter || ($after['metrics']['finishing_states'] ?? 0) === 0))) {
                $needsAck = true;
            }
            $summary = fn ($r) => ['status' => $r['status'], 'complete' => $r['complete'], 'metrics' => $r['metrics'], 'uncertainty' => $r['uncertainty'], 'issues' => array_map(fn ($i) => array_intersect_key($i, array_flip(['fingerprint', 'code', 'certainty', 'title'])), $r['issues'])];
            $comparison[] = ['quest_id' => $questId, 'before' => $summary($before), 'after' => $summary($after), 'introduced' => array_values($introduced), 'not_reproduced' => array_keys($removed), 'target_before' => $targetBefore, 'target_after' => $targetAfter];
        }
        $simulation = ['source_hash' => $plan->source_hash, 'operations_hash' => hash('sha256', json_encode($operations, JSON_THROW_ON_ERROR)), 'changes' => $projection['changes'], 'comparison' => $comparison, 'unchecked_quest_ids' => $unchecked, 'new_confirmed' => $newConfirmed, 'needs_ack' => $needsAck, 'ready' => $projection['changes'] !== [] && $newConfirmed === [], 'checked_at' => now()->toIso8601String()];
        $changed = QuestRepairPlan::query()->whereKey($planId)->where('revision', $revision)->where('status', 'testing')->update(['simulation' => json_encode($simulation, JSON_THROW_ON_ERROR), 'status' => 'review']);
        if ($changed) {
            $this->event($plan->fresh(), 'simulated', null, ['ready' => $simulation['ready'], 'needs_ack' => $needsAck]);
        }
    }

    public function approve(User $user, QuestRepairPlan $plan, int $revision, bool $acceptUncertainty, ?string $note): QuestRepairPlan
    {
        $this->authorize($user, $plan);
        $this->worlds->use($plan->world);
        $this->current($plan);

        return DB::transaction(function () use ($user, $plan, $revision, $acceptUncertainty, $note): QuestRepairPlan {
            $locked = QuestRepairPlan::query()->lockForUpdate()->findOrFail($plan->id);
            if ($locked->revision !== $revision || $locked->status !== 'review' || ! ($locked->simulation['ready'] ?? false)) {
                $this->fail('Plan wymaga aktualnej, zakończonej symulacji bez nowych potwierdzonych blokad.');
            }
            if (($locked->simulation['needs_ack'] ?? true) && (! $acceptUncertainty || trim($note ?? '') === '')) {
                $this->fail('Potwierdź ograniczenia analizy i uzasadnij akceptację częściowej lub niepewnej naprawy.');
            }
            $operations = $this->planner->select($locked->groups, $locked->selected ?? []);
            if (hash('sha256', json_encode($operations, JSON_THROW_ON_ERROR)) !== ($locked->simulation['operations_hash'] ?? null)) {
                $this->fail('Operacje zmieniły się po symulacji.');
            }
            $changeSet = app(AiChangeSetService::class)->draft($user, $locked->world, $locked->title, 'Zatwierdzony plan naprawy #'.$locked->id, $operations);
            $locked->update(['status' => 'approved', 'change_set_id' => $changeSet->id, 'approved_by' => $user->id, 'approved_at' => now(), 'approval_note' => $note, 'revision' => $locked->revision + 1]);
            $this->event($locked, 'approved', $user->id, ['selected' => $locked->selected, 'note' => $note, 'change_set_id' => $changeSet->id]);

            return $locked;
        });
    }

    public function failed(int $planId, int $revision): void
    {
        $updated = QuestRepairPlan::query()->whereKey($planId)->where('revision', $revision)->where('status', 'testing')->update(['status' => 'failed', 'simulation' => json_encode(['ready' => false, 'error' => 'Symulacja nie została ukończona. Dane mogły się zmienić; przygotuj nowy plan lub sprawdź logi.'], JSON_THROW_ON_ERROR)]);
        if ($updated) {
            $this->event(QuestRepairPlan::query()->findOrFail($planId), 'simulation_failed', null, []);
        }
    }

    public function apply(User $user, QuestRepairPlan $plan, int $revision): void
    {
        $this->authorize($user, $plan);
        $plan->refresh();
        if ($plan->revision !== $revision || $plan->status !== 'approved') {
            $this->fail('Plan nie jest zatwierdzony albo jego wersja uległa zmianie.');
        }
        $changeSet = \App\Models\AiChangeSet::query()->findOrFail($plan->change_set_id);
        app(AiChangeSetService::class)->apply($user, $changeSet->id, $changeSet->revision);
    }

    public function revoke(User $user, QuestRepairPlan $plan, int $revision): void
    {
        $this->authorize($user, $plan);
        DB::transaction(function () use ($user, $plan, $revision): void {
            $locked = QuestRepairPlan::query()->lockForUpdate()->findOrFail($plan->id);
            if ($locked->revision !== $revision || $locked->status !== 'approved') {
                $this->fail('Można wycofać tylko bieżącą, niezastosowaną akceptację.');
            }
            $changed = \App\Models\AiChangeSet::query()->whereKey($locked->change_set_id)->where('status', 'draft')->update(['status' => 'cancelled']);
            if ($changed !== 1) {
                $this->fail('Szkic jest już stosowany lub został zastosowany. Użyj jego procesu cofnięcia.');
            }
            $locked->update(['status' => 'draft', 'change_set_id' => null, 'simulation' => null, 'approved_at' => null, 'approved_by' => null, 'approval_note' => null, 'revision' => $locked->revision + 1]);
            $this->event($locked, 'approval_revoked', $user->id, []);
        });
    }

    public function current(QuestRepairPlan $plan): WorldSnapshot
    {
        if ($plan->config_hash !== $this->safety->configHash() || $plan->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            $this->fail('Konfiguracja lub wersja analizatora zmieniła się. Przygotuj nowy plan.');
        }
        $snapshot = $this->loader->load($this->safety->connection($plan->world));
        if ($snapshot->data['hash'] !== $plan->source_hash) {
            $this->fail('Dane świata zmieniły się od przygotowania planu. Wykonaj audyt i przygotuj nowy plan.');
        }

        return $snapshot;
    }

    public function authorize(User $user, QuestRepairPlan $plan): void
    {
        abort_unless($plan->user_id === $user->id || $user->hasAdministratorRole(), 403);
    }

    private function editable(QuestRepairPlan $plan, int $revision): void
    {
        if ($plan->revision !== $revision || ! in_array($plan->status, ['draft', 'review', 'failed'], true)) {
            $this->fail('Wersja lub status planu zmieniły się. Odśwież widok.');
        }
    }

    private function validateOperations(WorldSnapshot $world, array $operations): array
    {
        $projection = $this->projection->apply($world, $operations);
        $validation = app(AiChangeSetService::class)->validateOperations($operations);
        if (! $validation['valid']) {
            throw ValidationException::withMessages(['operations' => $validation['errors']]);
        }

        return $projection;
    }

    private function report(WorldSnapshot $world, int $questId, array $settings): array
    {
        $report = $this->analyzer->analyze($world, $questId, $settings);
        $spatial = $this->spatial->inspect($world, $questId, $world->relatedDialogs($questId), $settings);
        $exchanges = $this->exchanges->inspect($world, $questId, $world->relatedDialogs($questId));
        $report['issues'] = [...$report['issues'], ...$spatial['issues'], ...$exchanges['issues']];
        $report['uncertainty'] = array_values(array_unique([...$report['uncertainty'], ...$spatial['uncertainty'], ...$exchanges['uncertainty']]));
        $report['complete'] = $report['complete'] && $report['uncertainty'] === [];

        return $report;
    }

    private function event(QuestRepairPlan $plan, string $event, ?int $user, array $payload): void
    {
        DB::table('quest_repair_plan_events')->insert(['plan_id' => $plan->id, 'revision' => $plan->revision, 'user_id' => $user, 'event' => $event, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['plan' => $message]);
    }
}
