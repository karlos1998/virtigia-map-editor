<?php

namespace App\Services\QuestSafety;

use App\Jobs\ProcessQuestAuditTask;
use App\Models\QuestRepairPlan;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuditBatches
{
    private const TERMINAL = ['completed', 'ready', 'stale', 'cancelled'];

    private float $jobStartedAt = 0.0;

    public function __construct(private readonly SnapshotRepository $snapshots, private readonly WorldTemplateConnectionResolver $resolver) {}

    /** A scheduled scan is redundant when the last full audit already covers this exact world version and configuration. */
    public function isUpToDate(string $world): bool
    {
        $last = DB::table('quest_audit_batches')->where('world', $world)->where('kind', 'audit')->whereNotIn('status', ['stale', 'cancelled'])
            ->latest('created_at')->limit(20)->get()
            ->first(fn (object $run): bool => (json_decode($run->context, true, flags: JSON_THROW_ON_ERROR)['quest_id'] ?? null) === null);
        if ($last === null || $last->status !== 'completed' || $last->snapshot_id === null
            || $last->config_hash !== app(QuestSafetyService::class)->configHash() || (int) $last->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            return false;
        }
        $snapshot = DB::table('quest_audit_batches')->find($last->snapshot_id);
        if ($snapshot === null) {
            return false;
        }
        $connection = $this->connection($world);

        return (int) $last->source_sequence === $this->snapshots->sequence($connection)
            && (json_decode($snapshot->context, true, flags: JSON_THROW_ON_ERROR)['epoch'] ?? null) === $this->snapshots->epoch($connection);
    }

    /** Resumable stages keep working in memory until this budget is spent, so a checkpoint is written once per job rather than once per slice. */
    private function hasJobBudget(): bool
    {
        return microtime(true) - $this->jobStartedAt < (float) config('quest_audit.job_budget_seconds', 20);
    }

    public function connection(string $world): Connection
    {
        $name = $this->resolver->connectionNameFor($world);
        abort_if($name === null, 404);

        return DB::connection($name);
    }

    private function create(string $world, string $kind, string $key, array $context): object
    {
        $id = (string) Str::uuid();
        DB::table('quest_audit_batches')->insertOrIgnore(['id' => $id, 'world' => $world, 'kind' => $kind, 'active_key' => $key, 'status' => 'pending', 'context' => json_encode($context, JSON_THROW_ON_ERROR), 'config_hash' => app(QuestSafetyService::class)->configHash(), 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'created_at' => now(), 'updated_at' => now()]);

        $run = DB::table('quest_audit_batches')->where('active_key', $key)->first();
        if ($run->config_hash !== app(QuestSafetyService::class)->configHash() || (int) $run->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            $this->stale($run, 'Zmieniono konfigurację lub wersję audytora.');

            return $this->create($world, $kind, $key, $context);
        }

        return $run;
    }

    public function startAudit(string $world, ?int $quest = null, bool $force = false): object
    {
        $run = DB::transaction(function () use ($world, $quest, $force): object {
            $run = $this->create($world, 'audit', 'audit:'.$world.':'.($quest ?? 'all'), ['quest_id' => $quest, 'force' => $force]);
            $this->task($run->id, 'prepare', 'prepare');

            return $run;
        });
        $this->dispatch($run->id);

        return $run;
    }

    public function startRepair(QuestRepairPlan $plan): object
    {
        $run = DB::transaction(function () use ($plan): object {
            $run = $this->create($plan->world, 'repair', 'repair:'.$plan->id.':'.$plan->revision, ['plan_id' => $plan->id, 'plan_revision' => $plan->revision]);
            $this->task($run->id, 'prepare', 'prepare');

            return $run;
        });
        $this->dispatch($run->id);

        return $run;
    }

    private function task(string $run, string $key, string $kind, array $context = [], string $status = 'pending'): void
    {
        DB::table('quest_audit_tasks')->insertOrIgnore(['batch_id' => $run, 'task_key' => $key, 'kind' => $kind, 'context' => json_encode($context, JSON_THROW_ON_ERROR), 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function dispatch(?string $run = null): void
    {
        // A bounded dispatcher is also an outbox recovery path if the worker dies after SQL commit.
        $ids = DB::table('quest_audit_tasks')->where('status', 'pending')->when($run, fn ($q) => $q->where('batch_id', $run))->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            $token = (string) Str::uuid();
            $claimed = DB::table('quest_audit_tasks')->where('id', $id)->where('status', 'pending')->update(['status' => 'queued', 'token' => $token, 'dispatched_at' => now(), 'updated_at' => now()]);
            if ($claimed) {
                ProcessQuestAuditTask::dispatch($id, $token)->onConnection('quest-audits')->onQueue('quest-audits');
            }
        }
    }

    public function process(int $id, string $token): void
    {
        $this->jobStartedAt = microtime(true);
        $task = DB::transaction(function () use ($id, $token): ?object {
            $batchId = DB::table('quest_audit_tasks')->where('id', $id)->value('batch_id');
            $run = DB::table('quest_audit_batches')->where('id', $batchId)->lockForUpdate()->first();
            if ($run === null || in_array($run->status, ['completed', 'ready', 'stale', 'cancelled'], true)) {
                return null;
            }
            $task = DB::table('quest_audit_tasks')->where('id', $id)->lockForUpdate()->first();
            if ($task === null || $task->token !== $token || $task->status !== 'queued') {
                return null;
            }
            DB::table('quest_audit_tasks')->where('id', $id)->update(['status' => 'running', 'attempts' => $task->attempts + 1, 'lease_until' => now()->addSeconds(75), 'updated_at' => now()]);

            return DB::table('quest_audit_tasks')->find($id);
        }, 3);
        if ($task === null) {
            return;
        }
        $run = DB::table('quest_audit_batches')->find($task->batch_id);
        try {
            if ($run->config_hash !== app(QuestSafetyService::class)->configHash() || (int) $run->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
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
            $snapshot = $run->kind === 'snapshot' ? $run : ($run->snapshot_id ? DB::table('quest_audit_batches')->find($run->snapshot_id) : null);
            if ($snapshot !== null && ($run->kind !== 'audit' || $snapshot->status !== 'ready') && ! $this->snapshots->isCurrent($this->connection($run->world), $snapshot)) {
                $this->stale($run, 'Dane świata uległy zmianie.');
            } else {
                $this->fail($task->id, $token, implode(' ', \Illuminate\Support\Arr::flatten($e->errors())), false);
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
    private function save(object $task, callable $write, bool $done = true, ?array $cursor = null, ?string $status = null): bool
    {
        return DB::transaction(function () use ($task, $write, $done, $cursor, $status): bool {
            $run = DB::table('quest_audit_batches')->where('id', $task->batch_id)->lockForUpdate()->first();
            $row = DB::table('quest_audit_tasks')->where('id', $task->id)->lockForUpdate()->first();
            if ($run === null || in_array($run->status, ['completed', 'ready', 'stale', 'cancelled'], true) || $row === null || $row->token !== $task->token || $row->status !== 'running' || ($row->lease_until !== null && now()->greaterThan($row->lease_until))) {
                return false;
            }
            $write();
            DB::table('quest_audit_tasks')->where('id', $task->id)->update(['status' => $status ?? ($done ? 'completed' : 'pending'), 'cursor' => $cursor === null ? $row->cursor : json_encode($cursor, JSON_THROW_ON_ERROR), 'lease_until' => null, 'token' => null, 'error' => null, 'attempts' => 0, 'updated_at' => now()]);

            return true;
        }, 3);
    }

    private function prepare(object $run, object $task): void
    {
        $context = json_decode($run->context, true, flags: JSON_THROW_ON_ERROR);
        $connection = $this->connection($run->world);
        $sequence = $this->snapshots->sequence($connection);
        $snapshot = DB::table('quest_audit_batches')->where('world', $run->world)->where('kind', 'snapshot')->where('status', 'ready')->where('source_sequence', $sequence)->where('context->epoch', $this->snapshots->epoch($connection))->where('config_hash', $run->config_hash)->where('analyzer_version', $run->analyzer_version)->latest('created_at')->first();
        if ($snapshot === null) {
            $snapshot = DB::transaction(function () use ($run, $connection): object {
                $snapshot = $this->create($run->world, 'snapshot', 'snapshot:'.$run->world, []);
                if (! DB::table('quest_audit_tasks')->where('batch_id', $snapshot->id)->exists()) {
                    $meta = $this->snapshots->initialize($connection);
                    DB::table('quest_audit_batches')->where('id', $snapshot->id)->update(['source_sequence' => $meta['sequence'], 'context' => json_encode($meta, JSON_THROW_ON_ERROR), 'status' => 'capturing']);
                    foreach ($meta['tables'] as $name => $descriptor) {
                        $this->task($snapshot->id, 'read:'.$name, 'snapshot_read', $descriptor);
                        $this->task($snapshot->id, 'verify:'.$name, 'snapshot_verify', $descriptor, 'blocked');
                    }
                    $this->task($snapshot->id, 'snapshot-finish', 'snapshot_finish', [], 'blocked');
                }

                return DB::table('quest_audit_batches')->find($snapshot->id);
            });
            DB::table('quest_audit_batches')->where('id', $run->id)->update(['snapshot_id' => $snapshot->id, 'status' => 'waiting_snapshot']);
            $this->save($task, fn () => null, false);
            DB::table('quest_audit_tasks')->where('id', $task->id)->where('status', 'pending')->update(['status' => 'blocked']);
            $this->dispatch($snapshot->id);

            return;
        }
        $connection->transaction(function () use ($connection, $snapshot, $run): void {
            $connection->table('quest_safety_state')->where('id', 1)->lockForUpdate()->first();
            $this->snapshots->assertCurrent($connection, $snapshot);
            $connection->table('quest_safety_state')->where('id', 1)->update(['source_hash' => $snapshot->source_hash, 'config_hash' => $run->config_hash, 'analyzer_version' => $run->analyzer_version, 'is_dirty' => false, 'requested_at' => now()]);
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
                DB::table('quest_audit_batches')->where('id', $run->id)->update(['snapshot_id' => $snapshot->id, 'source_sequence' => $snapshot->source_sequence, 'source_hash' => $snapshot->source_hash, 'status' => 'analyzing']);
                $this->snapshots->write($run->id, 'repair-projection', ['changes' => $projection['changes'], 'operations_hash' => hash('sha256', json_encode($operations, JSON_THROW_ON_ERROR))]);
                foreach (array_keys($quests) as $quest) {
                    foreach (['before', 'after'] as $variant) {
                        $this->task($run->id, $variant.':'.$quest, 'analyze', ['quest_id' => $quest, 'variant' => $variant]);
                    }
                    $this->task($run->id, 'compare:'.$quest, 'repair_compare', ['quest_id' => $quest], 'blocked');
                }
                $this->task($run->id, 'repair-finish', 'repair_finish', [], 'blocked');
            });
        } else {
            $this->save($task, function () use ($run, $snapshot, $context): void {
                DB::table('quest_audit_batches')->where('id', $run->id)->update(['snapshot_id' => $snapshot->id, 'source_sequence' => $snapshot->source_sequence, 'source_hash' => $snapshot->source_hash, 'status' => 'analyzing']);
                foreach (DB::table('quest_audit_parts')->where('batch_id', $snapshot->id)->where('part_key', 'table:quests')->orderBy('ordinal')->cursor() as $part) {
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

    private function planQuest(object $run, object $task): void
    {
        $context = json_decode($task->context, true, flags: JSON_THROW_ON_ERROR);
        $runContext = json_decode($run->context, true, flags: JSON_THROW_ON_ERROR);
        $scope = app(QuestDependencies::class)->scope($this->snapshots->world($run->snapshot_id), $context['quest_id']);
        $snapshot = DB::table('quest_audit_batches')->find($run->snapshot_id);
        $provenance = $this->provenance($snapshot, $scope);
        $this->save($task, function () use ($run, $context, $runContext, $scope, $provenance): void {
            if (! ($runContext['force'] ?? false) && app(QuestSafetyService::class)->reuse($this->connection($run->world), $context['quest_id'], $run->source_hash, $run->config_hash, $provenance)) {
                return;
            }
            $this->task($run->id, 'audit:'.$context['quest_id'], 'analyze', [...$context, 'variant' => 'audit', 'dependency_hash' => $scope['hash']]);
        }, true, ['decision' => 'dependency_check', 'dependency_hash' => $scope['hash']]);
    }

    private function provenance(object $snapshot, array $scope): array
    {
        $context = json_decode($snapshot->context, true, flags: JSON_THROW_ON_ERROR);

        return ['dependency_hash' => $scope['hash'], 'dependencies' => $scope['keys'], 'source_sequence' => (int) $snapshot->source_sequence, 'world_epoch' => $context['epoch'] ?? null];
    }

    private function capture(object $run, object $task): void
    {
        $connection = $this->connection($run->world);
        $this->snapshots->assertCurrent($connection, $run);
        $descriptor = json_decode($task->context, true, flags: JSON_THROW_ON_ERROR);
        $cursor = json_decode($task->cursor ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $page = $this->snapshots->page($connection, $descriptor, $cursor);
        if ($page['rows'] === [] && ($cursor['rows'] ?? 0) < $descriptor['count']) {
            throw ValidationException::withMessages(['snapshot' => 'Liczba rekordów snapshotu zmieniła się.']);
        }
        $this->snapshots->assertCurrent($connection, $run);
        $done = $page['cursor']['rows'] >= $descriptor['count'];
        $this->save($task, function () use ($run, $descriptor, $cursor, $page): void {
            DB::table('quest_audit_parts')->updateOrInsert(['batch_id' => $run->id, 'part_key' => 'table:'.$descriptor['table'], 'ordinal' => (int) ($cursor['page'] ?? 0)], ['payload' => $page['json'], 'hash' => hash('sha256', $page['json']), 'bytes' => strlen($page['json']), 'meta' => json_encode(['cursor' => $cursor, 'count' => count($page['rows'])], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        }, $done, $page['cursor']);
    }

    private function verify(object $run, object $task): void
    {
        $connection = $this->connection($run->world);
        $this->snapshots->assertCurrent($connection, $run);
        $descriptor = json_decode($task->context, true, flags: JSON_THROW_ON_ERROR);
        $cursor = json_decode($task->cursor ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $ordinal = (int) ($cursor['page'] ?? 0);
        $part = DB::table('quest_audit_parts')->where('batch_id', $run->id)->where('part_key', 'table:'.$descriptor['table'])->where('ordinal', $ordinal)->first();
        if ($part === null) {
            $this->save($task, fn () => null);

            return;
        }
        $meta = json_decode($part->meta, true, flags: JSON_THROW_ON_ERROR);
        $page = $this->snapshots->page($connection, $descriptor, $meta['cursor']);
        if (! hash_equals($part->hash, hash('sha256', $page['json']))) {
            $this->stale($run, 'Zawartość tabeli '.$descriptor['table'].' zmieniła się podczas weryfikacji.');

            return;
        }
        $this->save($task, fn () => null, $page['cursor']['rows'] >= $descriptor['count'], ['page' => $ordinal + 1, 'rows' => $page['cursor']['rows']]);
    }

    private function finishSnapshot(object $run, object $task): void
    {
        $connection = $this->connection($run->world);
        $context = json_decode($run->context, true, flags: JSON_THROW_ON_ERROR);
        $connection->transaction(function () use ($run, $task, $connection, $context): void {
            $connection->table('quest_safety_state')->where('id', 1)->lockForUpdate()->first();
            $this->snapshots->assertCurrent($connection, $run);
            foreach (WorldLoader::TABLES as $table) {
                $present = $connection->getSchemaBuilder()->hasTable($table);
                if ($present !== isset($context['tables'][$table]) || ($present && $connection->getSchemaBuilder()->getColumnListing($table) !== $context['tables'][$table]['columns'])) {
                    throw ValidationException::withMessages(['snapshot' => 'Schemat świata uległ zmianie podczas snapshotu.']);
                }
            }
            $hash = hash_init('sha256');
            hash_update($hash, json_encode([$context['tables'], $context['missing'], $context['default_respawn']], JSON_THROW_ON_ERROR));
            foreach (DB::table('quest_audit_parts')->where('batch_id', $run->id)->select(['part_key', 'ordinal', 'hash'])->orderBy('part_key')->orderBy('ordinal')->cursor() as $part) {
                hash_update($hash, $part->part_key.':'.$part->ordinal.':'.$part->hash);
            }
            $fingerprint = hash_final($hash);
            $saved = $this->save($task, function () use ($run, $fingerprint): void {
                DB::table('quest_audit_batches')->where('id', $run->id)->update(['source_hash' => $fingerprint, 'status' => 'ready', 'active_key' => null, 'finished_at' => now(), 'updated_at' => now()]);
            });
            if ($saved) {
                $connection->table('quest_safety_state')->where('id', 1)->update(['source_hash' => $fingerprint, 'config_hash' => $run->config_hash, 'analyzer_version' => $run->analyzer_version, 'is_dirty' => false, 'requested_at' => now()]);
            }
        });
        foreach (DB::table('quest_audit_batches')->where('snapshot_id', $run->id)->where('status', 'waiting_snapshot')->pluck('id') as $id) {
            $this->advance($id);
            $this->dispatch($id);
        }
    }

    private function analyze(object $run, object $task): void
    {
        $snapshot = DB::table('quest_audit_batches')->find($run->snapshot_id);
        if ($run->kind !== 'audit') {
            $this->snapshots->assertCurrent($this->connection($run->world), $snapshot);
        }
        $context = json_decode($task->context, true, flags: JSON_THROW_ON_ERROR);
        $checkpoint = $this->snapshots->read($run->id, 'checkpoint:'.$task->id) ?? [];
        $scope = $this->snapshots->read($run->id, 'scope:'.$task->id);
        $settings = [...config('quest_safety', []), 'checkpointed' => true, 'max_seconds' => config('quest_safety.max_total_seconds', 300)];
        if ($scope === null) {
            $world = $this->snapshots->world($run->snapshot_id);
            if ($context['variant'] === 'after') {
                $runContext = json_decode($run->context, true, flags: JSON_THROW_ON_ERROR);
                $plan = QuestRepairPlan::query()->findOrFail($runContext['plan_id']);
                if ($plan->status !== 'testing' || $plan->revision !== (int) $runContext['plan_revision']) {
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
                $this->snapshots->write($run->id, 'checkpoint:'.$task->id, ['stage' => 'merge', 'after_profile' => 0, 'summary' => null]);
            }, false, ['stage' => 'profiles'], 'blocked');

            return;
        }
        if ($checkpoint['stage'] === 'merge') {
            $summary = $checkpoint['summary'];
            $afterProfile = $checkpoint['after_profile'];
            do {
                $next = DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('context->parent_task_id', $task->id)
                    ->where('id', '>', $afterProfile)->orderBy('id')->first();
                if ($next === null) {
                    break;
                }
                if ($next->status !== 'completed') {
                    throw new \LogicException('Profil nie został ukończony.');
                }
                $summary = app(ProfileReports::class)->append($summary, $this->snapshots->read($run->id, 'result:'.$next->id));
                $afterProfile = $next->id;
            } while ($this->hasJobBudget());
            if ($next !== null) {
                $this->save($task, fn () => $this->snapshots->write($run->id, 'checkpoint:'.$task->id,
                    ['stage' => 'merge', 'after_profile' => $afterProfile, 'summary' => $summary]), false, ['stage' => 'merge', 'profiles' => $summary['profiles_done']]);

                return;
            }
            $checkpoint = ['stage' => 'spatial', 'search_report' => app(ProfileReports::class)->finish($summary), 'spatial' => []];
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
            DB::table('quest_audit_parts')->where('batch_id', $run->id)->where('part_key', 'checkpoint:'.$task->id)->delete();
        });
    }

    private function analyzeProfile(object $run, object $task): void
    {
        $context = json_decode($task->context, true, flags: JSON_THROW_ON_ERROR);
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
            DB::table('quest_audit_parts')->where('batch_id', $run->id)->where('part_key', 'checkpoint:'.$task->id)->delete();
        });
    }

    private function compareRepair(object $run, object $task): void
    {
        $context = json_decode($run->context, true, flags: JSON_THROW_ON_ERROR);
        $plan = QuestRepairPlan::query()->findOrFail($context['plan_id']);
        $meta = json_decode($task->context, true, flags: JSON_THROW_ON_ERROR);
        $pair = [];
        foreach (['before', 'after'] as $variant) {
            $id = DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('task_key', $variant.':'.$meta['quest_id'])->where('status', 'completed')->value('id');
            $pair[$variant] = $this->snapshots->read($run->id, 'result:'.$id);
        }
        $comparison = app(RepairWorkflow::class)->compareBatchedReports($plan, $meta['quest_id'], $pair['before'], $pair['after']);
        $this->save($task, fn () => $this->snapshots->write($run->id, 'result:'.$task->id, $comparison));
    }

    private function finishRepair(object $run, object $task): void
    {
        $context = json_decode($run->context, true, flags: JSON_THROW_ON_ERROR);
        $plan = QuestRepairPlan::query()->findOrFail($context['plan_id']);
        if ($plan->revision !== (int) $context['plan_revision'] || $plan->status !== 'testing') {
            $this->stale($run, 'Plan został zmieniony.');

            return;
        }
        $snapshot = DB::table('quest_audit_batches')->find($run->snapshot_id);
        $this->snapshots->assertCurrent($this->connection($run->world), $snapshot);
        $results = [];
        foreach (DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('kind', 'repair_compare')->get() as $analysis) {
            $meta = json_decode($analysis->context, true, flags: JSON_THROW_ON_ERROR);
            $results[$meta['quest_id']] = $this->snapshots->read($run->id, 'result:'.$analysis->id);
        }
        $projection = $this->snapshots->read($run->id, 'repair-projection');
        $this->save($task, function () use ($plan, $run, $results, $projection): void {
            app(RepairWorkflow::class)->finishBatchedSimulation($plan, $results, $projection, $run->id);
        });
    }

    public function advance(string $id): void
    {
        $run = DB::table('quest_audit_batches')->find($id);
        if ($run === null || in_array($run->status, ['completed', 'ready', 'stale', 'cancelled'], true)) {
            return;
        }
        $snapshot = $run->kind === 'snapshot' ? $run : ($run->snapshot_id ? DB::table('quest_audit_batches')->find($run->snapshot_id) : null);
        $obsolete = $snapshot !== null && ($run->kind !== 'audit' || $snapshot->status !== 'ready') && ! $this->snapshots->isCurrent($this->connection($run->world), $snapshot);
        $completed = DB::transaction(function () use ($id, $obsolete): bool {
            $run = DB::table('quest_audit_batches')->where('id', $id)->lockForUpdate()->first();
            if ($run === null || in_array($run->status, self::TERMINAL, true)) {
                return false;
            }
            if ($obsolete) {
                $this->stale($run, 'Dane świata uległy zmianie. Zleć nowy audyt.');

                return false;
            }
            if ($run->status === 'waiting_snapshot') {
                $snapshot = DB::table('quest_audit_batches')->find($run->snapshot_id);
                if ($snapshot !== null && $snapshot->status === 'ready') {
                    DB::table('quest_audit_tasks')->where('batch_id', $id)->where('kind', 'prepare')->where('status', 'blocked')->update(['status' => 'pending', 'updated_at' => now()]);
                } elseif ($snapshot !== null && in_array($snapshot->status, ['stale', 'cancelled'], true)) {
                    $this->stale($run, 'Snapshot został unieważniony. Zleć nowy audyt.');

                    return false;
                }
            }
            $finishedProfiles = DB::table('quest_audit_tasks')->where('batch_id', $id)->where('kind', 'analyze_profile')
                ->select('context->parent_task_id as parent_id')
                ->groupBy('parent_id')->havingRaw('SUM(CASE WHEN status = ? THEN 0 ELSE 1 END) = 0', ['completed'])->pluck('parent_id');
            if ($finishedProfiles->isNotEmpty()) {
                DB::table('quest_audit_tasks')->where('batch_id', $id)->where('kind', 'analyze')->where('status', 'blocked')
                    ->whereIn('id', $finishedProfiles)->update(['status' => 'pending', 'updated_at' => now()]);
            }
            if ($run->kind === 'snapshot') {
                if (! DB::table('quest_audit_tasks')->where('batch_id', $id)->where('kind', 'snapshot_read')->where('status', '!=', 'completed')->exists()) {
                    DB::table('quest_audit_tasks')->where('batch_id', $id)->where('kind', 'snapshot_verify')->where('status', 'blocked')->update(['status' => 'pending', 'updated_at' => now()]);
                }
                if (! DB::table('quest_audit_tasks')->where('batch_id', $id)->whereIn('kind', ['snapshot_read', 'snapshot_verify'])->where('status', '!=', 'completed')->exists()) {
                    DB::table('quest_audit_tasks')->where('batch_id', $id)->where('kind', 'snapshot_finish')->where('status', 'blocked')->update(['status' => 'pending', 'updated_at' => now()]);
                }
            } elseif ($run->kind === 'repair') {
                foreach (DB::table('quest_audit_tasks')->where('batch_id', $id)->where('kind', 'repair_compare')->where('status', 'blocked')->get() as $comparison) {
                    $context = json_decode($comparison->context, true, flags: JSON_THROW_ON_ERROR);
                    if (DB::table('quest_audit_tasks')->where('batch_id', $id)->whereIn('task_key', ['before:'.$context['quest_id'], 'after:'.$context['quest_id']])->where('status', 'completed')->count() === 2) {
                        DB::table('quest_audit_tasks')->where('id', $comparison->id)->where('status', 'blocked')->update(['status' => 'pending', 'updated_at' => now()]);
                    }
                }
                if (! DB::table('quest_audit_tasks')->where('batch_id', $id)->whereIn('kind', ['prepare', 'analyze', 'repair_compare'])->where('status', '!=', 'completed')->exists()) {
                    DB::table('quest_audit_tasks')->where('batch_id', $id)->where('kind', 'repair_finish')->where('status', 'blocked')->update(['status' => 'pending', 'updated_at' => now()]);
                }
            }
            if (! DB::table('quest_audit_tasks')->where('batch_id', $id)->where('status', '!=', 'completed')->exists()) {
                DB::table('quest_audit_batches')->where('id', $id)->update(['status' => 'completed', 'active_key' => null, 'finished_at' => now(), 'updated_at' => now()]);

                return true;
            }
            if (DB::table('quest_audit_tasks')->where('batch_id', $id)->where('status', 'failed')->exists()) {
                DB::table('quest_audit_batches')->where('id', $id)->update(['status' => 'failed', 'updated_at' => now()]);
            }

            return false;
        }, 3);
        // Reports are already published in the world database; working parts of a finished audit are never read again.
        if ($completed && in_array($run->kind, ['audit', 'repair'], true)) {
            $this->purgeParts($id);
        }
    }

    private function stale(object $run, string $reason): void
    {
        $changed = DB::transaction(function () use ($run, $reason): bool {
            $current = DB::table('quest_audit_batches')->where('id', $run->id)->lockForUpdate()->first();
            if ($current === null || in_array($current->status, self::TERMINAL, true)) {
                return false;
            }
            DB::table('quest_audit_batches')->where('id', $run->id)->update(['status' => 'stale', 'active_key' => null, 'error' => $reason, 'finished_at' => now(), 'updated_at' => now()]);
            DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('status', '!=', 'completed')->update(['status' => 'cancelled', 'token' => null, 'lease_until' => null, 'updated_at' => now()]);
            if ($run->kind === 'repair') {
                $c = json_decode($run->context, true, flags: JSON_THROW_ON_ERROR);
                app(RepairWorkflow::class)->failed($c['plan_id'], $c['plan_revision']);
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
            $ids = DB::table('quest_audit_parts')->where('batch_id', $batch)->orderBy('id')->limit(50)->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('quest_audit_parts')->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === 50);
    }

    public function fail(int $id, string $token, string $error, bool $retry = true): void
    {
        $task = DB::table('quest_audit_tasks')->find($id);
        if ($task === null || $task->token !== $token || ! in_array($task->status, ['running', 'queued'], true)) {
            return;
        }
        DB::table('quest_audit_tasks')->where('id', $id)->where('token', $token)->update(['status' => $retry && $task->attempts < 3 ? 'pending' : 'failed', 'token' => null, 'lease_until' => null, 'error' => mb_substr($error, 0, 5000), 'updated_at' => now()]);
        $this->advance($task->batch_id);
    }

    public function resume(string $id, bool $manual = false): void
    {
        $run = DB::table('quest_audit_batches')->find($id);
        abort_if($run === null, 404);
        if (in_array($run->status, ['completed', 'ready', 'stale', 'cancelled'], true)) {
            return;
        }
        if ($manual) {
            DB::table('quest_audit_tasks')->where('batch_id', $id)->where('status', 'failed')->update(['status' => 'pending', 'attempts' => 0, 'token' => null, 'updated_at' => now()]);
            DB::table('quest_audit_batches')->where('id', $id)->where('status', 'failed')->update(['status' => 'pending']);
        }
        $this->advance($id);
        $this->dispatch($id);
    }

    public function recover(): void
    {
        foreach (DB::table('quest_audit_tasks')->where('status', 'running')->where('lease_until', '<', now())->limit(100)->get() as $task) {
            try {
                $this->fail($task->id, $task->token, 'Przerwano workera; wznowiono od ostatniego checkpointu.');
            } catch (Throwable $e) {
                report($e);
            }
        }
        DB::table('quest_audit_tasks')->where('status', 'queued')->where('dispatched_at', '<', now()->subMinutes(5))->update(['status' => 'pending', 'token' => null, 'updated_at' => now()]);
        foreach (DB::table('quest_audit_batches')->whereNotIn('status', ['completed', 'ready', 'stale', 'cancelled'])->orderBy('updated_at')->orderBy('id')->limit(100)->pluck('id') as $id) {
            try {
                $this->advance($id);
            } catch (Throwable $e) {
                report($e);
            } finally {
                DB::table('quest_audit_batches')->where('id', $id)->update(['updated_at' => now()]);
            }
        }
        $this->dispatch();
    }

    /** Superseded snapshots are pruned early, so finished audits may outlive the snapshot they used. */
    public function snapshotProgress(?string $id): ?array
    {
        return $id !== null && DB::table('quest_audit_batches')->where('id', $id)->exists() ? $this->progress($id) : null;
    }

    public function progress(string $id): array
    {
        $run = DB::table('quest_audit_batches')->find($id);
        abort_if($run === null, 404);
        $tasks = DB::table('quest_audit_tasks')->where('batch_id', $id)->get(['id', 'task_key', 'kind', 'status', 'cursor', 'attempts', 'error', 'context']);

        return ['id' => $id, 'world' => $run->world, 'kind' => $run->kind, 'status' => $run->status, 'error' => $run->error, 'snapshot_id' => $run->snapshot_id, 'done' => $tasks->where('status', 'completed')->count(), 'total' => $tasks->count(), 'failed' => $tasks->where('status', 'failed')->count(), 'tasks' => $tasks->map(fn ($t) => [...(array) $t, 'cursor' => json_decode($t->cursor ?? '{}', true, flags: JSON_THROW_ON_ERROR)])->all()];
    }

    public function latest(string $world): array
    {
        return DB::table('quest_audit_batches')->where('world', $world)->whereIn('kind', ['audit', 'repair'])->latest('created_at')->limit(5)->get()->map(function ($run): array {
            $progress = $this->progress($run->id);
            $progress['snapshot'] = $this->snapshotProgress($run->snapshot_id);

            return $progress;
        })->all();
    }

    public function prune(): void
    {
        $referenced = DB::table('quest_audit_batches')->whereNotIn('status', self::TERMINAL)->whereNotNull('snapshot_id')->pluck('snapshot_id')->all();
        $latest = DB::table('quest_audit_batches')->where('kind', 'snapshot')->where('status', 'ready')->selectRaw('MAX(created_at) as latest, world')->groupBy('world')->get();
        $protected = [];
        foreach ($latest as $row) {
            $protected = [...$protected, ...DB::table('quest_audit_batches')->where('world', $row->world)->where('kind', 'snapshot')->where('created_at', $row->latest)->where('status', 'ready')->pluck('id')];
        }
        $terminalCutoff = now()->subHours((int) config('quest_audit.terminal_retention_hours', 24));
        $snapshotCutoff = now()->subHours((int) config('quest_audit.superseded_snapshot_retention_hours', 1));
        do {
            $ids = DB::table('quest_audit_batches')->whereIn('status', self::TERMINAL)->whereNotIn('id', [...$referenced, ...$protected])
                ->where(fn ($query) => $query->where('created_at', '<', $terminalCutoff)
                    ->orWhere(fn ($query) => $query->where('kind', 'snapshot')->where('created_at', '<', $snapshotCutoff)))
                ->orderBy('created_at')->limit(20)->pluck('id');
            foreach ($ids as $id) {
                $this->purgeParts($id);
                DB::table('quest_audit_batches')->where('id', $id)->delete();
            }
        } while ($ids->count() === 20);
    }
}
