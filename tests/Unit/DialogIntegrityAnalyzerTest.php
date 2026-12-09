<?php

namespace Tests\Unit;

use App\Services\DialogIntegrityAnalyzer;
use PHPUnit\Framework\TestCase;

class DialogIntegrityAnalyzerTest extends TestCase
{
    /**
     * A basic unit test example.
     */
    private function graph(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/dialog-252-integrity.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_nitrus_exchange_reports_paid_ingredients_without_persisted_progress_even_with_crystal_precheck(): void
    {
        $result = (new DialogIntegrityAnalyzer)->analyze($this->graph());
        $this->assertTrue($result['complete']);
        $this->assertCount(1, $result['issues']);
        $issue = $result['issues'][0];
        $this->assertSame(2312, $issue['edge_id']);
        $this->assertSame(2068, $issue['target_node_id']);
        $this->assertSame([['kind' => 'items', 'item_id' => 24164, 'quantity' => 5], ['kind' => 'items', 'item_id' => 23704, 'quantity' => 1]], $issue['consumed']);
        $this->assertContains(['kind' => 'items', 'item_id' => 21726, 'quantity' => 1], $issue['checked_before_payment']);
        $this->assertSame([['kind' => 'items', 'item_id' => 21726, 'quantity' => 1]], $issue['later_requirements']);
        $this->assertSame([2272, 2312], $issue['path_edge_ids']);
        $this->assertSame('risk', $issue['certainty']);
    }

    public function test_saving_the_paid_stage_or_delivering_the_reward_on_arrival_removes_the_warning(): void
    {
        foreach (['setQuestStep' => ['value' => 54], 'addItems' => ['value' => [22081]]] as $action => $value) {
            $graph = $this->graph();
            foreach ($graph['nodes'] as &$node) {
                if ($node['id'] === 2068) {
                    $node['additional_actions'] = [$action => $value];
                }
            }
            $this->assertSame([], (new DialogIntegrityAnalyzer)->analyze($graph)['issues']);
        }
    }

    public function test_nonconsuming_requirements_and_unreachable_branches_do_not_report_loss(): void
    {
        $graph = $this->graph();
        $graph['edges'][1]['rules']['items']['consume'] = false;
        $this->assertSame([], (new DialogIntegrityAnalyzer)->analyze($graph)['issues']);
        $graph = $this->graph();
        $graph['edges'] = array_values(array_filter($graph['edges'], fn ($edge) => $edge['id'] !== 2272));
        $this->assertSame([], (new DialogIntegrityAnalyzer)->analyze($graph)['issues']);
    }

    public function test_option_costs_terminal_costs_and_cycles_are_bounded(): void
    {
        $graph = $this->graph();
        $graph['nodes'][1]['options'][4]['rules']['gold'] = ['value' => 200, 'consume' => true];
        $graph['edges'] = [$graph['edges'][0]];
        $issue = (new DialogIntegrityAnalyzer)->analyze($graph)['issues'][0];
        $this->assertSame([['kind' => 'gold', 'item_id' => null, 'quantity' => 200]], $issue['consumed']);
        $this->assertNull($issue['target_node_id']);
        $graph['edges'][] = ['id' => 99, 'source_node_id' => 2024, 'source_option_id' => null, 'target_node_id' => 2024];
        $this->assertTrue((new DialogIntegrityAnalyzer)->analyze($graph)['complete']);
    }

    public function test_missing_nodes_and_missing_start_are_not_reported_as_complete(): void
    {
        $graph = $this->graph();
        $graph['nodes'] = array_values(array_filter($graph['nodes'], fn ($node) => $node['id'] !== 2068));
        $this->assertFalse((new DialogIntegrityAnalyzer)->analyze($graph)['complete']);
        $graph = $this->graph();
        $graph['nodes'][0]['type'] = 'special';
        $this->assertFalse((new DialogIntegrityAnalyzer)->analyze($graph)['complete']);
    }

    public function test_automatic_consuming_edges_are_also_examined(): void
    {
        $graph = $this->graph();
        $graph['edges'][0]['rules'] = ['gold' => ['value' => 100, 'consume' => true]];
        $issues = (new DialogIntegrityAnalyzer)->analyze($graph)['issues'];
        $automatic = array_values(array_filter($issues, fn ($issue) => $issue['edge_id'] === 2272));
        $this->assertCount(1, $automatic);
        $this->assertNull($automatic[0]['option_id']);
    }

    public function test_empty_reward_does_not_hide_risk_and_immediate_healing_is_not_flagged(): void
    {
        $graph = $this->graph();
        foreach ($graph['nodes'] as &$node) {
            if ($node['id'] === 2068) {
                $node['additional_actions'] = ['addItems' => ['value' => []]];
            }
        }
        unset($node);
        $this->assertCount(1, (new DialogIntegrityAnalyzer)->analyze($graph)['issues']);
        $graph['nodes'][1]['options'][4]['additional_action'] = 'HEAL';
        $this->assertSame([], (new DialogIntegrityAnalyzer)->analyze($graph)['issues']);
    }
}
