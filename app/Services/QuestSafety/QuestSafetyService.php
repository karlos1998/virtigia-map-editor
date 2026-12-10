<?php

namespace App\Services\QuestSafety;

use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

class QuestSafetyService
{
    public function __construct(private readonly WorldLoader $loader, private readonly QuestSafetyAnalyzer $analyzer, private readonly SpatialAudit $spatial, private readonly WorldTemplateConnectionResolver $resolver, private readonly ExchangeRiskAudit $exchanges) {}

    public function connection(string $world): Connection
    {
        $name = $this->resolver->connectionNameFor($world);
        abort_if($name === null, 404, 'Nieznany świat.');

        return DB::connection($name);
    }

    public function available(Connection $connection): bool
    {
        return $connection->getSchemaBuilder()->hasTable('quest_safety_reports');
    }

    public function plan(string $world, ?int $questId = null, bool $force = false): int
    {
        if (! $this->available($this->connection($world))) {
            return 0;
        }
        $batches = app(AuditBatches::class);
        if (! $force && $questId === null && $batches->isUpToDate($world)) {
            return 0;
        }
        $batches->startAudit($world, $questId, $force);

        return 1;
    }

    /** Compatibility for jobs queued by the previous release: hand off to the durable pipeline. */
    public function analyze(string $world, int $questId, string $hash, string $config): bool
    {
        $this->plan($world, $questId, true);

        return false;
    }

    public function withMaps(WorldSnapshot $snapshot, array $report): array
    {
        $mapIds = [];
        foreach ($report['issues'] as $issue) {
            foreach ([$issue['position']['map_id'] ?? null, $issue['before']['position']['map_id'] ?? null, $issue['after']['position']['map_id'] ?? null] as $id) {
                if ($id !== null) {
                    $mapIds[$id] = true;
                }
            }
            foreach ($issue['return_diagnostics'] ?? [] as $diagnostic) {
                $mapIds[$diagnostic['target']['map_id']] = true;
            }
        }
        $report['maps'] = [];
        foreach (array_keys($mapIds) as $mapId) {
            $map = $snapshot->map($mapId);
            if ($map === []) {
                continue;
            }
            $report['maps'][$mapId] = ['id' => $mapId, 'name' => $map['name'], 'width' => $map['width'], 'height' => $map['height'], 'collision' => $map['collision'],
                'npcs' => array_map(fn ($npc) => ['id' => $npc['id'], 'name' => $npc['base']['name'] ?? 'NPC', 'category' => $npc['base']['category'] ?? 'NPC', 'type' => $npc['base']['type'] ?? 0, 'x' => $npc['location']['x'], 'y' => $npc['location']['y']], $snapshot->npcsByMap[$mapId] ?? [])];
        }

        return $report;
    }

    public function reuse(Connection $connection, int $questId, string $hash, string $config, array $provenance): bool
    {
        return $connection->transaction(function () use ($connection, $questId, $hash, $config, $provenance): bool {
            $current = $connection->table('quest_safety_state')->where('id', 1)->lockForUpdate()->first();
            $old = $connection->table('quest_safety_reports')->where('quest_id', $questId)->lockForUpdate()->first();
            if ($current === null || $current->world_epoch !== $provenance['world_epoch'] || $old === null || $old->config_hash !== $config || (int) $old->analyzer_version !== QuestSafetyAnalyzer::VERSION || $old->status === 'failed') {
                return false;
            }
            $report = json_decode($old->report, true, flags: JSON_THROW_ON_ERROR);
            if (($report['dependency_hash'] ?? null) !== $provenance['dependency_hash'] || ($report['world_epoch'] ?? null) !== $provenance['world_epoch']) {
                return false;
            }
            if (($report['source_sequence'] ?? -1) <= $provenance['source_sequence']) {
                $connection->table('quest_safety_reports')->where('quest_id', $questId)->update(['source_hash' => $hash, 'report' => json_encode([...$report, ...$provenance], JSON_THROW_ON_ERROR)]);
            }

            return true;
        }, 3);
    }

