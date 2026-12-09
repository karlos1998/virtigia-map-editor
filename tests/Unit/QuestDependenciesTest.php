<?php

namespace Tests\Unit;

use App\Services\QuestSafety\MapCorridors;
use App\Services\QuestSafety\QuestDependencies;
use App\Services\QuestSafety\WorldSnapshot;
use PHPUnit\Framework\TestCase;

class QuestDependenciesTest extends TestCase
{
    private function fixture(): array
    {
        $data = require __DIR__.'/../Fixtures/quest-repair-world.php';
        $data['maps'][2] = [...$data['maps'][1], 'id' => 2, 'name' => 'Boczna mapa', 'respawn_point_id' => 2];
        $data['respawns'][2] = ['map_id' => 2, 'x' => 0, 'y' => 1];
        $data['doors'] = [
            ['id' => 1, 'map_id' => 1, 'go_map_id' => 2, 'x' => 0, 'y' => 0, 'go_x' => 0, 'go_y' => 0],
            ['id' => 2, 'map_id' => 2, 'go_map_id' => 1, 'x' => 0, 'y' => 0, 'go_x' => 0, 'go_y' => 0],
        ];
        $data['items'][200] = ['id' => 200, 'name' => 'Niepowiązany', 'category' => 'quests', 'attributes' => []];

        return $data;
    }

    private function scope(array $data): array
    {
        return (new QuestDependencies(new MapCorridors))->scope(new WorldSnapshot($data), 1);
    }

    public function test_unrelated_item_dialog_and_dangling_map_edits_do_not_invalidate_quest(): void
    {
        $data = $this->fixture();
        $before = $this->scope($data);
        $data['maps'][2]['collision'] = '111111111';
        $data['items'][200]['name'] = 'Nowa nazwa';
        $data['nodes'][90] = [...$data['nodes'][1], 'id' => 90, 'dialog_id' => 90, 'content' => 'Obcy dialog'];
        $after = $this->scope($data);
        $this->assertSame($before['hash'], $after['hash']);
        $this->assertSame([1], $after['keys']['maps']);
    }

    public function test_related_dialog_item_collision_and_new_blocker_invalidate(): void
    {
        $original = $this->fixture();
        $before = $this->scope($original)['hash'];
        foreach (['dialog', 'item', 'map', 'blocker', 'delete-npc'] as $change) {
            $data = $original;
            match ($change) {
                'dialog' => $data['nodes'][4]['options'][0]['label'] = 'Inna odpowiedź',
                'item' => $data['items'][100]['category'] = 'neutral',
                'map' => $data['maps'][1]['collision'] = '010000000',
                'blocker' => $data['npcs'][9] = [...$data['npcs'][1], 'id' => 9, 'dialog_id' => null],
                'delete-npc' => $data['npcs'] = [],
            };
            $this->assertNotSame($before, $this->scope($data)['hash'], $change);
        }
    }

    public function test_new_item_provider_expands_scope_and_provider_deletion_invalidates(): void
    {
        $data = $this->fixture();
        $before = $this->scope($data);
        $data['renewable_items'][] = ['id' => 5, 'map_id' => 2, 'base_item_id' => 100, 'x' => 0, 'y' => 1];
        $after = $this->scope($data);
        $this->assertNotSame($before['hash'], $after['hash']);
        $this->assertSame([1, 2], $after['keys']['maps']);
        $data['renewable_items'] = [];
        $this->assertSame($before['hash'], $this->scope($data)['hash']);
    }

    public function test_key_and_its_provider_shop_currency_and_counter_form_transitive_dependencies(): void
    {
        $data = $this->fixture();
        $data['renewable_items'][] = ['id' => 5, 'map_id' => 2, 'base_item_id' => 100];
        $data['doors'][0]['required_base_item_id'] = 200;
        $data['nodes'][90] = [...$data['nodes'][1], 'id' => 90, 'dialog_id' => 90, 'type' => 'shop', 'shop_id' => 5];
        $data['npcs'][90] = [...$data['npcs'][1], 'id' => 90, 'dialog_id' => 90, 'base_npc_id' => 90];
        $data['shop_items'] = [['id' => 1, 'shop_id' => 5, 'item_id' => 200]];
        $data['shops'] = [5 => ['id' => 5, 'currency_item_id' => 300]];
        $data['items'][300] = ['id' => 300, 'name' => 'Waluta'];
        $data['nodes'][4]['options'][0]['rules']['dialogCounter'] = ['value' => 7];
        $data['counters'] = [7 => ['id' => 7, 'scope' => 'character']];
        $scope = $this->scope($data);
        $this->assertSame([100, 200, 300], $scope['keys']['items']);
        $this->assertContains(90, $scope['keys']['dialogs']);
        $this->assertSame([7], $scope['keys']['counters']);
        $before = $scope['hash'];
        $data['counters'][7]['scope'] = 'account';
        $this->assertNotSame($before, $this->scope($data)['hash']);
    }

