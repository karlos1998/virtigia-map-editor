<?php

namespace Tests\Unit;

use App\Services\GridPathfinder;
use App\Services\QuestSafety\QuestSafetyAnalyzer;
use App\Services\QuestSafety\RepairPlanner;
use App\Services\QuestSafety\RepairProjection;
use App\Services\QuestSafety\WorldSnapshot;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RepairPlannerTest extends TestCase
{
    private function world(): WorldSnapshot
    {
        return new WorldSnapshot(require __DIR__.'/../Fixtures/quest-repair-world.php');
    }

    public function test_atomic_exchange_moves_consumption_as_one_package_and_eliminates_interruption_lock(): void
    {
        $world = $this->world();
        $analyzer = new QuestSafetyAnalyzer(new GridPathfinder);
        $before = $analyzer->analyze($world, 1, ['professions' => ['w']]);
        $issue = collect($before['issues'])->firstWhere('code', 'unrecoverable_interruption');
        $this->assertNotNull($issue);
        $planner = new RepairPlanner;
        $groups = $planner->suggest($world, $issue);
        $this->assertSame('atomic-exchange', $groups[0]['id']);
        $patch = (new RepairProjection)->apply($world, $planner->select($groups, ['atomic-exchange']));
        $after = $analyzer->analyze($patch['world'], 1, ['professions' => ['w']]);
        $this->assertNotContains('unrecoverable_interruption', array_column($after['issues'], 'code'));
        $this->assertGreaterThan(0, $after['metrics']['finishing_states']);
        $this->assertTrue($world->options[4]['rules']['items']['consume']);
        $this->assertFalse($patch['world']->options[4]['rules']['items']['consume']);
        $this->assertTrue($patch['world']->options[5]['rules']['items']['consume']);
        $this->assertCount(2, $patch['changes']);
    }

    public function test_uncertain_scenarios_produce_manual_instructions_instead_of_inventing_a_teleport(): void
    {
        $groups = (new RepairPlanner)->suggest($this->world(), ['code' => 'unrecoverable_death']);
        $this->assertSame([], $groups[0]['operations']);
        $this->assertStringContainsString('osobny etap', implode(' ', $groups[0]['manual_instructions']));
        $this->expectException(ValidationException::class);
        (new RepairPlanner)->select($groups, ['diagnosis']);
    }

    public function test_recoverable_repeated_payment_is_still_available_for_repair_as_a_risk_not_a_proven_lock(): void
    {
        $data = $this->world()->data;
        $data['nodes'][4]['options'][] = ['id' => 7, 'label' => 'Ponownie wydaj składnik', 'order' => 1, 'rules' => [], 'additional_actions' => ['addItems' => ['value' => [100]]], 'additional_action' => null];
        $world = new WorldSnapshot($data);
        $risks = (new \App\Services\QuestSafety\ExchangeRiskAudit(new \App\Services\DialogIntegrityAnalyzer))->inspect($world, 1, [1]);
        $this->assertNotEmpty($risks['issues']);
        $this->assertSame('suspected', $risks['issues'][0]['certainty']);
        $this->assertSame('warning', $risks['issues'][0]['severity']);
        $planner = new RepairPlanner;
        $groups = $planner->suggest($world, $risks['issues'][0]);
        $this->assertSame('atomic-exchange', $groups[0]['id']);
    }

    public function test_partial_selection_requires_dependencies_and_refuses_exclusive_alternatives(): void
    {
        $base = (new RepairPlanner)->suggest($this->world(), ['code' => 'x'])[0];
        $base['operations'] = [['type' => 'patch_dialog', 'dialog_id' => 1, 'data' => ['nodes' => [['id' => 5, 'content' => 'Zmiana']]]]];
        $a = [...$base, 'id' => 'a'];
        $b = [...$base, 'id' => 'b', 'depends_on' => ['a']];
        $c = [...$base, 'id' => 'c', 'exclusive_with' => ['b']];
        $planner = new RepairPlanner;
        $this->assertCount(1, $planner->select([$a, $b, $c], ['a']));
        $b['operations'] = [['type' => 'patch_dialog', 'dialog_id' => 1, 'data' => ['nodes' => [['id' => 5, 'content' => 'Zależny krok']]]]];
        $ordered = $planner->select([$b, $a], ['b', 'a']);
        $this->assertSame('Zmiana', $ordered[0]['data']['nodes'][0]['content']);
        $this->assertSame('Zależny krok', $ordered[1]['data']['nodes'][0]['content']);
        foreach ([['b'], ['a', 'b', 'c'], ['a', 'a'], ['unknown']] as $selected) {
            try {
                $planner->select([$a, $b, $c], $selected);
                $this->fail('Invalid selection was accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $a['depends_on'] = ['b'];
        $this->expectException(ValidationException::class);
        $planner->validate([$a, $b]);
    }

    public function test_projection_supports_keyed_additions_but_rejects_deletions_and_foreign_node_edits(): void
    {
        $world = $this->world();
        $result = (new RepairProjection)->apply($world, [['type' => 'patch_dialog', 'dialog_id' => 1, 'data' => ['nodes' => [['key' => 'added', 'content' => 'Nowa gałąź', 'options' => [['key' => 'close', 'label' => 'Zakończ']]]], 'edges' => [['source_node_id' => 5, 'source_option_id' => 5, 'target_node_key' => 'added']]]]]);
        $this->assertCount(7, $result['world']->data['nodes']);
        $this->assertCount(7, $result['world']->data['edges']);
        foreach ([['delete_node_ids' => [5]], ['nodes' => [['id' => 999, 'content' => 'No']]], ['nodes' => [['id' => 5, 'type' => 'invented']]]] as $patch) {
            try {
                (new RepairProjection)->apply($world, [['type' => 'patch_dialog', 'dialog_id' => 1, 'data' => $patch]]);
                $this->fail('Unsupported patch accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
