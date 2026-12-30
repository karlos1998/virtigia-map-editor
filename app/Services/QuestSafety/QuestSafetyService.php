<?php

namespace App\Services\QuestSafety;

use App\Models\QuestSafety\QuestSafetyIssue;
use App\Models\QuestSafety\QuestSafetyIssueEvent;
use App\Models\QuestSafety\QuestSafetyReport;
use App\Models\QuestSafety\QuestSafetyState;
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
        if (! QuestAuditSettings::enabled() || ! $this->available($this->connection($world))) {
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
            $current = QuestSafetyState::row($connection)->lockForUpdate()->first();
            $old = QuestSafetyReport::on($connection->getName())->whereKey($questId)->lockForUpdate()->first();
            if ($current === null || $current->world_epoch !== $provenance['world_epoch'] || $old === null || $old->config_hash !== $config || $old->analyzer_version !== QuestSafetyAnalyzer::VERSION || $old->status === 'failed') {
                return false;
            }
            $report = $old->report;
            if (($report['dependency_hash'] ?? null) !== $provenance['dependency_hash'] || ($report['world_epoch'] ?? null) !== $provenance['world_epoch']) {
                return false;
            }
            if (($report['source_sequence'] ?? -1) <= $provenance['source_sequence']) {
                $old->update(['source_hash' => $hash, 'report' => [...$report, ...$provenance]]);
            }

            return true;
        }, 3);
    }

    public function persist(Connection $connection, int $questId, string $hash, string $config, array $dialogs, array $report, array $provenance = []): bool
    {
        return $connection->transaction(function () use ($connection, $questId, $hash, $config, $dialogs, $report, $provenance): bool {
            $current = QuestSafetyState::row($connection)->lockForUpdate()->first();
            if ($current === null || $current->config_hash !== $config || $current->analyzer_version !== QuestSafetyAnalyzer::VERSION || ! $connection->table('quests')->where('id', $questId)->exists()) {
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
                $previous = QuestSafetyReport::on($connection->getName())->whereKey($questId)->lockForUpdate()->first()?->report ?? [];
                if (($previous['world_epoch'] ?? null) === $provenance['world_epoch'] && (($previous['source_sequence'] ?? -1) > $provenance['source_sequence'] || (($previous['source_sequence'] ?? -1) === $provenance['source_sequence'] && ($previous['dependency_hash'] ?? null) === $provenance['dependency_hash'] && ($previous['complete'] ?? false) && ! ($report['complete'] ?? false)))) {
                    return true;
                }
                $report = [...$report, ...$provenance];
            }
            QuestSafetyReport::on($connection->getName())->updateOrCreate(['quest_id' => $questId], ['source_hash' => $hash, 'config_hash' => $config, 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'status' => $report['status'], 'dialog_ids' => $dialogs, 'report' => $report, 'checked_at' => now()]);
            $present = [];
            foreach ($report['issues'] as $issue) {
                $fingerprint = $issue['fingerprint'];
                $present[] = $fingerprint;
                $old = QuestSafetyIssue::on($connection->getName())->where('fingerprint', $fingerprint)->lockForUpdate()->first();
                $status = $old === null || $old->status === 'resolved' ? 'new' : $old->status;
                $row = ['quest_id' => $questId, 'dialog_id' => $issue['dialog_id'] ?? null, 'code' => $issue['code'], 'certainty' => $issue['certainty'], 'severity' => $issue['severity'], 'status' => $status, 'is_present' => true, 'payload' => $issue, 'last_seen_at' => now(), 'resolved_at' => null];
                if ($old === null) {
                    $created = QuestSafetyIssue::on($connection->getName())->create([...$row, 'fingerprint' => $fingerprint, 'first_seen_at' => now()]);
                    $this->event($connection, $created->id, null, 'new');
                } else {
                    $previousStatus = $old->status;
                    $old->update($row);
                    if ($previousStatus !== $status) {
                        $this->event($connection, $old->id, $previousStatus, $status);
                    }
                }
            }
            $gone = ($report['complete'] ?? false) ? QuestSafetyIssue::on($connection->getName())->where('quest_id', $questId)->where('is_present', true)->whereNotIn('fingerprint', $present)->get() : [];
            foreach ($gone as $old) {
                $previousStatus = $old->status;
                $status = in_array($previousStatus, ['new', 'confirmed'], true) ? 'resolved' : $previousStatus;
                $old->update(['is_present' => false, 'status' => $status, 'resolved_at' => now()]);
                if ($previousStatus !== $status) {
                    $this->event($connection, $old->id, $previousStatus, $status);
                }
            }

            return true;
        }, 3);
    }

    public function inspect(Connection $connection, ?int $questId = null, ?int $dialogId = null, ?string $world = null): array
    {
        if (! QuestAuditSettings::enabled()) {
            return ['available' => false, 'disabled' => true, 'reports' => [], 'issues' => [], 'state' => null];
        }

        if (! $this->available($connection)) {
            return ['available' => false, 'reports' => [], 'issues' => [], 'state' => null];
        }
        $reports = QuestSafetyReport::on($connection->getName())->when($questId !== null, fn ($q) => $q->whereKey($questId))->when($dialogId !== null, fn ($q) => $q->whereJsonContains('dialog_ids', $dialogId))->get();
        $ids = $reports->pluck('quest_id');
        if ($questId !== null) {
            $ids->push($questId);
        }
        $issues = QuestSafetyIssue::on($connection->getName())->whereIn('quest_id', $ids->unique())->where('is_present', true)
            ->with(['events' => fn ($q) => $q->orderByDesc('id')])->get();
        $state = QuestSafetyState::row($connection)->first();

        $world ??= request()->attributes->get('world_template')?->slug;

        return ['available' => true, 'state' => $state, 'batches' => $world ? app(AuditBatches::class)->latest($world) : [],
            'reports' => $reports->map(fn (QuestSafetyReport $r) => ['quest_id' => $r->quest_id, 'checked_at' => $r->checked_at?->format('Y-m-d H:i:s'), 'fresh' => $r->isFreshFor($state), 'report' => $r->report])->all(),
            'issues' => $issues->map(fn (QuestSafetyIssue $i) => [...$i->withoutRelations()->toArray(), 'history' => $i->events->toArray()])->all()];
    }

    /**
     * Cheap summary for the quest tab label, without loading report payloads.
     *
     * @return array{available: bool, open_issues: int, status: ?string, fresh: bool}
     */
    public function questBadge(Connection $connection, int $questId): array
    {
        if (! QuestAuditSettings::enabled() || ! $this->available($connection)) {
            return ['available' => false, 'open_issues' => 0, 'status' => null, 'fresh' => false];
        }
        $report = QuestSafetyReport::on($connection->getName())->select(['quest_id', 'status', 'source_hash', 'config_hash', 'analyzer_version'])->find($questId);

        return ['available' => true,
            'open_issues' => QuestSafetyIssue::on($connection->getName())->where('quest_id', $questId)->where('is_present', true)->whereIn('status', ['new', 'confirmed'])->count(),
            'status' => $report?->status,
            'fresh' => $report?->isFreshFor(QuestSafetyState::row($connection)->first()) ?? false];
    }

    public function triage(Connection $connection, int $issueId, string $status, ?string $note, int $userId): void
    {
        $connection->transaction(function () use ($connection, $issueId, $status, $note, $userId): void {
            $issue = QuestSafetyIssue::on($connection->getName())->whereKey($issueId)->lockForUpdate()->first();
            abort_if($issue === null, 404);
            $previousStatus = $issue->status;
            $issue->update(['status' => $status]);
            $this->event($connection, $issueId, $previousStatus, $status, $note, $userId);
        });
    }

    public function summary(Connection $connection, bool $quests = true): array
    {
        if (! QuestAuditSettings::enabled() || ! $this->available($connection)) {
            return [];
        }
        $state = QuestSafetyState::row($connection)->first();
        $summary = [];
        foreach (QuestSafetyReport::on($connection->getName())->select(['quest_id', 'dialog_ids', 'status', 'source_hash', 'config_hash', 'analyzer_version'])->get() as $report) {
            $ids = $quests ? [$report->quest_id] : $report->dialog_ids;
            $fresh = $report->isFreshFor($state);
            foreach ($ids as $id) {
                $previous = $summary[$id] ?? ['count' => 0, 'complete' => true, 'fresh' => true];
                $summary[$id] = [...$previous, 'complete' => $previous['complete'] && $report->status === 'analyzed', 'fresh' => $previous['fresh'] && $fresh];
            }
        }
        $field = $quests ? 'quest_id' : 'dialog_id';
        foreach (QuestSafetyIssue::on($connection->getName())->where('is_present', true)->whereIn('status', ['new', 'confirmed'])->whereNotNull($field)->selectRaw($field.', COUNT(*) as total')->groupBy($field)->toBase()->get() as $row) {
            $summary[$row->$field] = [...($summary[$row->$field] ?? ['complete' => false, 'fresh' => false]), 'count' => (int) $row->total];
        }

        return $summary;
    }

    public function failed(string $world, int $quest, string $hash, string $config): void
    {
        if (! QuestAuditSettings::enabled()) {
            return;
        }

        $connection = $this->connection($world);
        $this->persist($connection, $quest, $hash, $config, [], ['version' => QuestSafetyAnalyzer::VERSION, 'status' => 'failed', 'complete' => false, 'issues' => [], 'uncertainty' => ['worker_failed: sprawdź logi aplikacji'], 'metrics' => []]);
    }

    private function event(Connection $connection, int $id, ?string $from, string $to, ?string $note = null, ?int $userId = null): void
    {
        QuestSafetyIssueEvent::on($connection->getName())->create(['issue_id' => $id, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'user_id' => $userId]);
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