    public function test_new_dialog_reference_and_npc_move_into_the_route_are_discovered_without_old_index(): void
    {
        $data = $this->fixture();
        $before = $this->scope($data)['hash'];
        $data['nodes'][90] = [...$data['nodes'][4], 'id' => 90, 'dialog_id' => 90];
        $this->assertNotSame($before, $this->scope($data)['hash']);
        $data = $this->fixture();
        $data['npcs'][9] = [...$data['npcs'][1], 'id' => 9, 'base_npc_id' => 9, 'dialog_id' => null, 'locations' => [['map_id' => 2, 'x' => 1, 'y' => 1]]];
        $this->assertSame($before, $this->scope($data)['hash']);
        $data['npcs'][9]['locations'][0]['map_id'] = 1;
        $this->assertNotSame($before, $this->scope($data)['hash']);
    }

    public function test_corridors_keep_both_alternatives_and_exclude_a_cycle_attached_at_only_one_point(): void
    {
        $graph = [];
        foreach ([[1, 2], [2, 3], [1, 4], [4, 3], [1, 5], [5, 6], [6, 1], [7, 8]] as [$from, $to]) {
            $graph[$from][$to] = $graph[$to][$from] = true;
        }
        $maps = (new MapCorridors)->select($graph, ['m:1' => true, 'm:3' => true]);
        $ids = array_keys($maps);
        sort($ids);
        $this->assertSame([1, 2, 3, 4], $ids);
    }

    public function test_one_way_exit_and_respawn_destinations_remain_in_scope(): void
    {
        $data = $this->fixture();
        unset($data['doors'][1]);
        $scope = $this->scope($data);
        $this->assertSame([1, 2], $scope['keys']['maps']);
        $data = $this->fixture();
        $data['respawns'][1]['map_id'] = 2;
        $this->assertSame([1, 2], $this->scope($data)['keys']['maps']);
    }

    public function test_unrelated_row_inserted_before_a_provider_does_not_change_fingerprint(): void
    {
        $data = $this->fixture();
        $data['loot'] = [['id' => 10, 'base_item_id' => 100, 'base_npc_id' => 1, 'drop_rate' => 100]];
        $before = $this->scope($data)['hash'];
        array_unshift($data['loot'], ['id' => 5, 'base_item_id' => 200, 'base_npc_id' => 99, 'drop_rate' => 100]);
        $this->assertSame($before, $this->scope($data)['hash']);
    }

    public function test_consumable_escape_item_uses_the_actual_three_element_teleport_attribute(): void
    {
        $data = $this->fixture();
        $data['nodes'][3]['additional_actions']['addItems']['value'][] = 200;
        $data['items'][200]['category'] = 'consumable';
        $data['items'][200]['attributes']['teleportTo'] = [2, 0, 1];
        $scope = $this->scope($data);
        $this->assertSame([1, 2], $scope['keys']['maps']);
        $data['maps'][2]['collision'] = '111111111';
        $this->assertNotSame($scope['hash'], $this->scope($data)['hash']);
    }

    public function test_side_room_returning_behind_a_wall_is_kept_as_a_real_alternative_route(): void
    {
        $data = $this->fixture();
        $data['doors'][1]['go_x'] = 2;
        $this->assertSame([1], $this->scope($data)['keys']['maps']);
        $data['maps'][1]['collision'] = '010010010';
        $this->assertSame([1, 2], $this->scope($data)['keys']['maps']);
    }

    public function test_corridor_selection_matches_exhaustive_simple_paths_for_every_five_map_graph(): void
    {
        $pairs = [];
        for ($from = 1; $from <= 5; $from++) {
            for ($to = $from + 1; $to <= 5; $to++) {
                $pairs[] = [$from, $to];
            }
        }
        $corridors = new MapCorridors;
        for ($mask = 0; $mask < (1 << count($pairs)); $mask++) {
            $graph = [];
            foreach ($pairs as $bit => [$from, $to]) {
                if ($mask & (1 << $bit)) {
                    $graph[$from][$to] = $graph[$to][$from] = true;
                }
            }
            $expected = [1 => true, 3 => true, 5 => true];
            $walk = function (int $at, int $target, array $path) use (&$walk, &$expected, $graph): void {
                $path[$at] = true;
                if ($at === $target) {
                    $expected += $path;

                    return;
                }
                foreach (array_keys($graph[$at] ?? []) as $next) {
                    if (! isset($path[$next])) {
                        $walk($next, $target, $path);
                    }
                }
            };
            foreach ([[1, 3], [1, 5], [3, 5]] as [$from, $to]) {
                $walk($from, $to, []);
            }
            $actual = $corridors->select($graph, ['m:1' => true, 'm:3' => true, 'm:5' => true]);
            ksort($expected);
            ksort($actual);
            $this->assertSame($expected, $actual, 'Graph '.$mask);
        }
    }
}
