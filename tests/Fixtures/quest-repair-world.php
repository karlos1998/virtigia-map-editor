<?php

$option = fn ($id, $rules = []) => ['id' => $id, 'label' => 'Odpowiedź '.$id, 'order' => 0, 'rules' => $rules, 'additional_actions' => [], 'additional_action' => null];
$node = fn ($id, $type, $options = [], $actions = []) => ['id' => $id, 'dialog_id' => 1, 'type' => $type, 'content' => 'Tekst '.$id, 'action_data' => [], 'additional_actions' => $actions, 'options' => $options];
$edge = fn ($id, $source, $option, $target, $rules = []) => ['id' => $id, 'source_node_id' => $source, 'source_option_id' => $option, 'target_node_id' => $target, 'rules' => $rules, 'source_handle' => null];
$stage = ['questStep' => ['value' => ['s-10']]];

return ['hash' => str_repeat('a', 64), 'quests' => [1 => ['id' => 1, 'name' => 'Wymiana']],
    'steps' => [10 => ['id' => 10, 'quest_id' => 1, 'visible_in_quest_list' => true], 20 => ['id' => 20, 'quest_id' => 1, 'visible_in_quest_list' => false]],
    'nodes' => [1 => $node(1, 'start'), 2 => $node(2, 'special', [$option(2, ['questBeforeStep' => ['value' => ['q-1']]])]), 3 => $node(3, 'special', [$option(3)], ['setQuestStep' => ['value' => 10], 'addItems' => ['value' => [100]]]), 4 => $node(4, 'special', [$option(4, [...$stage, 'items' => ['value' => [100], 'value2' => [1], 'consume' => true]])]), 5 => $node(5, 'special', [$option(5)]), 6 => $node(6, 'special', [], ['setQuestStep' => ['value' => 20]])],
    'edges' => [$edge(1, 1, null, 4, $stage), $edge(2, 1, null, 2), $edge(3, 2, 2, 3), $edge(4, 3, 3, 4), $edge(5, 4, 4, 5), $edge(6, 5, 5, 6)],
    'maps' => [1 => ['id' => 1, 'name' => 'Mapa', 'width' => 3, 'height' => 3, 'collision' => '000000000', 'respawn_point_id' => 1]],
    'npcs' => [1 => ['id' => 1, 'dialog_id' => 1, 'base_npc_id' => 1, 'base' => ['type' => 0, 'category' => 'NPC', 'name' => 'Alchemik'], 'locations' => [['id' => 1, 'map_id' => 1, 'x' => 1, 'y' => 1]]]],
    'doors' => [], 'items' => [100 => ['id' => 100, 'name' => 'Składnik', 'category' => 'quests', 'attributes' => []]], 'loot' => [], 'shop_items' => [], 'renewable_items' => [],
    'respawns' => [1 => ['map_id' => 1, 'x' => 0, 'y' => 1]], 'missing_tables' => [], 'species' => []];
