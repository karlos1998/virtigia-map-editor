<?php

namespace Tests\Unit;

use App\Services\GridPathfinder;
use App\Services\QuestSafety\QuestSafetyAnalyzer;
use App\Services\QuestSafety\SpatialAudit;
use App\Services\QuestSafety\WorldNavigator;
use App\Services\QuestSafety\WorldSnapshot;
use PHPUnit\Framework\TestCase;

class QuestSafetyAnalyzerTest extends TestCase
{
    /**
     * A basic unit test example.
     */
    private function fixture(bool $retry = false, string $itemCategory = 'quests'): array
    {
        $option = fn ($id, $label, $rules = [], $action = null) => ['id' => $id, 'label' => $label, 'rules' => $rules, 'additional_actions' => [], 'additional_action' => $action];
        $node = fn ($id, $dialog, $type, $options = [], $actions = [], $data = []) => ['id' => $id, 'dialog_id' => $dialog, 'type' => $type, 'content' => 'Node '.$id, 'options' => $options, 'additional_actions' => $actions, 'action_data' => $data];
        $edge = fn ($id, $source, $option, $target, $rules = []) => ['id' => $id, 'source_node_id' => $source, 'source_option_id' => $option, 'target_node_id' => $target, 'rules' => $rules];
        $step = ['questStep' => ['value' => ['s-10']]];
        $nodes = [
            1 => $node(1, 1, 'start'), 2 => $node(2, 1, 'special', [$option(2, 'Start', ['questBeforeStep' => ['value' => ['q-1']]])]),
            3 => $node(3, 1, 'special', [$option(3, 'Bye')], ['setQuestStep' => ['value' => 10], 'addItems' => ['value' => [100]]]),
            10 => $node(10, 2, 'start'), 11 => $node(11, 2, 'special', [$option(11, 'Dagger', [...$step, 'items' => ['value' => [100], 'value2' => [1], 'consume' => true]]), $option(12, 'Retry', $step)]),
            12 => $node(12, 2, 'teleportation', [], [], ['teleportation' => ['mapId' => 1, 'x' => 4, 'y' => 1]]),
            20 => $node(20, 3, 'start'), 21 => $node(21, 3, 'special', [$option(21, 'Finish', $step), $option(22, 'Insult', $step, 'SELF_KILL')]),
            22 => $node(22, 3, 'special', [$option(23, 'Bye')], ['setQuestStep' => ['value' => 20]]),
        ];
        $edges = [$edge(1, 1, null, 2), $edge(2, 2, 2, 3), $edge(10, 10, null, 11), $edge(11, 11, 11, 12), $edge(20, 20, null, 21), $edge(21, 21, 21, 22)];
        if ($retry) {
            $edges[] = $edge(12, 11, 12, 12);
        } else {
            $nodes[11]['options'] = [$nodes[11]['options'][0]];
        }
        $npc = fn ($id, $dialog, $x, $y) => ['id' => $id, 'dialog_id' => $dialog, 'base_npc_id' => $id, 'base' => ['type' => 0, 'category' => 'NPC'], 'locations' => [['map_id' => 1, 'x' => $x, 'y' => $y]]];

        return ['quests' => [1 => ['id' => 1, 'name' => 'Guard']], 'steps' => [10 => ['id' => 10, 'quest_id' => 1, 'visible_in_quest_list' => true], 20 => ['id' => 20, 'quest_id' => 1, 'visible_in_quest_list' => false]], 'nodes' => $nodes, 'edges' => $edges,
            'maps' => [1 => ['id' => 1, 'name' => 'Corridor', 'width' => 7, 'height' => 3, 'collision' => '1111111'.'0000000'.'1111111', 'respawn_point_id' => 1]],
            'npcs' => [1 => $npc(1, 1, 0, 0), 2 => $npc(2, 2, 3, 1), 3 => $npc(3, 3, 6, 1)], 'doors' => [],
            'items' => [100 => ['id' => 100, 'name' => 'Dagger', 'category' => $itemCategory, 'attributes' => []]], 'loot' => [], 'shop_items' => [], 'renewable_items' => [],
            'respawns' => [1 => ['map_id' => 1, 'x' => 0, 'y' => 1]], 'missing_tables' => [], 'species' => []];
    }