    public function persist(Connection $connection, int $questId, string $hash, string $config, array $dialogs, array $report, array $provenance = []): bool
    {
        return $connection->transaction(function () use ($connection, $questId, $hash, $config, $dialogs, $report, $provenance): bool {
            $current = $connection->table('quest_safety_state')->where('id', 1)->lockForUpdate()->first();
            if ($current === null || $current->config_hash !== $config || (int) $current->analyzer_version !== QuestSafetyAnalyzer::VERSION || ! $connection->table('quests')->where('id', $questId)->exists()) {
                return false;
            }
            if ($provenance === []) {
                if ($current->is_dirty || $current->source_hash !== $hash) {
                    return false;
                }
            } else {
                if ($current->world_epoch !== $provenance['world_epoch']) {
                    return false;
                }
                $old = $connection->table('quest_safety_reports')->where('quest_id', $questId)->lockForUpdate()->first();
                $previous = $old ? json_decode($old->report, true, flags: JSON_THROW_ON_ERROR) : [];
                if (($previous['world_epoch'] ?? null) === $provenance['world_epoch'] && (($previous['source_sequence'] ?? -1) > $provenance['source_sequence'] || (($previous['source_sequence'] ?? -1) === $provenance['source_sequence'] && ($previous['dependency_hash'] ?? null) === $provenance['dependency_hash'] && ($previous['complete'] ?? false) && ! ($report['complete'] ?? false)))) {
                    return true;
                }
                $report = [...$report, ...$provenance];
            }
            $connection->table('quest_safety_reports')->updateOrInsert(['quest_id' => $questId], ['source_hash' => $hash, 'config_hash' => $config, 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'status' => $report['status'], 'dialog_ids' => json_encode($dialogs, JSON_THROW_ON_ERROR), 'report' => json_encode($report, JSON_THROW_ON_ERROR), 'checked_at' => now()]);
            $present = [];
            foreach ($report['issues'] as $issue) {
                $fingerprint = $issue['fingerprint'];
                $present[] = $fingerprint;
                $old = $connection->table('quest_safety_issues')->where('fingerprint', $fingerprint)->lockForUpdate()->first();
                $status = $old === null || $old->status === 'resolved' ? 'new' : $old->status;
                $row = ['quest_id' => $questId, 'dialog_id' => $issue['dialog_id'] ?? null, 'code' => $issue['code'], 'certainty' => $issue['certainty'], 'severity' => $issue['severity'], 'status' => $status, 'is_present' => true, 'payload' => json_encode($issue, JSON_THROW_ON_ERROR), 'last_seen_at' => now(), 'resolved_at' => null];
                if ($old === null) {
                    $id = $connection->table('quest_safety_issues')->insertGetId([...$row, 'fingerprint' => $fingerprint, 'first_seen_at' => now()]);
                    $this->event($connection, $id, null, 'new');
                } else {
                    $connection->table('quest_safety_issues')->where('id', $old->id)->update($row);
                    if ($old->status !== $status) {
                        $this->event($connection, $old->id, $old->status, $status);
                    }
                }
            }
            foreach (($report['complete'] ?? false) ? $connection->table('quest_safety_issues')->where('quest_id', $questId)->where('is_present', true)->whereNotIn('fingerprint', $present)->get() : [] as $old) {
                $status = in_array($old->status, ['new', 'confirmed'], true) ? 'resolved' : $old->status;
                $connection->table('quest_safety_issues')->where('id', $old->id)->update(['is_present' => false, 'status' => $status, 'resolved_at' => now()]);
                if ($old->status !== $status) {
                    $this->event($connection, $old->id, $old->status, $status);
                }
            }

            return true;
        }, 3);
    }

