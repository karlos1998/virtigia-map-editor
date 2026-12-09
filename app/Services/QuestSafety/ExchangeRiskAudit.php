<?php

namespace App\Services\QuestSafety;

use App\Services\DialogIntegrityAnalyzer;

class ExchangeRiskAudit
{
    public function __construct(private readonly DialogIntegrityAnalyzer $analyzer) {}

    /** Expose repeated-payment risks in the same triage/repair workflow without claiming an irreversible lock. */
    public function inspect(WorldSnapshot $world, int $questId, array $dialogs): array
    {
        $issues = [];
        $unknown = [];
        foreach ($dialogs as $dialog) {
            $nodes = $world->nodesByDialog[$dialog] ?? [];
            $nodeIds = array_fill_keys(array_column($nodes, 'id'), true);
            $edges = array_values(array_filter($world->data['edges'], fn ($edge) => isset($nodeIds[$edge['source_node_id'] ?? ($world->options[$edge['source_option_id']]['node_id'] ?? 0)])));
            $report = $this->analyzer->analyze(['nodes' => $nodes, 'edges' => $edges]);
            if (! $report['complete']) {
                $unknown[] = 'exchange_audit_incomplete:'.$dialog;
            }
            foreach ($report['issues'] as $risk) {
                $option = $world->options[$risk['option_id']] ?? [];
                $references = $world->refs($option);
                if ($references !== [] && ! in_array($questId, $references, true)) {
                    continue;
                }
                $trace = [];
                foreach ($risk['path_edge_ids'] as $edgeId) {
                    foreach ($edges as $edge) {
                        if ($edge['id'] === $edgeId) {
                            $trace[] = ['type' => 'edge', 'id' => $edgeId, 'target_node_id' => $edge['target_node_id']];
                            break;
                        }
                    }
                }
                $issues[] = [...$risk, 'fingerprint' => hash('sha256', $questId.':exchange-risk:'.$risk['fingerprint']), 'quest_id' => $questId, 'dialog_id' => $dialog, 'step_id' => null, 'certainty' => 'suspected', 'severity' => 'warning', 'before' => ['node' => $risk['target_node_id']], 'trace' => $trace, 'routes' => [], 'assumptions' => ['Analiza strukturalna wymiany. Ponowne zdobycie składników może być możliwe; to ryzyko ponownego kosztu, nie dowód trwałej blokady.']];
            }
        }

        return ['issues' => $issues, 'uncertainty' => $unknown];
    }
}
