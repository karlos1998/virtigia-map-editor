<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DialogIntegrityService
{
    public const TABLE = 'dialog_integrity_reports';

    public function __construct(private readonly DialogIntegrityAnalyzer $analyzer) {}

    public function available(Connection $connection): bool
    {
        return $connection->getSchemaBuilder()->hasTable(self::TABLE);
    }

    public function refresh(Connection $connection, ?int $dialogId = null): int
    {
        if (! $this->available($connection)) {
            return 0;
        }
        $changed = 0;
        $steps = $connection->table('quest_steps')->pluck('quest_id', 'id')->all();
        $connection->table('dialogs')->when($dialogId !== null, fn ($query) => $query->where('id', $dialogId))
            ->select('id')->orderBy('id')->chunkById(50, function (Collection $dialogs) use ($connection, $steps, &$changed): void {
                $changed += $connection->transaction(function () use ($connection, $steps, $dialogs): int {
                    $ids = $dialogs->pluck('id');
                    $nodes = $connection->table('dialog_nodes')->whereIn('source_dialog_id', $ids)->orderBy('id')->get()->map(fn ($row): array => (array) $row);
                    $options = $connection->table('dialog_node_options')->whereIn('node_id', $nodes->pluck('id'))->orderBy('id')->get()->map(fn ($row): array => (array) $row)->groupBy('node_id');
                    $edges = $connection->table('dialog_edges')->whereIn('source_dialog_id', $ids)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->groupBy('source_dialog_id');
                    $hashes = $connection->table(self::TABLE)->whereIn('dialog_id', $ids)->pluck('source_hash', 'dialog_id');
                    $rows = [];
                    foreach ($ids as $id) {
                        $graph = ['nodes' => $nodes->where('source_dialog_id', $id)->map(function (array $node) use ($options): array {
                            unset($node['position'], $node['created_at'], $node['updated_at']);
                            $node['options'] = $options->get($node['id'], collect())->values()->all();

                            return $node;
                        })->values()->all(), 'edges' => $edges->get($id, collect())->values()->all()];
                        $questIds = $this->questIds($graph, $steps);
                        $hash = hash('sha256', json_encode([DialogIntegrityAnalyzer::VERSION, $graph, $questIds, $steps], JSON_THROW_ON_ERROR));
                        if ($hashes->get($id) === $hash) {
                            continue;
                        }
                        $report = $this->analyzer->analyze($graph);
                        $allOptions = collect($graph['nodes'])->flatMap(fn ($node) => $node['options'])->keyBy('id');
                        foreach ($report['issues'] as &$issue) {
                            $context = $allOptions->get($issue['option_id'], []);
                            $issue['quest_ids'] = $this->questIds($context, $steps) ?: $questIds;
                        }
                        unset($issue);
                        $rows[] = [
                            'dialog_id' => $id, 'source_hash' => $hash,
                            'analyzer_version' => DialogIntegrityAnalyzer::VERSION,
                            'complete' => $report['complete'], 'issues_count' => count($report['issues']),
                            'quest_ids' => json_encode($questIds, JSON_THROW_ON_ERROR),
                            'issue_quest_ids' => json_encode(collect($report['issues'])->flatMap(fn ($issue) => $issue['quest_ids'])->unique()->sort()->values()->all(), JSON_THROW_ON_ERROR),
                            'issues' => json_encode($report['issues'], JSON_THROW_ON_ERROR), 'checked_at' => now(),
                        ];
                    }
                    if ($rows !== []) {
                        $connection->table(self::TABLE)->upsert($rows, ['dialog_id']);
                    }

                    return count($rows);
                });
            });
        $connection->table(self::TABLE)->whereNotExists(fn ($q) => $q->select('id')->from('dialogs')->whereColumn('dialogs.id', self::TABLE.'.dialog_id'))->delete();

        return $changed;
    }

    /** @return array{available: bool, scope: string, reports: array} */
    public function inspect(Connection $connection, ?int $dialogId = null, ?int $questId = null): array
    {
        if (! $this->available($connection)) {
            return ['available' => false, 'scope' => DialogIntegrityAnalyzer::SCOPE, 'reports' => []];
        }
        if ($dialogId !== null) {
            $this->refresh($connection, $dialogId);
        }
        $rows = $connection->table(self::TABLE.' as report')->join('dialogs', 'dialogs.id', '=', 'report.dialog_id')
            ->where('analyzer_version', DialogIntegrityAnalyzer::VERSION)
            ->when($dialogId !== null, fn ($q) => $q->where('dialog_id', $dialogId))
            ->when($questId !== null, fn ($q) => $q->whereJsonContains('quest_ids', $questId))
            ->orderByDesc('issues_count')->orderBy('dialog_id')->get(['report.*', 'dialogs.name']);
        $reports = $rows->map(function ($row) use ($questId): array {
            $issues = json_decode($row->issues, true, flags: JSON_THROW_ON_ERROR);
            if ($questId !== null) {
                $issues = array_values(array_filter($issues, fn ($issue): bool => in_array($questId, $issue['quest_ids'], true)));
            }

            return ['dialog_id' => $row->dialog_id, 'name' => $row->name, 'checked_at' => $row->checked_at,
                'version' => $row->analyzer_version, 'complete' => (bool) $row->complete, 'issues' => $issues];
        })->all();
        $itemIds = collect($reports)->flatMap(fn ($r) => $r['issues'])->flatMap(fn ($i) => [...$i['consumed'], ...$i['later_requirements'], ...$i['checked_before_payment']])->pluck('item_id')->filter()->unique();
        $items = $itemIds->isEmpty() ? [] : $connection->table('base_items')->whereIn('id', $itemIds)->pluck('name', 'id')->all();

        return ['available' => true, 'scope' => DialogIntegrityAnalyzer::SCOPE, 'reports' => $reports, 'item_names' => $items];
    }

    public function filter(Builder $query, bool $quests, string $status): void
    {
        if (! $this->available($query->getModel()->getConnection())) {
            if ($status !== 'pending') {
                $query->whereRaw('1 = 0');
            }

            return;
        }
        $modelTable = $query->getModel()->getTable();
        $sqlite = $query->getModel()->getConnection()->getDriverName() === 'sqlite';
        $contains = static fn (string $column): string => $sqlite
            ? 'EXISTS (SELECT 1 FROM json_each('.self::TABLE.'.'.$column.') WHERE CAST(value AS INTEGER) = '.$modelTable.'.id)'
            : 'JSON_CONTAINS('.$column.', CAST('.$modelTable.'.id AS CHAR))';
        $match = function ($sub) use ($quests, $modelTable, $contains): void {
            $sub->select('dialog_id')->from(self::TABLE)->where('analyzer_version', DialogIntegrityAnalyzer::VERSION);
            if ($quests) {
                $sub->whereRaw($contains('quest_ids'));
            } else {
                $sub->whereColumn('dialog_id', $modelTable.'.id');
            }
        };
        if ($status === 'pending') {
            $query->whereNotExists($match);
        } else {
            $query->whereExists(function ($sub) use ($match, $status, $quests, $contains): void {
                $match($sub);
                if ($status === 'issues') {
                    $sub->where('issues_count', '>', 0);
                    if ($quests) {
                        $sub->whereRaw($contains('issue_quest_ids'));
                    }
                } elseif ($status === 'incomplete') {
                    $sub->where('complete', false);
                }
            });
        }
    }

    public function summary(Connection $connection, bool $quests = false): array
    {
        if (! $this->available($connection)) {
            return [];
        }
        $summary = [];
        foreach ($connection->table(self::TABLE)->where('analyzer_version', DialogIntegrityAnalyzer::VERSION)->get() as $row) {
            $issues = json_decode($row->issues, true, flags: JSON_THROW_ON_ERROR);
            foreach ($quests ? json_decode($row->quest_ids, true, flags: JSON_THROW_ON_ERROR) : [$row->dialog_id] as $id) {
                $previous = $summary[$id] ?? ['count' => 0, 'complete' => true];
                $summary[$id] = ['count' => $previous['count'] + count(array_filter($issues, fn ($issue): bool => ! $quests || in_array($id, $issue['quest_ids'], true))), 'complete' => $previous['complete'] && (bool) $row->complete];
            }
        }

        return $summary;
    }

    private function questIds(mixed $value, array $steps): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $this->questIds($decoded, $steps);
            }
            if (preg_match('/^([qs])[-:](\d+)$/D', $value, $match)) {
                $id = $match[1] === 'q' ? (int) $match[2] : ($steps[(int) $match[2]] ?? null);

                return $id === null ? [] : [(int) $id];
            }

            return [];
        }
        $ids = [];
        foreach (is_array($value) ? $value : [] as $key => $entry) {
            if ($key === 'setQuestStep' && is_numeric($entry['value'] ?? null)) {
                $quest = $steps[(int) $entry['value']] ?? null;
                if ($quest !== null) {
                    $ids[] = (int) $quest;
                }
            }
            $ids = [...$ids, ...$this->questIds($entry, $steps)];
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }
}