    public function inspect(Connection $connection, ?int $questId = null, ?int $dialogId = null, ?string $world = null): array
    {
        if (! $this->available($connection)) {
            return ['available' => false, 'reports' => [], 'issues' => [], 'state' => null];
        }
        $reports = $connection->table('quest_safety_reports')->when($questId !== null, fn ($q) => $q->where('quest_id', $questId))->when($dialogId !== null, fn ($q) => $q->whereJsonContains('dialog_ids', $dialogId))->get();
        $ids = $reports->pluck('quest_id');
        if ($questId !== null) {
            $ids->push($questId);
        }
        $issues = $connection->table('quest_safety_issues')->whereIn('quest_id', $ids->unique())->where('is_present', true)->get();
        $history = $connection->table('quest_safety_issue_events')->whereIn('issue_id', $issues->pluck('id'))->orderByDesc('id')->get()->groupBy('issue_id');
        $state = $connection->table('quest_safety_state')->where('id', 1)->first();

        $world ??= request()->attributes->get('world_template')?->slug;

        return ['available' => true, 'state' => $state, 'batches' => $world ? app(AuditBatches::class)->latest($world) : [], 'reports' => $reports->map(fn ($r) => ['quest_id' => $r->quest_id, 'checked_at' => $r->checked_at, 'fresh' => $state !== null && ! $state->is_dirty && $state->source_hash === $r->source_hash && $state->config_hash === $r->config_hash && (int) $r->analyzer_version === QuestSafetyAnalyzer::VERSION, 'report' => json_decode($r->report, true, flags: JSON_THROW_ON_ERROR)])->all(),
            'issues' => $issues->map(fn ($i) => [...(array) $i, 'payload' => json_decode($i->payload, true, flags: JSON_THROW_ON_ERROR), 'history' => $history->get($i->id, collect())->all()])->all()];
    }

    public function triage(Connection $connection, int $issueId, string $status, ?string $note, int $userId): void
    {
        $connection->transaction(function () use ($connection, $issueId, $status, $note, $userId): void {
            $issue = $connection->table('quest_safety_issues')->where('id', $issueId)->lockForUpdate()->first();
            abort_if($issue === null, 404);
            $connection->table('quest_safety_issues')->where('id', $issueId)->update(['status' => $status]);
            $this->event($connection, $issueId, $issue->status, $status, $note, $userId);
        });
    }

    public function summary(Connection $connection, bool $quests = true): array
    {
        if (! $this->available($connection)) {
            return [];
        }
        $state = $connection->table('quest_safety_state')->where('id', 1)->first();
        $summary = [];
        foreach ($connection->table('quest_safety_reports')->select(['quest_id', 'dialog_ids', 'status', 'source_hash', 'config_hash', 'analyzer_version'])->get() as $report) {
            $ids = $quests ? [$report->quest_id] : json_decode($report->dialog_ids, true, flags: JSON_THROW_ON_ERROR);
            $fresh = $state !== null && ! $state->is_dirty && $state->source_hash === $report->source_hash && $state->config_hash === $report->config_hash && (int) $report->analyzer_version === QuestSafetyAnalyzer::VERSION;
            foreach ($ids as $id) {
                $previous = $summary[$id] ?? ['count' => 0, 'complete' => true, 'fresh' => true];
                $summary[$id] = [...$previous, 'complete' => $previous['complete'] && $report->status === 'analyzed', 'fresh' => $previous['fresh'] && $fresh];
            }
        }
        $field = $quests ? 'quest_id' : 'dialog_id';
        foreach ($connection->table('quest_safety_issues')->where('is_present', true)->whereIn('status', ['new', 'confirmed'])->whereNotNull($field)->selectRaw($field.', COUNT(*) as total')->groupBy($field)->get() as $row) {
            $summary[$row->$field] = [...($summary[$row->$field] ?? ['complete' => false, 'fresh' => false]), 'count' => (int) $row->total];
        }

        return $summary;
    }

    public function failed(string $world, int $quest, string $hash, string $config): void
    {
        $connection = $this->connection($world);
        $this->persist($connection, $quest, $hash, $config, [], ['version' => QuestSafetyAnalyzer::VERSION, 'status' => 'failed', 'complete' => false, 'issues' => [], 'uncertainty' => ['worker_failed: sprawdź logi aplikacji'], 'metrics' => []]);
    }

    private function event(Connection $connection, int $id, ?string $from, string $to, ?string $note = null, ?int $userId = null): void
    {
        $connection->table('quest_safety_issue_events')->insert(['issue_id' => $id, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'user_id' => $userId, 'created_at' => now()]);
    }

    public function configHash(): string
    {
        return hash('sha256', json_encode(config('quest_safety', []), JSON_THROW_ON_ERROR));
    }

    private function cacheKey(string $world, string $hash, string $config): string
    {
        return 'quest-safety:snapshot:'.$world.':'.$hash.':'.$config;
    }
}
