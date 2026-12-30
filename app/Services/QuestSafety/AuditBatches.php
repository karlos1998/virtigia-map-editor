<?php

namespace App\Services\QuestSafety;

use App\Enums\QuestAuditBatchStatus as BatchStatus;
use App\Enums\QuestAuditTaskStatus as TaskStatus;
use App\Jobs\ProcessQuestAuditTask;
use App\Models\QuestAuditBatch;
use App\Models\QuestAuditPart;
use App\Models\QuestAuditTask;
use App\Models\QuestRepairPlan;
use App\Models\QuestSafety\QuestSafetyState;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuditBatches
{
    private const PROGRESS_TASK_LIMIT = 50;

    private float $jobStartedAt = 0.0;

    public function __construct(private readonly SnapshotRepository $snapshots, private readonly WorldTemplateConnectionResolver $resolver) {}

    /** A scheduled scan is redundant when the last full audit already covers this exact world version and configuration. */
    public function isUpToDate(string $world): bool
    {
        $last = QuestAuditBatch::query()->where('world', $world)->where('kind', 'audit')->whereNotIn('status', [BatchStatus::STALE, BatchStatus::CANCELLED])
            ->latest('created_at')->limit(20)->get()
            ->first(fn (QuestAuditBatch $run): bool => ($run->context['quest_id'] ?? null) === null);
        if ($last === null || $last->status !== BatchStatus::COMPLETED || $last->snapshot_id === null
            || $last->config_hash !== app(QuestSafetyService::class)->configHash() || $last->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            return false;
        }
        $snapshot = $last->snapshot;
        if ($snapshot === null) {
            return false;
        }
        $connection = $this->connection($world);

        return $last->source_sequence === $this->snapshots->sequence($connection)
            && ($snapshot->context['epoch'] ?? null) === $this->snapshots->epoch($connection);
    }

    /** Resumable stages keep working in memory until this budget is spent, so a checkpoint is written once per job rather than once per slice. */
    private function hasJobBudget(): bool
    {
        // Memory is part of the budget: checkpointing early is cheap, a fatal out-of-memory error loses the whole job.
        return microtime(true) - $this->jobStartedAt < (float) config('quest_audit.job_budget_seconds', 20)
            && memory_get_usage(true) < (int) config('quest_audit.job_memory_bytes', 268435456)
            && QuestAuditSettings::enabled();
    }

    public function connection(string $world): Connection
    {
        $name = $this->resolver->connectionNameFor($world);
        abort_if($name === null, 404);

        return DB::connection($name);
    }

    /** The unique active_key makes concurrent requests converge on one running batch. */
    private function create(string $world, string $kind, string $key, array $context): QuestAuditBatch
    {
        QuestAuditBatch::query()->insertOrIgnore(['id' => (string) Str::uuid(), 'world' => $world, 'kind' => $kind, 'active_key' => $key, 'status' => BatchStatus::PENDING->value, 'context' => json_encode($context, JSON_THROW_ON_ERROR), 'config_hash' => app(QuestSafetyService::class)->configHash(), 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'created_at' => now(), 'updated_at' => now()]);

        $run = QuestAuditBatch::query()->where('active_key', $key)->firstOrFail();
        if ($run->config_hash !== app(QuestSafetyService::class)->configHash() || $run->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            $this->stale($run, 'Zmieniono konfigurację lub wersję audytora.');

            return $this->create($world, $kind, $key, $context);
        }

        return $run;
    }

    public function startAudit(string $world, ?int $quest = null, bool $force = false): QuestAuditBatch
    {
        $run = DB::transaction(function () use ($world, $quest, $force): QuestAuditBatch {
            $run = $this->create($world, 'audit', 'audit:'.$world.':'.($quest ?? 'all'), ['quest_id' => $quest, 'force' => $force]);
            $this->task($run->id, 'prepare', 'prepare');

            return $run;
        });
        $this->dispatch($run->id);

        return $run;
    }

    public function startRepair(QuestRepairPlan $plan): QuestAuditBatch
    {
        $run = DB::transaction(function () use ($plan): QuestAuditBatch {
            $run = $this->create($plan->world, 'repair', 'repair:'.$plan->id.':'.$plan->revision, ['plan_id' => $plan->id, 'plan_revision' => $plan->revision]);
            $this->task($run->id, 'prepare', 'prepare');

            return $run;
        });
        $this->dispatch($run->id);

        return $run;
    }

    /** Idempotent through the (batch_id, task_key) unique index, so retried planning never duplicates work. */
    private function task(string $run, string $key, string $kind, array $context = [], TaskStatus $status = TaskStatus::PENDING): void
    {
        QuestAuditTask::query()->insertOrIgnore(['batch_id' => $run, 'task_key' => $key, 'kind' => $kind, 'context' => json_encode($context, JSON_THROW_ON_ERROR), 'status' => $status->value, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function dispatch(?string $run = null): void
    {
        if (! QuestAuditSettings::enabled()) {
            return;
        }

        // A bounded dispatcher is also an outbox recovery path if the worker dies after SQL commit.
        // Only a small window is queued at once: a long Redis backlog outlives the requeue timeout in recover() and
        // turns into duplicate deliveries. A failed batch waits for a manual resume instead of burning workers.
        $window = (int) config('quest_audit.max_in_flight', 8) - QuestAuditTask::query()->whereIn('status', [TaskStatus::QUEUED, TaskStatus::RUNNING])->count();
        if ($window <= 0) {
            return;
        }
        $ids = QuestAuditTask::query()->where('status', TaskStatus::PENDING)->when($run, fn ($q) => $q->where('batch_id', $run))
            ->whereIn('batch_id', QuestAuditBatch::query()->select('id')->whereNotIn('status', [...BatchStatus::terminal(), BatchStatus::FAILED]))
            ->orderBy('id')->limit(min($window, 100))->pluck('id');
        foreach ($ids as $id) {
            $token = (string) Str::uuid();
            $claimed = QuestAuditTask::query()->whereKey($id)->where('status', TaskStatus::PENDING)->update(['status' => TaskStatus::QUEUED, 'token' => $token, 'dispatched_at' => now()]);
            if ($claimed) {
                ProcessQuestAuditTask::dispatch($id, $token)->onConnection('quest-audits')->onQueue('quest-audits');
            }
        }
    }

    public function process(int $id, string $token): void
    {
        if (! QuestAuditSettings::enabled()) {
            QuestAuditTask::query()->whereKey($id)->where('status', TaskStatus::QUEUED)->where('token', $token)
                ->update(['status' => TaskStatus::PENDING, 'token' => null]);

            return;
        }

        $this->jobStartedAt = microtime(true);
        $task = DB::transaction(function () use ($id, $token): ?QuestAuditTask {
            $batchId = QuestAuditTask::query()->whereKey($id)->value('batch_id');
            $run = QuestAuditBatch::query()->whereKey($batchId)->lockForUpdate()->first();
            if ($run === null || $run->isTerminal()) {
                return null;
            }
            $task = QuestAuditTask::query()->whereKey($id)->lockForUpdate()->first();
            if ($task === null || $task->token !== $token || $task->status !== TaskStatus::QUEUED) {
                return null;
            }
            if ($run->status === BatchStatus::FAILED) {
                // Deliveries already in Redis when the batch failed go back to pending, so a manual resume still runs them.
                $task->update(['status' => TaskStatus::PENDING, 'token' => null]);

                return null;
            }
            $task->update(['status' => TaskStatus::RUNNING, 'attempts' => $task->attempts + 1, 'lease_until' => now()->addSeconds(75)]);

            return $task;
        }, 3);
        if ($task === null) {
            return;
        }
        $run = QuestAuditBatch::query()->findOrFail($task->batch_id);
        try {
            if ($run->config_hash !== app(QuestSafetyService::class)->configHash() || $run->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
                $this->stale($run, 'Zmieniono konfigurację lub wersję audytora.');

                return;
            }
            match ($task->kind) {
                'prepare' => $this->prepare($run, $task),
                'snapshot_read' => $this->capture($run, $task),
                'snapshot_verify' => $this->verify($run, $task),
                'snapshot_finish' => $this->finishSnapshot($run, $task),
                'analyze' => $this->analyze($run, $task),
                'analyze_profile' => $this->analyzeProfile($run, $task),
                'plan_quest' => $this->planQuest($run, $task),
                'repair_finish' => $this->finishRepair($run, $task),
                'repair_compare' => $this->compareRepair($run, $task),
                default => throw new \LogicException('Nieznany rodzaj zadania audytu.'),
            };
        } catch (ValidationException $e) {
            // A changed generation is not a transient SQL failure and must never publish a mixed snapshot.
            $snapshot = $run->kind === 'snapshot' ? $run : $run->snapshot;
            if ($snapshot !== null && ($run->kind !== 'audit' || $snapshot->status !== BatchStatus::READY) && ! $this->snapshots->isCurrent($this->connection($run->world), $snapshot)) {
                $this->stale($run, 'Dane świata uległy zmianie.');
            } else {
                $this->fail($task->id, $token, implode(' ', Arr::flatten($e->errors())), false);
            }
        } catch (Throwable $e) {
            $this->fail($task->id, $token, $e->getMessage(), true);
            report($e);
        } finally {
            gc_collect_cycles();
        }
        $this->advance($run->id);
        $this->dispatch($run->id);
    }

    /** Token + lease fence every durable checkpoint against late or duplicate delivery. */
    private function save(QuestAuditTask $task, callable $write, bool $done = true, ?array $cursor = null, ?TaskStatus $status = null): bool
    {
        return DB::transaction(function () use ($task, $write, $done, $cursor, $status): bool {
            $run = QuestAuditBatch::query()->whereKey($task->batch_id)->lockForUpdate()->first();
            $row = QuestAuditTask::query()->whereKey($task->id)->lockForUpdate()->first();
            if ($run === null || $run->isTerminal() || $row === null || $row->token !== $task->token || $row->status !== TaskStatus::RUNNING || ($row->lease_until !== null && now()->greaterThan($row->lease_until))) {
                return false;
            }
            $write();
            $row->fill(['status' => $status ?? ($done ? TaskStatus::COMPLETED : TaskStatus::PENDING), 'lease_until' => null, 'token' => null, 'error' => null, 'attempts' => 0]);
            if ($cursor !== null) {
                $row->cursor = $cursor;
            }
            $row->save();

            return true;
        }, 3);
    }

    private function prepare(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $context = $run->context;
        $connection = $this->connection($run->world);
        $sequence = $this->snapshots->sequence($connection);
        $snapshot = QuestAuditBatch::query()->where('world', $run->world)->where('kind', 'snapshot')->where('status', BatchStatus::READY)->where('source_sequence', $sequence)->where('context->epoch', $this->snapshots->epoch($connection))->where('config_hash', $run->config_hash)->where('analyzer_version', $run->analyzer_version)->latest('created_at')->first();
        if ($snapshot === null) {
            $snapshot = DB::transaction(function () use ($run, $connection): QuestAuditBatch {
                $snapshot = $this->create($run->world, 'snapshot', 'snapshot:'.$run->world, []);
                if (! $snapshot->tasks()->exists()) {
                    $meta = $this->snapshots->initialize($connection);
                    $snapshot->update(['source_sequence' => $meta['sequence'], 'context' => $meta, 'status' => BatchStatus::CAPTURING]);
                    foreach ($meta['tables'] as $name => $descriptor) {
                        $this->task($snapshot->id, 'read:'.$name, 'snapshot_read', $descriptor);
                        $this->task($snapshot->id, 'verify:'.$name, 'snapshot_verify', $descriptor, TaskStatus::BLOCKED);
                    }
                    $this->task($snapshot->id, 'snapshot-finish', 'snapshot_finish', [], TaskStatus::BLOCKED);
                }

                return $snapshot->fresh();
            });
            $run->update(['snapshot_id' => $snapshot->id, 'status' => BatchStatus::WAITING_SNAPSHOT]);
            $this->save($task, fn () => null, false);
            QuestAuditTask::query()->whereKey($task->id)->where('status', TaskStatus::PENDING)->update(['status' => TaskStatus::BLOCKED]);
            $this->dispatch($snapshot->id);

            return;
        }
        $connection->transaction(function () use ($connection, $snapshot, $run): void {
            $state = QuestSafetyState::row($connection)->lockForUpdate()->first();
            $this->snapshots->assertCurrent($connection, $snapshot);
            $state->update(['source_hash' => $snapshot->source_hash, 'config_hash' => $run->config_hash, 'analyzer_version' => $run->analyzer_version, 'is_dirty' => false, 'requested_at' => now()]);
        });
        if ($run->kind === 'repair') {
            $plan = QuestRepairPlan::query()->findOrFail($context['plan_id']);
            if ($plan->status !== 'testing' || $plan->revision !== (int) $context['plan_revision'] || $plan->source_hash !== $snapshot->source_hash) {
                $this->stale($run, 'Plan lub dane zmieniły się przed symulacją.');

                return;
            }
            $world = $this->snapshots->world($snapshot->id);
            $operations = app(RepairPlanner::class)->select($plan->groups, $plan->selected ?? []);
            $projection = app(RepairProjection::class)->apply($world, $operations);
            $quests = [$plan->quest_id => true];
            foreach (array_keys($world->data['quests']) as $quest) {
                if (array_intersect($world->relatedDialogs($quest), $projection['dialog_ids']) !== []) {
                    $quests[$quest] = true;
                }
            }
            $this->save($task, function () use ($run, $snapshot, $quests, $projection, $operations): void {
                $run->update(['snapshot_id' => $snapshot->id, 'source_sequence' => $snapshot->source_sequence, 'source_hash' => $snapshot->source_hash, 'status' => BatchStatus::ANALYZING]);
                $this->snapshots->write($run->id, 'repair-projection', ['changes' => $projection['changes'], 'operations_hash' => hash('sha256', json_encode($operations, JSON_THROW_ON_ERROR))]);
                foreach (array_keys($quests) as $quest) {
                    foreach (['before', 'after'] as $variant) {
                        $this->task($run->id, $variant.':'.$quest, 'analyze', ['quest_id' => $quest, 'variant' => $variant]);
                    }
                    $this->task($run->id, 'compare:'.$quest, 'repair_compare', ['quest_id' => $quest], TaskStatus::BLOCKED);
                }
                $this->task($run->id, 'repair-finish', 'repair_finish', [], TaskStatus::BLOCKED);
            });
        } else {
            $this->save($task, function () use ($run, $snapshot, $context): void {
                $run->update(['snapshot_id' => $snapshot->id, 'source_sequence' => $snapshot->source_sequence, 'source_hash' => $snapshot->source_hash, 'status' => BatchStatus::ANALYZING]);
                foreach ($snapshot->parts()->where('part_key', 'table:quests')->orderBy('ordinal')->cursor() as $part) {
                    foreach (json_decode($part->payload, true, flags: JSON_THROW_ON_ERROR) as $quest) {
                        $id = (int) $quest['id'];
                        if (($context['quest_id'] ?? null) !== null && $context['quest_id'] !== $id) {
                            continue;
                        }
                        $this->task($run->id, 'plan:'.$id, 'plan_quest', ['quest_id' => $id]);
                    }
                }
            });
        }
    }

    private function planQuest(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $context = $task->context;
        $scope = app(QuestDependencies::class)->scope($this->snapshots->world($run->snapshot_id), $context['quest_id']);
        $provenance = $this->provenance($run->snapshot, $scope);
        $this->save($task, function () use ($run, $context, $scope, $provenance): void {
            if (! ($run->context['force'] ?? false) && app(QuestSafetyService::class)->reuse($this->connection($run->world), $context['quest_id'], $run->source_hash, $run->config_hash, $provenance)) {
                return;
            }
            $this->task($run->id, 'audit:'.$context['quest_id'], 'analyze', [...$context, 'variant' => 'audit', 'dependency_hash' => $scope['hash']]);
        }, true, ['decision' => 'dependency_check', 'dependency_hash' => $scope['hash']]);
    }

    private function provenance(QuestAuditBatch $snapshot, array $scope): array
    {
        return ['dependency_hash' => $scope['hash'], 'dependencies' => $scope['keys'], 'source_sequence' => $snapshot->source_sequence, 'world_epoch' => $snapshot->context['epoch'] ?? null];
    }

    private function capture(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $connection = $this->connection($run->world);
        $this->snapshots->assertCurrent($connection, $run);
        $descriptor = $task->context;
        $cursor = $task->cursor ?? [];
        $page = $this->snapshots->page($connection, $descriptor, $cursor);
        if ($page['rows'] === [] && ($cursor['rows'] ?? 0) < $descriptor['count']) {
            throw ValidationException::withMessages(['snapshot' => 'Liczba rekordów snapshotu zmieniła się.']);
        }
        $this->snapshots->assertCurrent($connection, $run);
        $done = $page['cursor']['rows'] >= $descriptor['count'];
        $this->save($task, function () use ($run, $descriptor, $cursor, $page): void {
            $run->parts()->updateOrCreate(['part_key' => 'table:'.$descriptor['table'], 'ordinal' => (int) ($cursor['page'] ?? 0)],
                ['payload' => $page['json'], 'hash' => hash('sha256', $page['json']), 'bytes' => strlen($page['json']), 'meta' => ['cursor' => $cursor, 'count' => count($page['rows'])]]);
        }, $done, $page['cursor']);
    }

    private function verify(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $connection = $this->connection($run->world);
        $this->snapshots->assertCurrent($connection, $run);
        $descriptor = $task->context;
        $ordinal = (int) ($task->cursor['page'] ?? 0);
        $part = $run->parts()->where('part_key', 'table:'.$descriptor['table'])->where('ordinal', $ordinal)->first();
        if ($part === null) {
            $this->save($task, fn () => null);

            return;
        }
        $page = $this->snapshots->page($connection, $descriptor, $part->meta['cursor']);
        if (! hash_equals($part->hash, hash('sha256', $page['json']))) {
            $this->stale($run, 'Zawartość tabeli '.$descriptor['table'].' zmieniła się podczas weryfikacji.');

            return;
        }
        $this->save($task, fn () => null, $page['cursor']['rows'] >= $descriptor['count'], ['page' => $ordinal + 1, 'rows' => $page['cursor']['rows']]);
    }

    private function finishSnapshot(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $connection = $this->connection($run->world);
        $context = $run->context;
        $connection->transaction(function () use ($run, $task, $connection, $context): void {
            $state = QuestSafetyState::row($connection)->lockForUpdate()->first();
            $this->snapshots->assertCurrent($connection, $run);
            foreach (WorldLoader::TABLES as $table) {
                $present = $connection->getSchemaBuilder()->hasTable($table);
                if ($present !== isset($context['tables'][$table]) || ($present && $connection->getSchemaBuilder()->getColumnListing($table) !== $context['tables'][$table]['columns'])) {
                    throw ValidationException::withMessages(['snapshot' => 'Schemat świata uległ zmianie podczas snapshotu.']);
                }
            }
            $hash = hash_init('sha256');
            hash_update($hash, json_encode([$context['tables'], $context['missing'], $context['default_respawn']], JSON_THROW_ON_ERROR));
            foreach ($run->parts()->toBase()->select(['part_key', 'ordinal', 'hash'])->orderBy('part_key')->orderBy('ordinal')->cursor() as $part) {
                hash_update($hash, $part->part_key.':'.$part->ordinal.':'.$part->hash);
            }
            $fingerprint = hash_final($hash);
            $saved = $this->save($task, function () use ($run, $fingerprint): void {
                $run->update(['source_hash' => $fingerprint, 'status' => BatchStatus::READY, 'active_key' => null, 'finished_at' => now()]);
            });
            if ($saved) {
                $state->update(['source_hash' => $fingerprint, 'config_hash' => $run->config_hash, 'analyzer_version' => $run->analyzer_version, 'is_dirty' => false, 'requested_at' => now()]);
            }
        });
        foreach (QuestAuditBatch::query()->where('snapshot_id', $run->id)->where('status', BatchStatus::WAITING_SNAPSHOT)->pluck('id') as $id) {
            $this->advance($id);
            $this->dispatch($id);
        }
    }

    private function analyze(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $snapshot = $run->snapshot;
        if ($run->kind !== 'audit') {
            $this->snapshots->assertCurrent($this->connection($run->world), $snapshot);
        }
        $context = $task->context;
        $checkpoint = $this->snapshots->read($run->id, 'checkpoint:'.$task->id) ?? [];
        $scope = $this->snapshots->read($run->id, 'scope:'.$task->id);
        $settings = [...config('quest_safety', []), 'checkpointed' => true, 'max_seconds' => config('quest_safety.max_total_seconds', 300)];
        if ($scope === null) {
            $world = $this->snapshots->world($run->snapshot_id);
            if ($context['variant'] === 'after') {
                $plan = QuestRepairPlan::query()->findOrFail($run->context['plan_id']);
                if ($plan->status !== 'testing' || $plan->revision !== (int) $run->context['plan_revision']) {
                    $this->stale($run, 'Plan został zmieniony.');

                    return;
                }
                $world = app(RepairProjection::class)->apply($world, app(RepairPlanner::class)->select($plan->groups, $plan->selected ?? []))['world'];
            }
            $scope = app(QuestDependencies::class)->scope($world, $context['quest_id']);
            $scope = ['data' => $scope['world']->data, 'hash' => $scope['hash'], 'keys' => $scope['keys'],
                'uncertainty' => $scope['uncertainty'] ?? [], 'geometry' => $this->snapshots->geometryIndex($run->snapshot_id, array_keys($scope['world']->data['maps']))];
            $this->save($task, fn () => $this->snapshots->write($run->id, 'scope:'.$task->id, $scope), false, ['stage' => 'profiles']);

            return;
        }
        $this->snapshots->releaseWorld();
        $world = $this->snapshots->scopedWorld($run->snapshot_id, $scope['data'], $scope['geometry']);
        if ($checkpoint === []) {
            $profiles = app(QuestSafetyAnalyzer::class)->analyze($world, $context['quest_id'], [...$settings, 'profiles_only' => true]);
            if (! isset($profiles['professions'])) {
                $this->save($task, fn () => $this->snapshots->write($run->id, 'checkpoint:'.$task->id,
                    ['stage' => 'spatial', 'search_report' => $profiles, 'spatial' => []]), false, ['stage' => 'spatial']);

                return;
            }
            $this->save($task, function () use ($run, $task, $context, $profiles): void {
                foreach ($profiles['professions'] ?? [] as $profession) {
                    foreach ($profiles['levels'] ?? [] as $level) {
                        $this->task($run->id, $task->task_key.':'.$profession.':'.$level, 'analyze_profile',
                            [...$context, 'parent_task_id' => $task->id, 'profession' => $profession, 'level' => $level]);
                    }
                }
                $this->snapshots->write($run->id, 'checkpoint:'.$task->id, ['stage' => 'merge', 'after_profile' => 0, 'summary' => null,
                    'uncertainty' => ($profiles['sampled'] ?? false) ? ['profile_sample'] : []]);
            }, false, ['stage' => 'profiles'], TaskStatus::BLOCKED);

            return;
        }
        if ($checkpoint['stage'] === 'merge') {
            $summary = $checkpoint['summary'];
            $afterProfile = $checkpoint['after_profile'];
            do {
                $next = $run->tasks()->where('context->parent_task_id', $task->id)->where('id', '>', $afterProfile)->orderBy('id')->first();
                if ($next === null) {
                    break;
                }
                if ($next->status !== TaskStatus::COMPLETED) {
                    throw new \LogicException('Profil nie został ukończony.');
                }
                $summary = app(ProfileReports::class)->append($summary, $this->snapshots->read($run->id, 'result:'.$next->id));
                $afterProfile = $next->id;
            } while ($this->hasJobBudget());
            if ($next !== null) {
                $this->save($task, fn () => $this->snapshots->write($run->id, 'checkpoint:'.$task->id,
                    ['stage' => 'merge', 'after_profile' => $afterProfile, 'summary' => $summary, 'uncertainty' => $checkpoint['uncertainty'] ?? []]), false, ['stage' => 'merge', 'profiles' => $summary['profiles_done']]);

                return;
            }
            $report = app(ProfileReports::class)->finish($summary);
            $report['uncertainty'] = array_values(array_unique([...$report['uncertainty'], ...($checkpoint['uncertainty'] ?? [])]));
            $checkpoint = ['stage' => 'spatial', 'search_report' => $report, 'spatial' => []];
            if (! $this->hasJobBudget()) {
                $this->save($task, fn () => $this->snapshots->write($run->id, 'checkpoint:'.$task->id, $checkpoint), false, ['stage' => 'spatial']);

                return;
            }
        }
        $result = $checkpoint['search_report'];
        $dialogs = $world->relatedDialogs($context['quest_id']);
        $spatialCheckpoint = $checkpoint['spatial'] ?? [];
        do {
            $spatial = app(SpatialAudit::class)->inspect($world, $context['quest_id'], $dialogs, $settings, $spatialCheckpoint);
            $spatialCheckpoint = $spatial['checkpoint'] ?? [];
        } while (($spatial['paused'] ?? false) && $this->hasJobBudget());
        if ($spatial['paused'] ?? false) {
            $this->save($task, fn () => $this->snapshots->write($run->id, 'checkpoint:'.$task->id, ['stage' => 'spatial', 'search_report' => $result, 'spatial' => $spatial['checkpoint']]), false, ['stage' => 'spatial', 'probes' => count($spatial['checkpoint']['probes'])]);

            return;
        }
        $exchange = app(ExchangeRiskAudit::class)->inspect($world, $context['quest_id'], $dialogs);
        $result['issues'] = [...$result['issues'], ...$spatial['issues'], ...$exchange['issues']];
        $result['uncertainty'] = array_values(array_unique([...$result['uncertainty'], ...$spatial['uncertainty'], ...$exchange['uncertainty'], ...($scope['uncertainty'] ?? [])]));
        if ($result['uncertainty'] !== [] && $result['status'] === 'analyzed') {
            $result['status'] = 'conditional';
            $result['complete'] = false;
        }
        if ($context['variant'] === 'audit') {
            $result = app(QuestSafetyService::class)->withMaps($world, $result);
        }
        $this->save($task, function () use ($run, $task, $result, $context, $dialogs, $snapshot, $scope): void {
            if ($context['variant'] === 'audit' && ! app(QuestSafetyService::class)->persist($this->connection($run->world), $context['quest_id'], $run->source_hash, $run->config_hash, $dialogs, $result, $this->provenance($snapshot, $scope))) {
                throw ValidationException::withMessages(['snapshot' => 'Raport dotyczy nieaktualnych danych.']);
            }
            $this->snapshots->write($run->id, 'result:'.$task->id, $result);
            $run->parts()->where('part_key', 'checkpoint:'.$task->id)->delete();
        });
    }

    private function analyzeProfile(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $context = $task->context;
        $scope = $this->snapshots->read($run->id, 'scope:'.$context['parent_task_id']);
        $this->snapshots->releaseWorld();
        $world = $this->snapshots->scopedWorld($run->snapshot_id, $scope['data'], $scope['geometry']);
        $checkpoint = $this->snapshots->read($run->id, 'checkpoint:'.$task->id) ?? [];
        $settings = [...config('quest_safety', []), 'checkpointed' => true, 'max_seconds' => config('quest_safety.max_total_seconds', 300),
            'professions' => [$context['profession']], 'levels' => [$context['level']]];
        do {
            $result = app(QuestSafetyAnalyzer::class)->analyze($world, $context['quest_id'], $settings, [], $checkpoint);
            $checkpoint = $result['checkpoint'] ?? [];
        } while (($result['paused'] ?? false) && $this->hasJobBudget());
        if ($result['paused'] ?? false) {
            $this->save($task, fn () => $this->snapshots->write($run->id, 'checkpoint:'.$task->id, $result['checkpoint']), false, $result['metrics']);

            return;
        }
        $this->save($task, function () use ($run, $task, $result): void {
            $this->snapshots->write($run->id, 'result:'.$task->id, $result);
            $run->parts()->where('part_key', 'checkpoint:'.$task->id)->delete();
        });
    }

    private function compareRepair(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $plan = QuestRepairPlan::query()->findOrFail($run->context['plan_id']);
        $questId = $task->context['quest_id'];
        $pair = [];
        foreach (['before', 'after'] as $variant) {
            $id = $run->tasks()->where('task_key', $variant.':'.$questId)->where('status', TaskStatus::COMPLETED)->value('id');
            $pair[$variant] = $this->snapshots->read($run->id, 'result:'.$id);
        }
        $comparison = app(RepairWorkflow::class)->compareBatchedReports($plan, $questId, $pair['before'], $pair['after']);
        $this->save($task, fn () => $this->snapshots->write($run->id, 'result:'.$task->id, $comparison));
    }

    private function finishRepair(QuestAuditBatch $run, QuestAuditTask $task): void
    {
        $plan = QuestRepairPlan::query()->findOrFail($run->context['plan_id']);
        if ($plan->revision !== (int) $run->context['plan_revision'] || $plan->status !== 'testing') {
            $this->stale($run, 'Plan został zmieniony.');

            return;
        }
        $this->snapshots->assertCurrent($this->connection($run->world), $run->snapshot);
        $results = [];
        foreach ($run->tasks()->where('kind', 'repair_compare')->get() as $analysis) {
            $results[$analysis->context['quest_id']] = $this->snapshots->read($run->id, 'result:'.$analysis->id);
        }
        $projection = $this->snapshots->read($run->id, 'repair-projection');
        $this->save($task, function () use ($plan, $run, $results, $projection): void {
            app(RepairWorkflow::class)->finishBatchedSimulation($plan, $results, $projection, $run->id);
        });
    }

    public function advance(string $id): void
    {
        if (! QuestAuditSettings::enabled()) {
            return;
        }

        $run = QuestAuditBatch::query()->find($id);
        if ($run === null || $run->isTerminal()) {
            return;
        }
        $snapshot = $run->kind === 'snapshot' ? $run : $run->snapshot;
        $obsolete = $snapshot !== null && ($run->kind !== 'audit' || $snapshot->status !== BatchStatus::READY) && ! $this->snapshots->isCurrent($this->connection($run->world), $snapshot);
        $completed = DB::transaction(function () use ($id, $obsolete): bool {
            $run = QuestAuditBatch::query()->whereKey($id)->lockForUpdate()->first();
            if ($run === null || $run->isTerminal()) {
                return false;
            }
            if ($obsolete) {
                $this->stale($run, 'Dane świata uległy zmianie. Zleć nowy audyt.');

                return false;
            }
            $tasks = fn () => QuestAuditTask::query()->where('batch_id', $id);
            if ($run->status === BatchStatus::WAITING_SNAPSHOT) {
                $snapshot = $run->snapshot;
                if ($snapshot !== null && $snapshot->status === BatchStatus::READY) {
                    $tasks()->where('kind', 'prepare')->where('status', TaskStatus::BLOCKED)->update(['status' => TaskStatus::PENDING]);
                } elseif ($snapshot !== null && in_array($snapshot->status, [BatchStatus::STALE, BatchStatus::CANCELLED], true)) {
                    $this->stale($run, 'Snapshot został unieważniony. Zleć nowy audyt.');

                    return false;
                }
            }
            $finishedProfiles = $tasks()->where('kind', 'analyze_profile')->toBase()
                ->select('context->parent_task_id as parent_id')
                ->groupBy('parent_id')->havingRaw('SUM(CASE WHEN status = ? THEN 0 ELSE 1 END) = 0', [TaskStatus::COMPLETED->value])->pluck('parent_id');
            if ($finishedProfiles->isNotEmpty()) {
                $tasks()->where('kind', 'analyze')->where('status', TaskStatus::BLOCKED)->whereIn('id', $finishedProfiles)->update(['status' => TaskStatus::PENDING]);
            }
            if ($run->kind === 'snapshot') {
                if (! $tasks()->where('kind', 'snapshot_read')->where('status', '!=', TaskStatus::COMPLETED)->exists()) {
                    $tasks()->where('kind', 'snapshot_verify')->where('status', TaskStatus::BLOCKED)->update(['status' => TaskStatus::PENDING]);
                }
                if (! $tasks()->whereIn('kind', ['snapshot_read', 'snapshot_verify'])->where('status', '!=', TaskStatus::COMPLETED)->exists()) {
                    $tasks()->where('kind', 'snapshot_finish')->where('status', TaskStatus::BLOCKED)->update(['status' => TaskStatus::PENDING]);
                }
            } elseif ($run->kind === 'repair') {
                foreach ($tasks()->where('kind', 'repair_compare')->where('status', TaskStatus::BLOCKED)->get() as $comparison) {
                    $questId = $comparison->context['quest_id'];
                    if ($tasks()->whereIn('task_key', ['before:'.$questId, 'after:'.$questId])->where('status', TaskStatus::COMPLETED)->count() === 2) {
                        $tasks()->whereKey($comparison->id)->where('status', TaskStatus::BLOCKED)->update(['status' => TaskStatus::PENDING]);
                    }
                }
                if (! $tasks()->whereIn('kind', ['prepare', 'analyze', 'repair_compare'])->where('status', '!=', TaskStatus::COMPLETED)->exists()) {
                    $tasks()->where('kind', 'repair_finish')->where('status', TaskStatus::BLOCKED)->update(['status' => TaskStatus::PENDING]);
                }
            }
            if (! $tasks()->where('status', '!=', TaskStatus::COMPLETED)->exists()) {
                $run->update(['status' => BatchStatus::COMPLETED, 'active_key' => null, 'finished_at' => now()]);

                return true;
            }
            if ($tasks()->where('status', TaskStatus::FAILED)->exists()) {
                $run->update(['status' => BatchStatus::FAILED]);
            }

            return false;
        }, 3);
        // Reports are already published in the world database; working parts of a finished audit are never read again.
        if ($completed && in_array($run->kind, ['audit', 'repair'], true)) {
            $this->purgeParts($id);
        }
    }

    private function stale(QuestAuditBatch $run, string $reason): void
    {
        $changed = DB::transaction(function () use ($run, $reason): bool {
            $current = QuestAuditBatch::query()->whereKey($run->id)->lockForUpdate()->first();
            if ($current === null || $current->isTerminal()) {
                return false;
            }
            $current->update(['status' => BatchStatus::STALE, 'active_key' => null, 'error' => $reason, 'finished_at' => now()]);
            $current->tasks()->where('status', '!=', TaskStatus::COMPLETED)->update(['status' => TaskStatus::CANCELLED, 'token' => null, 'lease_until' => null]);
            if ($run->kind === 'repair') {
                app(RepairWorkflow::class)->failed($run->context['plan_id'], $run->context['plan_revision']);
            }

            return true;
        }, 3);
        // A stale batch can never be resumed, so its checkpoints and snapshot pages are dead weight.
        if ($changed) {
            $this->purgeParts($run->id);
        }
    }

    /** Delete in small chunks: snapshot pages are megabytes each and one huge DELETE would bloat undo logs. */
    private function purgeParts(string $batch): void
    {
        do {
            $ids = QuestAuditPart::query()->where('batch_id', $batch)->orderBy('id')->limit(50)->pluck('id');
            if ($ids->isNotEmpty()) {
                QuestAuditPart::query()->whereKey($ids)->delete();
            }
        } while ($ids->count() === 50);
    }

    public function fail(int $id, string $token, string $error, bool $retry = true): void
    {
        $task = QuestAuditTask::query()->find($id);
        if ($task === null || $task->token !== $token || ! in_array($task->status, [TaskStatus::RUNNING, TaskStatus::QUEUED], true)) {
            return;
        }
        QuestAuditTask::query()->whereKey($id)->where('token', $token)->update(['status' => $retry && $task->attempts < 3 ? TaskStatus::PENDING : TaskStatus::FAILED, 'token' => null, 'lease_until' => null, 'error' => mb_substr($error, 0, 5000)]);
        $this->advance($task->batch_id);
    }

    public function resume(string $id, bool $manual = false): void
    {
        if (! QuestAuditSettings::enabled()) {
            return;
        }

        $run = QuestAuditBatch::query()->findOrFail($id);
        if ($run->isTerminal()) {
            return;
        }
        if ($manual) {
            $run->tasks()->where('status', TaskStatus::FAILED)->update(['status' => TaskStatus::PENDING, 'attempts' => 0, 'token' => null]);
            QuestAuditBatch::query()->whereKey($id)->where('status', BatchStatus::FAILED)->update(['status' => BatchStatus::PENDING]);
        }
        $this->advance($id);
        $this->dispatch($id);
    }

    public function recover(): void
    {
        if (! QuestAuditSettings::enabled()) {
            return;
        }

        foreach (QuestAuditTask::query()->where('status', TaskStatus::RUNNING)->where('lease_until', '<', now())->limit(100)->get() as $task) {
            try {
                $this->fail($task->id, $task->token, 'Przerwano workera; wznowiono od ostatniego checkpointu.');
            } catch (Throwable $e) {
                report($e);
            }
        }
        QuestAuditTask::query()->where('status', TaskStatus::QUEUED)->where('dispatched_at', '<', now()->subMinutes(5))->update(['status' => TaskStatus::PENDING, 'token' => null]);
        foreach (QuestAuditBatch::query()->whereNotIn('status', BatchStatus::terminal())->orderBy('updated_at')->orderBy('id')->limit(100)->pluck('id') as $id) {
            try {
                $this->advance($id);
            } catch (Throwable $e) {
                report($e);
            } finally {
                QuestAuditBatch::query()->whereKey($id)->update(['updated_at' => now()]);
            }
        }
        $this->dispatch();
    }

    /** Superseded snapshots are pruned early, so finished audits may outlive the snapshot they used. */
    public function snapshotProgress(?string $id): ?array
    {
        return $id !== null && QuestAuditBatch::query()->whereKey($id)->exists() ? $this->progress($id) : null;
    }

    public function progress(string $id): array
    {
        $run = QuestAuditBatch::query()->findOrFail($id);
        $counts = $run->tasks()->toBase()->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->map(fn ($count) => (int) $count);
        $total = $counts->sum();
        // Large audits have tens of thousands of tasks; ship only the interesting ones (failed and in-flight first) to keep the page and polling light.
        $tasks = $run->tasks()->select(['id', 'task_key', 'kind', 'status', 'cursor', 'attempts', 'error'])
            ->orderByRaw('CASE status WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 WHEN ? THEN 3 ELSE 4 END', [TaskStatus::FAILED->value, TaskStatus::RUNNING->value, TaskStatus::QUEUED->value, TaskStatus::PENDING->value])
            ->orderBy('id')->limit(self::PROGRESS_TASK_LIMIT)->get();

        return ['id' => $id, 'world' => $run->world, 'kind' => $run->kind, 'status' => $run->status->value, 'error' => $run->error, 'snapshot_id' => $run->snapshot_id,
            'done' => $counts->get(TaskStatus::COMPLETED->value, 0), 'total' => $total, 'failed' => $counts->get(TaskStatus::FAILED->value, 0),
            'tasks' => $tasks->map(fn (QuestAuditTask $t) => [...$t->toArray(), 'cursor' => $t->cursor ?? []])->all(), 'tasks_hidden' => max(0, $total - $tasks->count())];
    }

    /** The newest audit whose results still describe the world; invalidated and cancelled runs are history. */
    private function currentAudit(string $world): ?string
    {
        return QuestAuditBatch::query()->where('world', $world)->where('kind', 'audit')->whereNotIn('status', [BatchStatus::STALE, BatchStatus::CANCELLED])->latest('created_at')->orderByDesc('id')->value('id');
    }

    /** Only the current world audit matters; repair simulations show their own progress on the plan page. */
    public function latest(string $world): array
    {
        return QuestAuditBatch::query()->whereKey($this->currentAudit($world))->get()->map(function (QuestAuditBatch $run): array {
            $progress = $this->progress($run->id);
            $progress['snapshot'] = $this->snapshotProgress($run->snapshot_id);

            return $progress;
        })->all();
    }

    public function prune(): void
    {
        $referenced = QuestAuditBatch::query()->whereNotIn('status', BatchStatus::terminal())->whereNotNull('snapshot_id')->pluck('snapshot_id')->all();
        $latest = QuestAuditBatch::query()->where('kind', 'snapshot')->where('status', BatchStatus::READY)->toBase()->selectRaw('MAX(created_at) as latest, world')->groupBy('world')->get();
        $protected = [];
        foreach ($latest as $row) {
            $protected = [...$protected, ...QuestAuditBatch::query()->where('world', $row->world)->where('kind', 'snapshot')->where('created_at', $row->latest)->where('status', BatchStatus::READY)->pluck('id')];
        }
        $currentAudits = QuestAuditBatch::query()->where('kind', 'audit')->distinct()->pluck('world')->map(fn (string $world) => $this->currentAudit($world))->filter()->values()->all();
        $terminalCutoff = now()->subHours((int) config('quest_audit.terminal_retention_hours', 24));
        $snapshotCutoff = now()->subHours((int) config('quest_audit.superseded_snapshot_retention_hours', 1));
        do {
            $ids = QuestAuditBatch::query()->whereIn('status', BatchStatus::terminal())->whereNotIn('id', [...$referenced, ...$protected, ...$currentAudits])
                ->where(fn ($query) => $query->where('created_at', '<', $terminalCutoff)
                    ->orWhere(fn ($query) => $query->where('kind', 'snapshot')->where('created_at', '<', $snapshotCutoff))
                    ->orWhere('kind', 'audit'))
                ->orderBy('created_at')->limit(20)->pluck('id');
            foreach ($ids as $id) {
                $this->purgeParts($id);
                QuestAuditBatch::query()->whereKey($id)->delete();
            }
        } while ($ids->count() === 20);
    }
}