    private function analyze(array $data, array $settings = []): array
    {
        $world = (new \App\Services\QuestSafety\QuestDependencies(new \App\Services\QuestSafety\MapCorridors))->scope(new WorldSnapshot([...$data, 'hash' => 'fixture']), 1)['world'];

        return (new QuestSafetyAnalyzer(new GridPathfinder))->analyze($world, 1, ['professions' => ['w'], 'max_seconds' => 5, ...$settings]);
    }

    public function test_checkpoint_round_trip_resumes_the_search_and_issue_evaluation_without_changing_results(): void
    {
        $world = new WorldSnapshot($this->fixture());
        $analyzer = new QuestSafetyAnalyzer(new GridPathfinder);
        $settings = ['professions' => ['w'], 'max_seconds' => 300];
        $whole = $analyzer->analyze($world, 1, $settings);
        $checkpoint = [];
        $slices = 0;
        do {
            $part = $analyzer->analyze($world, 1, [...$settings, 'checkpointed' => true, 'slice_states' => 2, 'slice_hazards' => 2], [], $checkpoint);
            if ($part['paused'] ?? false) {
                $this->assertStringNotContainsString('"route":', json_encode([$part['checkpoint']['parents'], $part['checkpoint']['hazards']]), 'BFS edges keep route references, not routes.');
                $checkpoint = json_decode(json_encode($part['checkpoint'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertLessThan(500, ++$slices);
        } while ($part['paused'] ?? false);
        $this->assertGreaterThan(1, $slices);
        $this->assertSame($whole['metrics'], $part['metrics']);
        $this->assertSame(array_column($whole['issues'], 'fingerprint'), array_column($part['issues'], 'fingerprint'));
        $this->assertSame($whole['uncertainty'], $part['uncertainty']);
        $steps = fn (array $report): array => array_map(fn (array $issue): array => array_column($issue['trace'], 'type'), $report['issues']);
        $this->assertSame($steps($whole), $steps($part));
    }

    public function test_hazard_edges_reached_by_many_paths_are_stored_once_so_checkpoints_stay_bounded(): void
    {
        $analyzer = new QuestSafetyAnalyzer(new GridPathfinder);
        $settings = ['professions' => ['w'], 'max_seconds' => 300, 'checkpointed' => true, 'slice_states' => 1, 'slice_hazards' => 1];
        foreach ([false, true] as $retry) {
            $world = new WorldSnapshot($this->fixture($retry));
            $whole = $analyzer->analyze($world, 1, ['professions' => ['w'], 'max_seconds' => 300]);
            $checkpoint = [];
            $hazards = [];
            do {
                $part = $analyzer->analyze($world, 1, $settings, [], $checkpoint);
                $checkpoint = $part['checkpoint'] ?? [];
                $hazards = $checkpoint['hazards'] ?? $hazards;
            } while ($part['paused'] ?? false);
            $keys = array_map(fn (array $h): string => $h['from'].':'.$h['to'].':'.$h['event'].':'.($h['trace'][0]['item_id'] ?? ''), $hazards);
            $this->assertNotSame([], $keys);
            $this->assertSame(array_values(array_unique($keys)), $keys, 'Each hazard edge is checkpointed once.');
            $this->assertSame(count($keys), $part['metrics']['hazards']);
            $this->assertSame(array_column($whole['issues'], 'fingerprint'), array_column($part['issues'], 'fingerprint'));
        }
    }

    public function test_spatial_probes_resume_from_cached_entries_instead_of_repeating_the_first_probe(): void
    {
        $data = $this->fixture();
        $data['nodes'][12]['type'] = 'special';
        foreach ([2, 3, 4] as $id) {
            $data['respawns'][$id] = ['map_id' => 1, 'x' => 0, 'y' => 1];
        }
        $world = new WorldSnapshot($data);
        $audit = new SpatialAudit(new GridPathfinder);
        $whole = $audit->inspect($world, 1, [3]);
        $checkpoint = [];
        $iterations = 0;
        do {
            $part = $audit->inspect($world, 1, [3], ['checkpointed' => true, 'max_spatial_probes' => 1, 'max_seconds' => 300], $checkpoint);
            if ($part['paused'] ?? false) {
                $checkpoint = json_decode(json_encode($part['checkpoint'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertLessThan(20, ++$iterations);
        } while ($part['paused'] ?? false);
        $this->assertGreaterThan(1, $iterations);
        $this->assertSame($whole, $part);
    }

    public function test_answer_timeout_death_checks_the_same_reentry_failure_as_an_explicit_answer(): void
    {
        $data = $this->fixture();
        $data['nodes'][21]['options'] = [$data['nodes'][21]['options'][0]];
        $data['nodes'][21]['action_data'] = ['answerTimeout' => ['seconds' => 10, 'action' => 'DEATH']];
        $report = $this->analyze($data);
        $deaths = array_values(array_filter($report['issues'], fn ($issue) => $issue['code'] === 'unrecoverable_death'));
        $this->assertNotEmpty($deaths);
        $machine = new \App\Services\QuestSafety\DialogMachine(new WorldSnapshot($data));
        $timeout = $machine->timeout(['node' => 21, 'visible' => [21]]);
        $this->assertSame('self_kill', $timeout[0]['event']);
        $this->assertSame('answer_timeout', $timeout[0]['trace'][0]['type']);
        $data['nodes'][21]['action_data']['answerTimeout']['action'] = 'CLOSE_DIALOG';
        $machine = new \App\Services\QuestSafety\DialogMachine(new WorldSnapshot($data));
        $this->assertSame('close', $machine->timeout(['node' => 21, 'visible' => [21]])[0]['event']);
    }

    public function test_minigame_explores_failure_and_success_using_the_existing_outcome_enum(): void
    {
        $data = $this->fixture();
        $data['nodes'][25] = ['id' => 25, 'dialog_id' => 3, 'type' => 'minigame', 'options' => [], 'action_data' => ['minigame' => ['type' => 'pipes', 'difficulty' => 1]], 'additional_actions' => []];
        foreach ($data['edges'] as &$edge) {
            if ($edge['id'] === 20) {
                $edge['target_node_id'] = 25;
            }
        }
        unset($edge);
        $data['edges'][] = ['id' => 25, 'source_node_id' => 25, 'source_option_id' => null, 'target_node_id' => 22, 'source_handle' => \App\Enums\MinigameOutcome::SUCCESS->value, 'rules' => []];
        $data['edges'][] = ['id' => 26, 'source_node_id' => 25, 'source_option_id' => null, 'target_node_id' => 21, 'source_handle' => \App\Enums\MinigameOutcome::FAILURE->value, 'rules' => []];
        $report = $this->analyze($data);
        $this->assertGreaterThan(0, $report['metrics']['finishing_states']);
        $this->assertContains('unrecoverable_death', array_column($report['issues'], 'code'));
        $this->assertSame([], array_values(array_filter($report['uncertainty'], fn ($reason) => str_starts_with($reason, 'minigame_missing_outcome'))));
    }

    public function test_region_cache_cannot_alias_an_out_of_bounds_landing_to_a_valid_tile(): void
    {
        $nav = new WorldNavigator(new WorldSnapshot($this->fixture()), new GridPathfinder);
        $this->assertNotNull($nav->region(['map_id' => 1, 'x' => 0, 'y' => 1]));
        $this->assertNull($nav->region(['map_id' => 1, 'x' => 7, 'y' => 0]));
    }

    public function test_consumable_escape_scroll_checks_return_access_and_respects_map_teleport_lock(): void
    {
        $data = $this->fixture();
        $data['nodes'][3]['additional_actions']['addItems']['value'] = [100, 200];
        $data['items'][200] = ['id' => 200, 'category' => 'consumable', 'attributes' => ['quantity' => 1, 'teleportTo' => [1, 0, 1]]];
        $report = $this->analyze($data);
        $this->assertContains('unrecoverable_voluntary_exit', array_column($report['issues'], 'code'), json_encode($report));
        $data['maps'][1]['is_teleport_locked'] = true;
        $locked = $this->analyze($data);
        $this->assertNotContains('unrecoverable_voluntary_exit', array_column($locked['issues'], 'code'));
    }

    public function test_interrupting_an_exchange_after_consumption_does_not_invent_a_refund(): void
    {
        $data = $this->fixture();
        $data['nodes'][13] = [...$data['nodes'][12], 'id' => 13];
        $data['nodes'][12] = ['id' => 12, 'dialog_id' => 2, 'type' => 'special', 'options' => [['id' => 13, 'label' => 'Now let me through', 'rules' => [], 'additional_actions' => [], 'additional_action' => null]], 'additional_actions' => [], 'action_data' => []];
        $data['edges'][] = ['id' => 13, 'source_node_id' => 12, 'source_option_id' => 13, 'target_node_id' => 13, 'rules' => []];
        $this->assertContains('unrecoverable_interruption', array_column($this->analyze($data)['issues'], 'code'));
    }

    public function test_last_step_is_not_a_completion_if_it_is_still_active_or_automatically_resets(): void
    {
        $data = $this->fixture(true);
        $data['steps'][20]['visible_in_quest_list'] = true;
        $report = $this->analyze($data);
        $this->assertSame(0, $report['metrics']['finishing_states']);
        $this->assertContains('missing_terminal_hidden_marker', $report['uncertainty']);
        $data['steps'][20]['visible_in_quest_list'] = false;
        $data['steps'][20]['auto_advance_next_day'] = true;
        $this->assertSame(0, $this->analyze($data)['metrics']['finishing_states']);
    }

    public function test_leaving_by_a_one_way_passage_checks_recovery_through_respawn_too(): void
    {
        $data = $this->fixture();
        $data['maps'][2] = ['id' => 2, 'width' => 3, 'height' => 3, 'collision' => '111000111', 'respawn_point_id' => 1];
        $data['doors'] = [['id' => 1, 'map_id' => 1, 'x' => 4, 'y' => 1, 'go_map_id' => 2, 'go_x' => 0, 'go_y' => 1]];
        $report = $this->analyze($data);
        $this->assertContains('unrecoverable_map_exit', array_column($report['issues'], 'code'), json_encode($report));
        $trace = array_merge(...array_column($report['issues'], 'trace'));
        $this->assertStringNotContainsString('route_of', json_encode($trace));
        $routed = array_values(array_filter($trace, fn (array $entry): bool => in_array($entry['type'], ['visit', 'leave_through_directed_passage', 'death_on_route'], true)));
        $this->assertNotEmpty($routed);
        foreach ($routed as $entry) {
            $this->assertArrayHasKey('route', $entry);
        }
        $retry = $this->fixture(true);
        $retry['maps'][2] = $data['maps'][2];
        $retry['doors'] = $data['doors'];
        $this->assertNotContains('unrecoverable_map_exit', array_column($this->analyze($retry)['issues'], 'code'));
    }

    public function test_directed_keyed_doors_do_not_invent_a_return_transition(): void
    {
        $data = $this->fixture();
        $data['maps'][2] = ['id' => 2, 'name' => 'Room', 'width' => 3, 'height' => 3, 'collision' => '111000111', 'respawn_point_id' => 1];
        $data['doors'] = [['id' => 1, 'map_id' => 1, 'x' => 1, 'y' => 1, 'go_map_id' => 2, 'go_x' => 0, 'go_y' => 1, 'required_base_item_id' => 100]];
        $nav = new WorldNavigator(new WorldSnapshot($data), new GridPathfinder);
        $state = ['position' => ['map_id' => 1, 'x' => 0, 'y' => 1], 'items' => [], 'level' => 142];
        $this->assertCount(1, $nav->reachable($state)['regions']);
        $state['items'] = [100 => 1];
        $reachable = $nav->reachable($state);
        $this->assertCount(2, $reachable['regions']);
        $this->assertCount(1, $reachable['can_return']);
        $state['position'] = ['map_id' => 2, 'x' => 0, 'y' => 1];
        $this->assertCount(1, $nav->reachable($state)['regions']);
    }

    public function test_spatial_audit_identifies_a_blocking_npc_but_not_a_decorative_layer_or_a_defeatable_mob(): void
    {
        $data = $this->fixture();
        $data['nodes'][12]['type'] = 'special';
        $audit = fn ($d) => (new SpatialAudit(new GridPathfinder))->inspect(new WorldSnapshot($d), 1, [3]);
        $result = $audit($data);
        $this->assertContains('npc_unreachable_from_entries', array_column($result['issues'], 'code'));
        $probes = $result['issues'][0]['routes'][0]['probes'];
        $this->assertContains(2, array_merge(...array_column($probes, 'blocking_npc_ids')));
        $data['npcs'][2]['base']['type'] = 4;
        $this->assertSame([], $audit($data)['issues']);
        $data['npcs'][2]['base']['type'] = 0;
        $data['npcs'][2]['base']['category'] = 'MOB';
        $this->assertSame([], $audit($data)['issues']);
    }

    public function test_repeatable_item_giver_repairs_the_loss_of_an_ordinary_required_item(): void
    {
        $data = $this->fixture(false, 'neutrals');
        $data['nodes'][2]['options'][] = ['id' => 4, 'label' => 'Give again', 'rules' => ['questStep' => ['value' => ['s-10']]], 'additional_actions' => [], 'additional_action' => null];
        $data['nodes'][4] = ['id' => 4, 'dialog_id' => 1, 'type' => 'special', 'content' => 'Replacement', 'action_data' => [], 'additional_actions' => ['addItems' => ['value' => [100]]], 'options' => []];
        $data['edges'][] = ['id' => 4, 'source_node_id' => 2, 'source_option_id' => 4, 'target_node_id' => 4, 'rules' => []];
        $report = $this->analyze($data);
        $this->assertNotContains('unrecoverable_item_loss', array_column($report['issues'], 'code'), json_encode($report));
    }

    public function test_rejected_dialogue_battle_loot_can_only_be_recovered_if_the_fight_is_really_available_again(): void
    {
        $data = $this->fixture();
        $data['steps'][15] = ['id' => 15, 'quest_id' => 1, 'visible_in_quest_list' => true];
        $data['nodes'][21]['options'][0]['additional_action'] = 'BATTLE';
        $data['nodes'][21]['options'][0]['additional_actions'] = ['setQuestStep' => ['value' => 15]];
        $data['nodes'][21]['options'][] = ['id' => 24, 'label' => 'Hand trophy', 'rules' => ['questStep' => ['value' => ['s-15']], 'items' => ['value' => [200], 'value2' => [1], 'consume' => true]], 'additional_actions' => [], 'additional_action' => null];
        $data['edges'][] = ['id' => 24, 'source_node_id' => 21, 'source_option_id' => 24, 'target_node_id' => 22, 'rules' => []];
        $data['npcs'][3]['base']['category'] = 'MOB';
        $data['items'][200] = ['id' => 200, 'category' => 'quests', 'attributes' => []];
        $data['loot'] = [['base_npc_id' => 3, 'base_item_id' => 200]];
        $report = $this->analyze($data);
        $this->assertContains('unrecoverable_loot_rejected', array_column($report['issues'], 'code'), json_encode($report));
        $data['nodes'][21]['options'][0]['rules']['questStep']['value'] = ['s-10', 's-15'];
        $fixed = $this->analyze($data);
        $this->assertNotContains('unrecoverable_loot_rejected', array_column($fixed['issues'], 'code'), json_encode($fixed));
    }

    public function test_personal_deposit_keeps_an_open_window_for_immediate_retrieval_and_respects_quest_item_protection(): void
    {
        $data = $this->fixture(false, 'neutrals');
        $data['nodes'][2]['options'][] = ['id' => 5, 'label' => 'Deposit', 'rules' => [], 'additional_actions' => [], 'additional_action' => 'SHOW_DEPOSIT'];
        $report = $this->analyze($data);
        $this->assertNotContains('unrecoverable_deposit_closed', array_column($report['issues'], 'code'), json_encode($report));
        $this->assertContains('shared_account_deposit_recovery', $report['uncertainty']);
        $data['nodes'][2]['options'][1]['rules'] = ['items' => ['value' => [100], 'value2' => [1]]];
        $gated = $this->analyze($data);
        $this->assertContains('unrecoverable_deposit_closed', array_column($gated['issues'], 'code'), json_encode($gated));
        $data['items'][100]['category'] = 'quests';
        $protected = $this->analyze($data);
        $this->assertNotContains('unrecoverable_deposit_closed', array_column($protected['issues'], 'code'));
    }

    public function test_profession_without_a_finishing_branch_is_reported_even_when_other_professions_finish(): void
    {
        $data = $this->fixture(true);
        $data['nodes'][25] = ['id' => 25, 'dialog_id' => 3, 'type' => 'profession', 'content' => null, 'action_data' => [], 'additional_actions' => [], 'options' => []];
        foreach (['w', 'p', 'm', 'b', 't', 'h'] as $i => $profession) {
            $id = 100 + $i;
            $data['nodes'][25]['options'][] = ['id' => $id, 'label' => $profession, 'rules' => [], 'additional_actions' => [], 'additional_action' => null];
            if ($profession !== 'h') {
                $data['edges'][] = ['id' => $id, 'source_node_id' => 25, 'source_option_id' => $id, 'target_node_id' => 21, 'rules' => []];
            }
        }
        foreach ($data['edges'] as &$edge) {
            if ($edge['id'] === 20) {
                $edge['target_node_id'] = 25;
            }
        }
        unset($edge);
        $report = $this->analyze($data, ['professions' => ['w', 'p', 'm', 'b', 't', 'h']]);
        $this->assertContains('profile_no_completion', array_column($report['issues'], 'code'), json_encode($report));
    }

    /** @return array{professions: list<string>, levels: list<int>, sampled: bool} */
    private function profiles(array $data, array $settings = []): array
    {
        $world = (new \App\Services\QuestSafety\QuestDependencies(new \App\Services\QuestSafety\MapCorridors))->scope(new WorldSnapshot([...$data, 'hash' => 'fixture']), 1)['world'];

        return (new QuestSafetyAnalyzer(new GridPathfinder))->analyze($world, 1, ['profiles_only' => true, ...$settings]);
    }

    public function test_professions_collapse_to_one_profile_when_no_dialog_branches_on_profession(): void
    {
        $this->assertSame(['w'], $this->profiles($this->fixture())['professions']);

        $data = $this->fixture();
        $data['nodes'][25] = ['id' => 25, 'dialog_id' => 3, 'type' => 'profession', 'content' => null, 'action_data' => [], 'additional_actions' => [], 'options' => []];
        $this->assertCount(6, $this->profiles($data)['professions']);

        $report = $this->analyze($this->fixture(), ['professions' => null]);
        $this->assertSame(['w', 'p', 'm', 'b', 't', 'h'], $report['model']['profiles']);
        $this->assertNotEmpty($report['issues']);
        foreach ($report['issues'] as $issue) {
            $this->assertSame(['w', 'p', 'm', 'b', 't', 'h'], $issue['professions']);
        }
    }

    public function test_one_level_per_band_between_rule_and_door_thresholds(): void
    {
        $data = $this->fixture();
        $data['nodes'][2]['options'][0]['rules']['level'] = ['value' => 20];
        $data['nodes'][21]['options'][0]['rules']['levelBelow'] = ['value' => 50];
        $data['doors'] = [['id' => 1, 'map_id' => 1, 'x' => 0, 'y' => 1, 'go_map_id' => 1, 'go_x' => 6, 'go_y' => 1, 'min_lvl' => 30, 'max_lvl' => 40]];

        $this->assertSame([1, 20, 30, 41, 50], $this->profiles($data)['levels']);
    }

    public function test_profile_cap_samples_levels_evenly_and_marks_the_report_as_not_exhaustive(): void
    {
        $data = $this->fixture();
        foreach (range(1, 9) as $i) {
            $data['nodes'][2]['options'][] = ['id' => 100 + $i, 'label' => 'L'.$i, 'rules' => ['level' => ['value' => $i * 10]], 'additional_actions' => [], 'additional_action' => null];
        }

        $all = $this->profiles($data);
        $this->assertFalse($all['sampled']);
        $this->assertCount(10, $all['levels']);

        $sampled = $this->profiles($data, ['max_profiles' => 4]);
        $this->assertTrue($sampled['sampled']);
        $this->assertSame([1, 30, 60, 90], $sampled['levels']);

        $report = $this->analyze($data, ['professions' => null, 'max_profiles' => 4]);
        $this->assertContains('profile_sample', $report['uncertainty']);
        $this->assertFalse($report['complete']);
        $this->assertSame([1, 30, 60, 90], $report['model']['levels']);
    }

    public function test_profile_cap_always_keeps_level_bands_opened_by_the_quest_dialogs(): void
    {
        $data = $this->fixture();
        $data['nodes'][2]['options'][0]['rules']['level'] = ['value' => 77];
        foreach (range(1, 12) as $i) {
            $data['doors'][] = ['id' => $i, 'map_id' => 1, 'x' => 0, 'y' => 1, 'go_map_id' => 1, 'go_x' => 6, 'go_y' => 1, 'min_lvl' => $i * 5, 'max_lvl' => 0];
        }

        $sampled = $this->profiles($data, ['max_profiles' => 4]);
        $this->assertTrue($sampled['sampled']);
        $this->assertCount(4, $sampled['levels']);
        $this->assertContains(1, $sampled['levels']);
        $this->assertContains(77, $sampled['levels']);
    }

    public function test_consumed_guard_token_and_death_behind_the_guard_are_reported_with_a_reproducible_trace(): void
    {
        $report = $this->analyze($this->fixture());
        $codes = array_column($report['issues'], 'code');
        $this->assertContains('unrecoverable_death', $codes, json_encode($report));
        $this->assertGreaterThan(0, $report['metrics']['finishing_states']);
        $deaths = array_values(array_filter($report['issues'], fn ($issue) => $issue['code'] === 'unrecoverable_death'));
        $this->assertSame('confirmed_in_model', $deaths[0]['certainty']);
        $this->assertNotEmpty($deaths[0]['trace']);
        $this->assertSame([], $deaths[0]['after']['items']);
    }

    public function test_free_retry_at_the_same_step_repairs_the_death_softlock(): void
    {
        $report = $this->analyze($this->fixture(true));
        $this->assertNotContains('unrecoverable_death', array_column($report['issues'], 'code'), json_encode($report));
        $this->assertGreaterThan(0, $report['metrics']['finishing_states']);
    }

    public function test_losing_an_ordinary_one_time_item_is_examined_but_quest_items_cannot_be_destroyed(): void
    {
        $ordinary = $this->analyze($this->fixture(false, 'neutrals'));
        $this->assertContains('unrecoverable_item_loss', array_column($ordinary['issues'], 'code'));
        $quest = $this->analyze($this->fixture());
        $this->assertNotContains('unrecoverable_item_loss', array_column($quest['issues'], 'code'));
    }

    public function test_limits_and_missing_respawn_data_produce_incomplete_or_conditional_results(): void
    {
        $data = $this->fixture();
        $data['respawns'] = [];
        $report = $this->analyze($data);
        $this->assertFalse($report['complete']);
        $this->assertNotEmpty($report['uncertainty']);
        $report = $this->analyze($this->fixture(), ['max_states' => 2]);
        $this->assertSame('incomplete', $report['status']);
    }

    public function test_real_opactwo_geometry_and_dialogs_regress_the_original_guard_lock_and_the_deployed_retry(): void
    {
        $source = json_decode(file_get_contents(__DIR__.'/../Fixtures/quest-11-guard-recovery.json'), true, flags: JSON_THROW_ON_ERROR);
        $nodes = [];
        $edges = [];
        foreach (['guard', 'boss'] as $name) {
            $dialog = $source[$name];
            foreach ($dialog['nodes'] as $node) {
                $nodes[$node['id']] = [...$node, 'dialog_id' => $dialog['id'], 'additional_actions' => $node['additional_actions'] ?? [], 'action_data' => $node['action_data'] ?? []];
            }
            foreach ($dialog['edges'] as $edge) {
                $edges[] = [...$edge, 'rules' => $edge['rules'] ?? []];
            }
        }
        $npc = fn ($id, $dialog, $base, $x, $y) => ['id' => $id, 'dialog_id' => $dialog, 'base_npc_id' => $base, 'base' => ['type' => 0, 'category' => 'NPC'], 'locations' => [['map_id' => 292, 'x' => $x, 'y' => $y]]];
        $data = ['quests' => [11 => ['id' => 11, 'name' => 'Alvar']], 'steps' => [], 'nodes' => $nodes, 'edges' => $edges, 'maps' => [292 => $source['map']],
            'npcs' => [140 => $npc(140, 249, 99, 24, 24), 141 => $npc(141, 250, 100, 29, 22)], 'doors' => [], 'items' => [22057 => ['id' => 22057, 'category' => 'quests', 'attributes' => []]], 'loot' => [], 'shop_items' => [], 'renewable_items' => [],
            'respawns' => [1 => ['map_id' => 292, 'x' => 20, 'y' => 25]], 'missing_tables' => [], 'species' => []];
        foreach ([42, 43, 44, 45] as $id) {
            $data['steps'][$id] = ['id' => $id, 'quest_id' => 11, 'visible_in_quest_list' => true];
        }
        $seed = ['step' => 43, 'position' => ['map_id' => 292, 'x' => 25, 'y' => 24]];
        $audit = fn ($input) => (new QuestSafetyAnalyzer(new GridPathfinder))->analyze((new \App\Services\QuestSafety\QuestDependencies(new \App\Services\QuestSafety\MapCorridors))->scope(new WorldSnapshot([...$input, 'hash' => 'fixture']), 11)['world'], 11, ['professions' => ['w'], 'goal_steps' => [44], 'max_seconds' => 5], [$seed]);
        $fixed = $audit($data);
        $this->assertGreaterThan(0, $fixed['metrics']['finishing_states']);
        $this->assertNotContains('unrecoverable_death', array_column($fixed['issues'], 'code'), json_encode($fixed));
        $data['edges'] = array_values(array_filter($edges, fn ($edge) => $edge['id'] !== 11356));
        $old = $audit($data);
        $this->assertContains('unrecoverable_death', array_column($old['issues'], 'code'), json_encode($old));
    }
}
