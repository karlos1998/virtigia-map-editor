<?php

namespace App\Services\QuestSafety;

use App\Jobs\AnalyzeQuestSafety;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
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
        $connection = $this->connection($world);
        if (! $this->available($connection)) {
            return 0;
        }
        $config = $this->configHash();
        $snapshot = $connection->transaction(function () use ($connection, $config): WorldSnapshot {
            $connection->table('quest_safety_state')->where('id', 1)->lockForUpdate()->first();
            $snapshot = $this->loader->load($connection);
            $connection->table('quest_safety_state')->updateOrInsert(['id' => 1], ['source_hash' => $snapshot->data['hash'], 'config_hash' => $config, 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'requested_at' => now(), 'is_dirty' => false]);

            return $snapshot;
        });
        $hash = $snapshot->data['hash'];
        Cache::put($this->cacheKey($world, $hash, $config), $snapshot->data, (int) config('quest_safety.snapshot_ttl_seconds', 7200));
        $existing = $connection->table('quest_safety_reports')->get()->keyBy('quest_id');
        $count = 0;
        foreach (array_keys($snapshot->data['quests']) as $id) {
            if ($questId !== null && $questId !== $id) {
                continue;
            }
            $old = $existing->get($id);
            if (! $force && $old !== null && $old->source_hash === $hash && $old->config_hash === $config && $old->analyzer_version === QuestSafetyAnalyzer::VERSION && $old->status !== 'failed') {
                continue;
            }
            AnalyzeQuestSafety::dispatch($world, $id, $hash, $config);
            $count++;
        }

        return $count;
    }

    public function analyze(string $world, int $questId, string $hash, string $config): bool
    {
        $connection = $this->connection($world);
        $current = $connection->table('quest_safety_state')->where('id', 1)->first();
        if ($current === null || $current->is_dirty || $current->source_hash !== $hash || $current->config_hash !== $config || (int) $current->analyzer_version !== QuestSafetyAnalyzer::VERSION) {
            return false;
        }
        $data = Cache::get($this->cacheKey($world, $hash, $config));
        if ($data === null) {
            $data = $this->loader->load($connection)->data;
            if ($data['hash'] !== $hash) {
                return false;
            }
        }
        $snapshot = new WorldSnapshot($data);
        $report = $this->analyzer->analyze($snapshot, $questId, config('quest_safety', []));
        $dialogs = $snapshot->relatedDialogs($questId);
        $spatial = $this->spatial->inspect($snapshot, $questId, $dialogs, config('quest_safety', []));
        $exchanges = $this->exchanges->inspect($snapshot, $questId, $dialogs);
        $report['issues'] = [...$report['issues'], ...$spatial['issues'], ...$exchanges['issues']];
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
            $map = $snapshot->data['maps'][$mapId] ?? null;
            if ($map === null) {
                continue;
            }
            $report['maps'][$mapId] = ['id' => $mapId, 'name' => $map['name'], 'width' => $map['width'], 'height' => $map['height'], 'collision' => $map['collision'],
                'npcs' => array_map(fn ($npc) => ['id' => $npc['id'], 'name' => $npc['base']['name'] ?? 'NPC', 'category' => $npc['base']['category'] ?? 'NPC', 'type' => $npc['base']['type'] ?? 0, 'x' => $npc['location']['x'], 'y' => $npc['location']['y']], $snapshot->npcsByMap[$mapId] ?? [])];
        }
        $report['uncertainty'] = array_values(array_unique([...$report['uncertainty'], ...$spatial['uncertainty'], ...$exchanges['uncertainty']]));
        if ($report['uncertainty'] !== [] && $report['status'] === 'analyzed') {
            $report['status'] = 'conditional';
            $report['complete'] = false;
        }

        return $this->persist($connection, $questId, $hash, $config, $dialogs, $report);
    }

    public function persist(Connection $connection, int $questId, string $hash, string $config, array $dialogs, array $report): bool
    {
        return $connection->transaction(function () use ($connection, $questId, $hash, $config, $dialogs, $report): bool {
            $current = $connection->table('quest_safety_state')->where('id', 1)->lockForUpdate()->first();
            if ($current === null || $current->is_dirty || $current->source_hash !== $hash || $current->config_hash !== $config || (int) $current->analyzer_version !== QuestSafetyAnalyzer::VERSION || ! $connection->table('quests')->where('id', $questId)->exists()) {
                return false;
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
        });
    }

    public function inspect(Connection $connection, ?int $questId = null, ?int $dialogId = null): array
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

        return ['available' => true, 'state' => $state, 'reports' => $reports->map(fn ($r) => ['quest_id' => $r->quest_id, 'checked_at' => $r->checked_at, 'fresh' => $state !== null && ! $state->is_dirty && $state->source_hash === $r->source_hash && $state->config_hash === $r->config_hash && (int) $r->analyzer_version === QuestSafetyAnalyzer::VERSION, 'report' => json_decode($r->report, true, flags: JSON_THROW_ON_ERROR)])->all(),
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
