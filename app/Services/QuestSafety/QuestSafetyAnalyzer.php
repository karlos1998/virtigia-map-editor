<?php

namespace App\Services\QuestSafety;

use App\Enums\Profession;
use App\Services\GridPathfinder;

class QuestSafetyAnalyzer
{
    public const VERSION = 6;

    public function __construct(private readonly GridPathfinder $paths) {}

    public function analyze(WorldSnapshot $world, int $questId, array $settings = [], array $seeds = [], array $checkpoint = []): array
    {
        $maxStates = (int) ($settings['max_states'] ?? 20000);
        $started = microtime(true);
        $elapsed = (float) ($checkpoint['elapsed'] ?? 0);
        $checkpointed = (bool) ($settings['checkpointed'] ?? false);
        $deadline = $started + (float) ($checkpointed ? ($settings['slice_seconds'] ?? 5) : ($settings['max_seconds'] ?? 25));
        $navigator = new WorldNavigator($world, $this->paths, (int) ($settings['max_tiles'] ?? 1000000));
        $related = $world->relatedDialogs($questId);
        $caps = [];
        $levels = [1];
        $allowed = array_fill_keys($related, true);
        $steps = array_filter($world->data['steps'], fn ($s) => $s['quest_id'] === $questId);
        if ($steps === []) {
            return $this->empty('missing_quest_steps');
        }
        ksort($steps);
        $lastStep = max(array_keys($steps));
        $terminal = $steps[$lastStep];
        $isTerminal = ! ($terminal['visible_in_quest_list'] ?? true) && ! ($terminal['auto_advance_next_day'] ?? false) && ($terminal['auto_advance_to_step_id'] ?? null) === null && ($terminal['auto_progress'] ?? null) === null;
        $goalSteps = $settings['goal_steps'] ?? ($isTerminal ? [$lastStep] : []);
        $read = function (mixed $value, bool $includeRewards = true) use (&$read, &$caps, &$levels): void {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $entry) {
                if ($key === 'addItems' && ! $includeRewards) {
                    continue;
                }
                if (in_array($key, ['items', 'equippedItems', 'addItems'], true)) {
                    foreach (array_values((array) ($entry['value'] ?? [])) as $i => $item) {
                        if (is_numeric($item)) {
                            $caps[(int) $item] = max($caps[(int) $item] ?? 0, max(1, (int) (((array) ($entry['value2'] ?? []))[$i] ?? 1)) + 1);
                        }
                    }
                }
                if ($key === 'level' || $key === 'levelBelow') {
                    // Both rules flip exactly at value (>= value / < value), so value alone opens a new level band.
                    $levels[] = max(1, (int) ($entry['value'] ?? 1));
                }
                $read($entry, $includeRewards);
            }
        };
        foreach ($world->data['nodes'] as $node) {
            if (isset($allowed[$node['dialog_id']])) {
                $read($node);
            }
            if ($node['type'] === 'teleportation' || $node['type'] === 'shop') {
                $allowed[$node['dialog_id']] = true;
            }
            foreach ($node['options'] as $option) {
                if (in_array($option['additional_action'] ?? null, ['SHOW_DEPOSIT', 'SHOW_CLAN_DEPOSIT'], true)) {
                    $allowed[$node['dialog_id']] = true;
                }
            }
        }
        foreach ($world->data['doors'] as $door) {
            // A door opens at min_lvl and closes above max_lvl, matching WorldNavigator.
            if (($door['min_lvl'] ?? 0) > 0) {
                $levels[] = (int) $door['min_lvl'];
            }
            if (($door['max_lvl'] ?? 0) > 0) {
                $levels[] = (int) $door['max_lvl'] + 1;
            }
            if (isset($door['required_base_item_id'])) {
                $caps[$door['required_base_item_id']] = max(1, $caps[$door['required_base_item_id']] ?? 0);
            }
        }
        foreach ($world->data['nodes'] as $node) {
            foreach ((array) ($node['additional_actions']['addItems']['value'] ?? []) as $item) {
                if (isset($caps[$item])) {
                    $allowed[$node['dialog_id']] = true;
                }
            }
            foreach ($node['options'] as $option) {
                foreach ((array) ($option['additional_actions']['addItems']['value'] ?? []) as $item) {
                    if (isset($caps[$item])) {
                        $allowed[$node['dialog_id']] = true;
                    }
                }
            }
        }
        foreach ($world->data['shop_items'] as $slot) {
            if (! isset($caps[$slot['item_id']])) {
                continue;
            }
            $shop = $world->data['shops'][$slot['shop_id']] ?? [];
            $currency = $shop['currency_item_id'] ?? null;
            $price = $world->data['items'][$slot['item_id']]['specific_currency_price'] ?? null;
            if ($currency !== null && $price !== null) {
                $caps[$currency] = max($caps[$currency] ?? 0, max(1, (int) $price) * $caps[$slot['item_id']]);
            }
        }
        for ($pass = 0; $pass < 64; $pass++) {
            $beforeSlice = json_encode([array_keys($caps), array_keys($allowed)]);
            foreach ($world->data['nodes'] as $node) {
                if (isset($allowed[$node['dialog_id']])) {
                    $read($node, false);
                }
                foreach ([$node['additional_actions'], ...array_column($node['options'], 'additional_actions')] as $actions) {
                    foreach ((array) ($actions['addItems']['value'] ?? []) as $item) {
                        if (isset($caps[$item])) {
                            $allowed[$node['dialog_id']] = true;
                        }
                    }
                }
            }
            foreach ($world->data['edges'] as $edge) {
                $source = $edge['source_node_id'] ?? ($world->options[$edge['source_option_id']]['node_id'] ?? null);
                $dialog = $world->data['nodes'][$source]['dialog_id'] ?? null;
                if (isset($allowed[$dialog])) {
                    $read($edge['rules'], false);
                }
            }
            if ($beforeSlice === json_encode([array_keys($caps), array_keys($allowed)])) {
                break;
            }
        }
        $machine = new DialogMachine($world, $caps);
        $playerBase = [];
        $playerShops = [];
        $externalItems = [];
        foreach ($world->data['npcs'] as $npc) {
            if (! array_filter($npc['locations'], fn ($l) => ! ($world->data['maps'][$l['map_id']]['is_internal'] ?? false))) {
                continue;
            }
            $playerBase[$npc['base_npc_id']] = true;
            foreach ($world->nodesByDialog[$npc['dialog_id'] ?? 0] ?? [] as $node) {
                if ($node['type'] === 'shop' && isset($node['shop_id'])) {
                    $playerShops[$node['shop_id']] = true;
                }
            }
        }
        foreach ($world->data['shop_items'] as $slot) {
            if (isset($playerShops[$slot['shop_id']])) {
                $externalItems[$slot['item_id']] = true;
            }
        }
        foreach ($world->data['loot'] as $loot) {
            if (isset($playerBase[$loot['base_npc_id']])) {
                $externalItems[$loot['base_item_id']] = true;
            }
        }
        foreach ($world->data['renewable_items'] as $source) {
            if (! ($world->data['maps'][$source['map_id']]['is_internal'] ?? false)) {
                $externalItems[$source['base_item_id']] = true;
            }
        }
        $states = [];
        $parents = [];
        $reverse = [];
        $keys = [];
        $queue = [];
        $hazards = [];
        // Many paths (e.g. dying anywhere on a map) lead to the same hazard edge; only the first one is ever reported,
        // so repeats are dropped instead of growing the checkpoint by an order of magnitude.
        $hazardSeen = [];
        $hazardKey = fn (array $hazard): string => $hazard['from'].':'.$hazard['to'].':'.$hazard['event'].':'.($hazard['trace'][0]['item_id'] ?? '');
        $goals = [];
        $unknown = [];
        if ($goalSteps === []) {
            $unknown['missing_terminal_hidden_marker'] = true;
        }
        foreach ($world->data['quest_seasons'] ?? [] as $season) {
            if (($season['quest_id'] ?? null) === $questId) {
                $unknown['quest_season_availability'] = true;
            }
        }
        foreach ($world->data['npc_seasons'] ?? [] as $season) {
            foreach ($world->data['npcs'] as $npc) {
                if (isset($allowed[$npc['dialog_id'] ?? 0]) && $npc['base_npc_id'] === ($season['base_npc_id'] ?? null)) {
                    $unknown['npc_season_availability'] = true;
                }
            }
        }
        if ($pass >= 64) {
            $unknown['dependency_slice_budget'] = true;
        }
        $issues = [];
        $generated = 0;
        $key = function (array $s) use ($navigator): string {
            foreach (['items', 'counters', 'bindings', 'stored'] as $field) {
                ksort($s[$field]);
            }
            $s['position'] = $navigator->region($s['position']) ?? $s['position'];
            if ($s['node'] === null) {
                $s['npc'] = null;
            }

            return json_encode($s, JSON_THROW_ON_ERROR);
        };
        $add = function (array $s, ?int $parent, array $trace, ?string $hazard = null) use (&$states, &$parents, &$reverse, &$keys, &$queue, &$hazards, &$hazardSeen, $hazardKey, &$goals, &$generated, $key, $lastStep, $goalSteps, $maxStates, &$unknown): ?int {
            $signature = $key($s);
            if (isset($keys[$signature])) {
                $id = $keys[$signature];
            } else {
                if (count($states) >= $maxStates) {
                    $unknown['state_budget'] = true;

                    return null;
                }
                $id = count($states);
                $keys[$signature] = $id;
                $states[$id] = $s;
                $parents[$id] = [$parent, $trace];
                $queue[] = $id;
                if (in_array($s['step'], $goalSteps, true)) {
                    $goals[$id] = true;
                }
            }
            if ($parent !== null) {
                $reverse[$id][$parent] = true;
            }
            if ($hazard === null && $parent !== null && $states[$parent]['step'] !== $s['step'] && $s['step'] !== null && $s['step'] !== $lastStep) {
                $hazard = 'progress_branch';
            }
            if ($hazard !== null && $parent !== null) {
                $entry = ['from' => $parent, 'to' => $id, 'event' => $hazard, 'trace' => $trace];
                $seen = $hazardKey($entry);
                if (! isset($hazardSeen[$seen])) {
                    $hazardSeen[$seen] = true;
                    $hazards[] = $entry;
                }
            }
            $generated++;

            return $id;
        };
        $base = ['quest' => $questId, 'step' => null, 'items' => [], 'counters' => [], 'bindings' => [], 'stored' => [], 'facility' => null, 'position' => [], 'node' => null, 'visible' => [], 'npc' => null, 'level' => 1, 'profession' => 'w'];
        $levels = array_values(array_unique($settings['levels'] ?? $levels));
        sort($levels);
        $allProfessions = array_column(Profession::cases(), 'value');
        // Profession is read only by profession nodes, and only dialogs in $allowed are ever talked to.
        $professionMatters = array_filter($world->data['nodes'], fn ($node) => $node['type'] === 'profession' && isset($allowed[$node['dialog_id']])) !== [];
        $equivalentProfessions = $professionMatters ? null : $allProfessions;
        $profiles = $settings['professions'] ?? ($professionMatters ? $allProfessions : [$allProfessions[0]]);
        $maxProfiles = (int) ($settings['max_profiles'] ?? 0);
        $sampled = ! isset($settings['levels']) && $maxProfiles > 0 && count($profiles) * count($levels) > $maxProfiles;
        if ($sampled) {
            $levels = $this->sampleLevels($levels, $this->levelThresholds($world, $related), max(2, intdiv($maxProfiles, count($profiles))));
            $unknown['profile_sample'] = true;
        }
        if ($settings['profiles_only'] ?? false) {
            return ['professions' => $profiles, 'levels' => $levels, 'sampled' => $sampled];
        }
        if ($checkpoint === []) {
            if ($seeds !== []) {
                foreach ($seeds as $seed) {
                    $add([...$base, ...$seed], null, [['type' => 'seed', 'state' => $seed]]);
                }
            } else {
                foreach ($world->data['npcs'] as $npc) {
                    if ((int) ($npc['base']['type'] ?? 0) === 4) {
                        continue;
                    }
                    if (! in_array($npc['dialog_id'], $related, true)) {
                        continue;
                    }
                    foreach ($npc['locations'] as $location) {
                        if ($world->data['maps'][$location['map_id']]['is_internal'] ?? false) {
                            $unknown['quest_start_on_internal_map'] = true;

                            continue;
                        }
                        $point = $navigator->seed($location);
                        if ($point === null) {
                            $unknown['no_start_approach:'.$npc['id']] = true;

                            continue;
                        }
                        foreach ($profiles as $profession) {
                            foreach ($levels as $level) {
                                $seed = [...$base, 'position' => $point, 'profession' => $profession, 'level' => $level];
                                $start = $world->starts[$npc['dialog_id']] ?? null;
                                if ($start === null) {
                                    continue;
                                }
                                $possible = $this->canStart(new DialogMachine($world, $caps), $world, $start, [...$seed, 'npc' => $npc['id']]);
                                if ($possible) {
                                    $add($seed, null, [['type' => 'start', 'npc_id' => $npc['id'], 'position' => $point, 'profession' => $profession, 'level' => $level]]);
                                }
                            }
                        }
                    }
                }
            }
            if ($states === []) {
                $unknown['missing_start_route'] = true;
            }
        } else {
            foreach (['states', 'parents', 'reverse', 'keys', 'queue', 'hazards', 'goals', 'unknown', 'issues', 'generated'] as $name) {
                ${$name} = $checkpoint[$name];
            }
            foreach ($hazards as $hazard) {
                $hazardSeen[$hazardKey($hazard)] = true;
            }
            $machine->unknown = $checkpoint['machine_unknown'];
            $navigator->unknown = $checkpoint['navigator_unknown'];
        }
        $save = function (int $head, int $hazardCursor = 0) use (&$states, &$parents, &$reverse, &$keys, &$queue, &$hazards, &$goals, &$unknown, &$issues, &$generated, $machine, $navigator, $elapsed, $started): array {
            return ['paused' => true, 'checkpoint' => ['states' => $states, 'parents' => $parents, 'reverse' => $reverse, 'keys' => $keys, 'queue' => $queue, 'hazards' => $hazards, 'goals' => $goals, 'unknown' => $unknown, 'issues' => $issues, 'generated' => $generated, 'machine_unknown' => $machine->unknown, 'navigator_unknown' => $navigator->unknown, 'head' => $head, 'hazard_cursor' => $hazardCursor, 'elapsed' => $elapsed + microtime(true) - $started], 'metrics' => ['processed_states' => $head, 'queued_states' => count($queue), 'hazards' => $hazardCursor]];
        };
        $process = function (array $result, int $parent, array $prefix = []) use (&$process, $add, $world, $navigator, &$unknown, $caps): void {
            $s = $result['state'];
            $trace = [...$prefix, ...$result['trace']];
            $event = $result['event'] ?? null;
            if ($event === 'self_kill') {
                $respawn = $navigator->respawn($s['position']);
                if ($respawn === null) {
                    $unknown['unresolved_death'] = true;

                    return;
                }
                $s['position'] = $respawn;
                $add($s, $parent, [...$trace, ['type' => 'respawn', 'position' => $respawn]], 'death');

                return;
            }
            if (in_array($event, ['battle', 'kill_and_loot', 'kill'], true)) {
                $respawn = $navigator->respawn($s['position']);
                if ($event === 'battle' && $respawn !== null) {
                    $add([...$s, 'position' => $respawn], $parent, [...$trace, ['type' => 'battle_loss', 'position' => $respawn]], 'battle_loss');
                } elseif ($event === 'battle') {
                    $unknown['unresolved_battle_respawn'] = true;
                }
                $npc = $world->data['npcs'][$s['npc']] ?? [];
                $baseId = $npc['base_npc_id'] ?? null;
                $won = $s;
                $lootItems = [];
                foreach ($world->lootByBaseNpc[$baseId] ?? [] as $loot) {
                    $item = $loot['base_item_id'];
                    if ($loot['base_npc_id'] === $baseId && isset($caps[$item])) {
                        $won['items'][$item] = min($caps[$item], ($won['items'][$item] ?? 0) + 1);
                        $lootItems[] = $item;
                    }
                }
                $add($won, $parent, [...$trace, ['type' => 'battle_win', 'npc_id' => $s['npc'], 'items' => $lootItems]]);
                if ($lootItems !== []) {
                    $add($s, $parent, [...$trace, ['type' => 'loot_rejected_or_unassigned', 'items' => $lootItems]], 'loot_rejected');
                    $unknown['loot_group_and_overflow_contract'] = true;
                }

                return;
            }
            if ($event === 'shop') {
                foreach ($world->data['shop_items'] as $item) {
                    if ($item['shop_id'] !== $result['shop_id'] || ! isset($caps[$item['item_id']])) {
                        continue;
                    }
                    $bought = $s;
                    $shop = $world->data['shops'][$item['shop_id']] ?? [];
                    $currency = $shop['currency_item_id'] ?? null;
                    $price = $world->data['items'][$item['item_id']]['specific_currency_price'] ?? null;
                    if ($currency !== null && $price !== null) {
                        if (($s['items'][$currency] ?? 0) < (int) $price) {
                            continue;
                        }
                        $bought['items'][$currency] -= (int) $price;
                        if ($bought['items'][$currency] === 0) {
                            unset($bought['items'][$currency]);
                        }
                        $bought['items'][$item['item_id']] = min($caps[$item['item_id']], ($s['items'][$item['item_id']] ?? 0) + 1);
                    } else {
                        $bought['items'][$item['item_id']] = $caps[$item['item_id']];
                        $unknown['shop_currency_and_affordability'] = true;
                    }
                    if ($shop['binds_items_permanently'] ?? false) {
                        $bought['bindings'][$item['item_id']] = 'permanentlyBounded';
                    }
                    $add($bought, $parent, [...$trace, ['type' => 'buy', 'shop_id' => $item['shop_id'], 'item_id' => $item['item_id']]]);
                }
            }
            if ($event === 'deposit') {
                $s['facility'] = 'deposit';
                $unknown['shared_account_deposit_recovery'] = true;
            }
            $add($s, $parent, $trace);
        };
        $head = (int) ($checkpoint['head'] ?? 0);
        $sliceStart = $head;
        if ($checkpointed) {
            $deadline = microtime(true) + (float) ($settings['slice_seconds'] ?? 5);
        }
        for (; $head < count($queue); $head++) {
            if (microtime(true) > $deadline || ($checkpointed && $head - $sliceStart >= (int) ($settings['slice_states'] ?? 500))) {
                $unknown['time_budget'] = true;
                break;
            }
            $id = $queue[$head];
            $s = $states[$id];
            if (in_array($s['step'], $goalSteps, true)) {
                continue;
            }
            if ($s['facility'] === 'deposit') {
                $add([...$s, 'facility' => null], $id, [['type' => 'close_deposit']], 'deposit_closed');
                foreach ($s['items'] as $itemId => $quantity) {
                    $item = $world->data['items'][$itemId] ?? [];
                    if (($item['category'] ?? null) === 'quests' || ($item['attributes']['isNonStoreableInDeposit'] ?? false)) {
                        continue;
                    }
                    $stored = $s;
                    $stored['stored'][$itemId] = min($caps[$itemId] ?? $quantity, ($stored['stored'][$itemId] ?? 0) + $quantity);
                    unset($stored['items'][$itemId]);
                    $add($stored, $id, [['type' => 'store_in_deposit', 'item_id' => $itemId, 'quantity' => $quantity]]);
                }
                foreach ($s['stored'] as $itemId => $quantity) {
                    $taken = $s;
                    $taken['items'][$itemId] = min($caps[$itemId] ?? $quantity, ($taken['items'][$itemId] ?? 0) + $quantity);
                    unset($taken['stored'][$itemId]);
                    $add($taken, $id, [['type' => 'take_from_deposit', 'item_id' => $itemId, 'quantity' => $quantity]]);
                }

                continue;
            }
            if ($s['node'] !== null) {
                $closed = [...$s, 'node' => null, 'visible' => []];
                $add($closed, $id, [['type' => 'interrupt', 'node_id' => $s['node']]], 'interruption');
                foreach ($s['visible'] as $optionId) {
                    foreach ($machine->click($s, $optionId) as $result) {
                        $process($result, $id);
                    }
                }
                foreach ($machine->timeout($s) as $result) {
                    $process($result, $id);
                }
            } else {
                $reachable = $navigator->reachable($s);
                if ($s['step'] !== null) {
                    foreach (array_keys($reachable['regions']) as $region) {
                        $point = $navigator->representative($region);
                        if (! isset($reachable['can_return'][$region])) {
                            $add([...$s, 'position' => $point], $id, [['type' => 'leave_through_directed_passage', 'from' => $s['position'], 'to' => $point, 'route_of' => [$id, 'region', $region]]], 'map_exit');
                        }
                        $respawn = $navigator->respawn($point);
                        if ($respawn !== null) {
                            $add([...$s, 'position' => $respawn], $id, [['type' => 'death_on_route', 'from' => $point, 'to' => $respawn, 'route_of' => [$id, 'region', $region]]], 'death');
                        }
                    }
                }
                foreach ($reachable['npcs'] as $npcKey => $npc) {
                    if (! isset($allowed[$npc['dialog_id'] ?? 0])) {
                        continue;
                    }
                    $start = $world->starts[$npc['dialog_id']] ?? null;
                    if ($start === null) {
                        continue;
                    }
                    $at = [...$s, 'position' => $npc['approach'], 'npc' => $npc['id']];
                    foreach ($machine->edges($world->edgesByNode[$start] ?? [], $at) as $edge) {
                        foreach ($machine->enter($edge, $at) as $result) {
                            $process($result, $id, [['type' => 'visit', 'npc_id' => $npc['id'], 'dialog_id' => $npc['dialog_id'], 'from' => $s['position'], 'to' => $npc['approach'], 'route_of' => [$id, 'npc', $npcKey]]]);
                        }
                    }
                }
                foreach ($world->data['renewable_items'] as $item) {
                    if (! isset($caps[$item['base_item_id']])) {
                        continue;
                    }
                    foreach (array_keys($reachable['regions']) as $region) {
                        if ($navigator->near($region, $item, 0) === null) {
                            continue;
                        }
                        $picked = $s;
                        $picked['items'][$item['base_item_id']] = $caps[$item['base_item_id']];
                        $add($picked, $id, [['type' => 'gather', 'item_id' => $item['base_item_id'], 'position' => $item]]);
                        break;
                    }
                }
                foreach ($reachable['npcs'] as $npc) {
                    foreach ($world->lootByBaseNpc[$npc['base_npc_id']] ?? [] as $loot) {
                        $item = $loot['base_item_id'];
                        if ($loot['base_npc_id'] !== $npc['base_npc_id'] || ! isset($caps[$item]) || ($npc['base']['category'] ?? null) !== 'MOB' || ($npc['dialog_id'] ?? null) !== null) {
                            continue;
                        }
                        $gained = $s;
                        $gained['items'][$item] = $caps[$item];
                        $add($gained, $id, [['type' => 'farm_loot', 'npc_id' => $npc['id'], 'item_id' => $item, 'position' => $npc['approach']]]);
                        $unknown['farm_combat_success'] = true;
                    }
                }
                $progress = $steps[$s['step']]['auto_progress'] ?? null;
                if ($progress !== null) {
                    $can = true;
                    if ($progress['type'] === 'mobs') {
                        foreach ($progress['mobs'] as $target) {
                            $found = false;
                            foreach ($reachable['npcs'] as $npc) {
                                if (($npc['dialog_id'] ?? null) !== null) {
                                    continue;
                                }
                                if (($target['base_npc_id'] ?? null) === $npc['base_npc_id']) {
                                    $found = true;
                                }
                                foreach ($world->speciesByBaseNpc[$npc['base_npc_id']] ?? [] as $species) {
                                    if (($target['mob_species_id'] ?? null) === $species['mob_species_id'] && $species['base_npc_id'] === $npc['base_npc_id']) {
                                        $found = true;
                                    }
                                }
                            }
                            $can = $can && $found;
                        }
                        $unknown['kill_objective_respawns'] = true;
                    }
                    $following = array_values(array_filter(array_keys($steps), fn ($step) => $step > $s['step']))[0] ?? null;
                    if ($can && $following !== null) {
                        $add([...$s, 'step' => $following], $id, [['type' => 'auto_progress', 'from' => $s['step'], 'to' => $following, 'objective' => $progress]]);
                    }
                }
                if ($steps[$s['step']]['auto_advance_next_day'] ?? false) {
                    $next = $steps[$s['step']]['auto_advance_to_step_id'] ?? null;
                    if ($next !== null) {
                        $add([...$s, 'step' => $next], $id, [['type' => 'daily_reset', 'to' => $next]]);
                    } else {
                        $add([...$s, 'step' => null], $id, [['type' => 'daily_reset', 'to' => null]]);
                    }
                }
            }
            if ($s['step'] !== null) {
                $respawn = $navigator->respawn($s['position']);
                if ($respawn !== null) {
                    $add([...$s, 'node' => null, 'visible' => [], 'position' => $respawn], $id, [['type' => 'death', 'from' => $s['position'], 'to' => $respawn]], 'death');
                }
                foreach ($s['items'] as $itemId => $quantity) {
                    $item = $world->data['items'][$itemId] ?? null;
                    if ($item === null) {
                        $unknown['missing_item:'.$itemId] = true;

                        continue;
                    }
                    if (($item['category'] ?? null) === 'quests') {
                        continue;
                    }
                    $lost = $s;
                    unset($lost['items'][$itemId],$lost['bindings'][$itemId]);
                    $lost['node'] = null;
                    $lost['visible'] = [];
                    $add($lost, $id, [['type' => 'destroy_item', 'item_id' => $itemId, 'quantity' => $quantity]], 'item_loss');
                }
                $exits = 0;
                $exitRegions = [];
                $teleportItems = array_filter($world->data['items'], fn ($item) => isset($item['attributes']['teleportTo']) && ($item['category'] ?? null) === 'consumable' && (($s['items'][$item['id']] ?? 0) > 0 || (! isset($caps[$item['id']]) && isset($externalItems[$item['id']]))));
                usort($teleportItems, fn ($a, $b) => [($s['items'][$b['id']] ?? 0) > 0, $a['id']] <=> [($s['items'][$a['id']] ?? 0) > 0, $b['id']]);
                foreach ($teleportItems as $item) {
                    if ($world->data['maps'][$s['position']['map_id']]['is_teleport_locked'] ?? false) {
                        break;
                    }
                    $teleport = $item['attributes']['teleportTo'] ?? null;
                    if (! is_array($teleport) || count($teleport) < 3) {
                        continue;
                    }
                    if (($item['attributes']['needLevel'] ?? 1) > $s['level']) {
                        continue;
                    }
                    [$map,$x,$y] = $teleport;
                    $owned = ($s['items'][$item['id']] ?? 0) > 0;
                    if (! $owned && ++$exits > (int) ($settings['max_external_teleports'] ?? 16)) {
                        $unknown['external_teleport_budget'] = true;
                        break;
                    }
                    $to = ['map_id' => (int) $map, 'x' => (int) $x, 'y' => (int) $y];
                    if ($world->data['maps'][$to['map_id']]['is_internal'] ?? false) {
                        continue;
                    }
                    $targetRegion = $navigator->region($to);
                    if ($targetRegion === null || isset($exitRegions[$targetRegion]) || $targetRegion === $navigator->region($s['position'])) {
                        continue;
                    }
                    $exitRegions[$targetRegion] = true;
                    $teleported = [...$s, 'node' => null, 'visible' => [], 'position' => $to];
                    if ($owned && ($item['attributes']['quantity'] ?? 0) > 0) {
                        $teleported['items'][$item['id']]--;
                        if ($teleported['items'][$item['id']] === 0) {
                            unset($teleported['items'][$item['id']]);
                        }
                    }
                    $add($teleported, $id, [['type' => $owned ? 'use_teleport_item' : 'external_teleport', 'item_id' => $item['id'], 'to' => $to, 'assumption' => $owned ? 'Przedmiot jest w modelowanym ekwipunku.' : 'Gracz mógł wcześniej zdobyć zwój z istniejącego źródła świata.']], 'voluntary_exit');
                    if (! $owned) {
                        $unknown['external_teleport_ownership'] = true;
                    }
                }
            }
        }
        if ($checkpointed && $head < count($queue) && $elapsed + microtime(true) - $started < (float) ($settings['max_seconds'] ?? 300)) {
            unset($unknown['time_budget']);

            return $save($head);
        }
        $canFinish = $goals;
        $back = array_keys($goals);
        for ($i = 0; $i < count($back); $i++) {
            foreach (array_keys($reverse[$back[$i]] ?? []) as $parent) {
                if (! isset($canFinish[$parent])) {
                    $canFinish[$parent] = true;
                    $back[] = $parent;
                }
            }
        }
        $incomplete = $head < count($queue) || isset($unknown['state_budget']);
        $uncertainty = [...array_keys($unknown), ...array_keys($machine->unknown), ...array_keys($navigator->unknown), ...array_map(fn ($t) => 'missing_table:'.$t, $world->data['missing_tables'] ?? [])];
        $profilesStarted = [];
        foreach ($parents as $id => [$parent,$_]) {
            if ($parent === null) {
                $profile = $states[$id]['profession'].':'.$states[$id]['level'];
                $profilesStarted[$profile][] = $id;
            }
        }
        if ($goals !== []) {
            foreach ($profilesStarted as $profile => $ids) {
                if (array_filter($ids, fn ($id) => isset($canFinish[$id])) !== []) {
                    continue;
                }
                $issues['profile:'.$profile] = ['fingerprint' => hash('sha256', $questId.':profile:'.$profile), 'code' => 'profile_no_completion', 'severity' => 'error', 'certainty' => $uncertainty === [] && ! $incomplete ? 'confirmed_in_model' : 'suspected', 'quest_id' => $questId, 'step_id' => null, 'dialog_id' => null, 'node_id' => null, 'title' => 'Brak zakończenia dla profilu '.$profile, 'message' => 'Inne badane profile mogą zakończyć zadanie. Ten profil nie ma drogi do końca w zbadanym grafie.', 'trace' => $this->withRoutes($this->trace($ids[0], $parents), $states, $navigator), 'routes' => [], 'assumptions' => $uncertainty, 'professions' => [explode(':', $profile)[0]]];
            }
        }
        $hazardStart = (int) ($checkpoint['hazard_cursor'] ?? 0);
        foreach (array_slice($hazards, $hazardStart, preserve_keys: true) as $hazardIndex => $hazard) {
            if ($checkpointed && (microtime(true) > $deadline || $hazardIndex - $hazardStart >= (int) ($settings['slice_hazards'] ?? 50))) {
                if ($elapsed + microtime(true) - $started < (float) ($settings['max_seconds'] ?? 300)) {
                    return $save($head, $hazardIndex);
                }
                $incomplete = true;
                $uncertainty[] = 'evaluation_budget';
                break;
            }
            if (isset($canFinish[$hazard['to']]) || ! isset($canFinish[$hazard['from']])) {
                continue;
            }
            $after = $states[$hazard['to']];
            $before = $states[$hazard['from']];
            $itemId = $hazard['trace'][0]['item_id'] ?? null;
            $fingerprint = hash('sha256', json_encode([$questId, $hazard['event'], $after['step'], $after['position']['map_id'], $before['node'], $itemId]));
            if (isset($issues[$fingerprint])) {
                $issues[$fingerprint]['professions'][] = $after['profession'];

                continue;
            }
            $trace = $this->trace($hazard['from'], $parents);
            $route = [];
            foreach ($trace as $entry) {
                if ($entry['type'] === 'visit' && $entry['from']['map_id'] === $entry['to']['map_id']) {
                    $route[] = $navigator->witness($entry['from'], $entry['to'], 0);
                }
            }
            $issues[$fingerprint] = ['fingerprint' => $fingerprint, 'code' => 'unrecoverable_'.$hazard['event'], 'severity' => 'error',
                'certainty' => ! $incomplete && $uncertainty === [] ? 'confirmed_in_model' : 'suspected',
                'quest_id' => $questId, 'step_id' => $after['step'], 'dialog_id' => $world->data['nodes'][$before['node']]['dialog_id'] ?? null, 'node_id' => $before['node'],
                'title' => 'Brak drogi wznowienia: '.(['death' => 'po śmierci', 'battle_loss' => 'po przegranej walce', 'loot_rejected' => 'po nieodebraniu łupu', 'item_loss' => 'po utracie przedmiotu', 'interruption' => 'po przerwaniu rozmowy', 'voluntary_exit' => 'po wyjściu zwojem', 'map_exit' => 'po opuszczeniu lokacji przejściem', 'deposit_closed' => 'po odłożeniu przedmiotu i zamknięciu depozytu', 'progress_branch' => 'po wyborze odpowiedzi zmieniającej etap'][$hazard['event']] ?? $hazard['event']),
                'message' => 'Przed zdarzeniem istnieje droga do końca. Po nim wyszukiwanie nie znajduje zakończenia, również po ponownej rozmowie, odzyskaniu przedmiotu i skorzystaniu z dostępnych przejść.',
                'scenario' => $hazard['event'], 'before' => $before, 'after' => $after, 'trace' => $this->withRoutes([...$trace, ...$hazard['trace']], $states, $navigator), 'routes' => $route,
                'return_diagnostics' => $this->diagnose($world, $after, $navigator, $related),
                'professions' => [$after['profession']], 'assumptions' => $uncertainty,
                'suggestion' => 'Dodaj dostępne na tym etapie ponowne wejście, wydanie przedmiotu lub ponowienie walki. Sprawdź wskazaną drogę i stan po zdarzeniu.'];
        }
        if ($goals === []) {
            $issues['no_completion'] = ['fingerprint' => hash('sha256', $questId.':no_completion'), 'code' => 'no_completion', 'severity' => 'error', 'certainty' => $uncertainty === [] && ! $incomplete ? 'confirmed_in_model' : 'suspected', 'quest_id' => $questId, 'step_id' => null, 'dialog_id' => null, 'node_id' => null, 'title' => 'Nie znaleziono drogi do zakończenia', 'message' => 'Żaden z badanych stanów początkowych nie prowadzi do ostatniego etapu. Sprawdź brakujące źródła przedmiotów, warunki i dojścia.', 'trace' => [], 'routes' => [], 'assumptions' => $uncertainty, 'professions' => $profiles];
        }
        if ($equivalentProfessions !== null) {
            // One representative profession was explored, so its findings hold for every profession.
            foreach ($issues as &$issue) {
                $issue['professions'] = $equivalentProfessions;
            }
            unset($issue);
            $profiles = $equivalentProfessions;
        }

        return ['version' => self::VERSION, 'status' => $incomplete ? 'incomplete' : ($uncertainty === [] ? 'analyzed' : 'conditional'), 'complete' => ! $incomplete && $uncertainty === [],
            'quest_id' => $questId, 'issues' => array_values($issues), 'uncertainty' => array_values(array_unique($uncertainty)),
            'metrics' => ['states' => count($states), 'transitions' => $generated, 'finishing_states' => count($goals), 'recoverable_states' => count($canFinish), 'hazards' => count($hazards)],
            'model' => ['movement' => 'four_neighbours', 'npc_interaction' => 'Chebyshev <= 1, matching NpcService', 'mobs' => 'optimistically defeatable; not permanent walls', 'profiles' => $profiles, 'levels' => $levels, 'item_caps' => $caps, 'goal_steps' => $goalSteps],
            'limits' => ['max_states' => $maxStates, 'max_seconds' => $settings['max_seconds'] ?? 25]];
    }

    /**
     * Level bands that the quest's own dialogs open; doors and shared dialogs add many more bands.
     *
     * @param  list<int>  $dialogs
     * @return list<int>
     */
    private function levelThresholds(WorldSnapshot $world, array $dialogs): array
    {
        $dialogs = array_fill_keys($dialogs, true);
        $thresholds = [];
        $collect = function (mixed $value) use (&$collect, &$thresholds): void {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $entry) {
                if (($key === 'level' || $key === 'levelBelow') && is_array($entry)) {
                    $thresholds[] = max(1, (int) ($entry['value'] ?? 1));
                }
                $collect($entry);
            }
        };
        foreach ($world->data['nodes'] as $node) {
            if (isset($dialogs[$node['dialog_id']])) {
                $collect($node);
            }
        }
        foreach ($world->data['edges'] as $edge) {
            $source = $edge['source_node_id'] ?? ($world->options[$edge['source_option_id']]['node_id'] ?? null);
            if (isset($dialogs[$world->data['nodes'][$source]['dialog_id'] ?? null])) {
                $collect($edge['rules'] ?? []);
            }
        }

        return array_values(array_unique($thresholds));
    }

    /**
     * Keeps level 1 and every band the quest itself opens, then spreads the remaining slots evenly over other bands.
     *
     * @param  list<int>  $levels  sorted band representatives
     * @param  list<int>  $preferred
     * @return list<int>
     */
    private function sampleLevels(array $levels, array $preferred, int $keep): array
    {
        $even = function (array $values, int $count): array {
            if ($count <= 0 || $values === []) {
                return [];
            }
            if (count($values) <= $count) {
                return $values;
            }
            $last = count($values) - 1;

            return array_map(fn (int $i) => $values[$count === 1 ? 0 : (int) round($i * $last / ($count - 1))], range(0, $count - 1));
        };
        $chosen = array_values(array_intersect($levels, [1, ...$preferred]));
        if (count($chosen) > $keep) {
            $chosen = $even($chosen, $keep);
        } else {
            $chosen = [...$chosen, ...$even(array_values(array_diff($levels, $chosen)), $keep - count($chosen))];
        }
        $chosen = array_values(array_unique($chosen));
        sort($chosen);

        return $chosen;
    }

    /**
     * BFS edges keep only a reference to their route (parent state + region or NPC), because routes are
     * deterministic per state and storing them on every edge made checkpoints tens of MB. Expand them for reports only.
     */
    private function withRoutes(array $trace, array $states, WorldNavigator $navigator): array
    {
        foreach ($trace as &$entry) {
            if (! isset($entry['route_of'])) {
                continue;
            }
            [$stateId, $kind, $key] = $entry['route_of'];
            $reachable = isset($states[$stateId]) ? $navigator->reachable($states[$stateId]) : ['routes' => [], 'npcs' => []];
            $entry['route'] = $kind === 'npc' ? ($reachable['npcs'][$key]['route'] ?? []) : ($reachable['routes'][$key] ?? []);
            unset($entry['route_of']);
        }
        unset($entry);

        return $trace;
    }

    private function trace(int $id, array $parents): array
    {
        $chunks = [];
        $seen = [];
        while (! isset($seen[$id]) && isset($parents[$id])) {
            $seen[$id] = true;
            [$parent,$trace] = $parents[$id];
            $chunks[] = $trace;
            if ($parent === null) {
                break;
            } $id = $parent;
        }

        return array_merge(...array_reverse($chunks));
    }

    private function diagnose(WorldSnapshot $world, array $state, WorldNavigator $navigator, array $dialogs): array
    {
        $reachable = $navigator->reachable($state);
        $seen = array_column($reachable['npcs'], 'id');
        $diagnostics = [];
        foreach ($world->data['npcs'] as $npc) {
            if (! in_array($npc['dialog_id'], $dialogs, true) || in_array($npc['id'], $seen, true)) {
                continue;
            }
            foreach ($npc['locations'] as $goal) {
                $entry = null;
                foreach (array_keys($reachable['regions']) as $region) {
                    if ($navigator->representative($region)['map_id'] === $goal['map_id']) {
                        $entry = $navigator->representative($region);
                        break;
                    }
                }
                $probe = $entry === null ? ['status' => 'no_accessible_map_entry', 'path' => []] : $navigator->witness($entry, $goal);
                $unblocked = $entry === null ? ['path' => []] : $this->paths->find($world->map($goal['map_id']), $entry, $goal, [], 1);
                $blockers = [];
                $map = $world->map($goal['map_id']);
                foreach ($unblocked['path'] as $point) {
                    $id = $navigator->blockers($goal['map_id'])[$point['y'] * ($map['width'] ?? 0) + $point['x']] ?? null;
                    if ($id !== null) {
                        $blockers[$id] = $world->data['npcs'][$id]['base']['name'] ?? ('NPC #'.$id);
                    }
                }
                $diagnostics[] = ['npc_id' => $npc['id'], 'dialog_id' => $npc['dialog_id'], 'name' => $npc['base']['name'] ?? ('NPC #'.$npc['id']), 'target' => $goal, 'entry' => $entry, 'route' => $probe, 'path_ignoring_npcs' => $unblocked['path'], 'blocking_npcs' => $blockers];
                if (count($diagnostics) >= 12) {
                    return $diagnostics;
                }
            }
        }

        return $diagnostics;
    }

    private function canStart(DialogMachine $machine, WorldSnapshot $world, int $start, array $state): bool
    {
        $queue = [];
        $seen = [];
        foreach ($machine->edges($world->edgesByNode[$start] ?? [], $state) as $edge) {
            array_push($queue, ...$machine->enter($edge, $state));
        }
        for ($i = 0; $i < count($queue) && $i < 500; $i++) {
            $s = $queue[$i]['state'];
            if ($s['step'] !== null) {
                return true;
            }
            $key = json_encode([$s['node'], $s['items'], $s['counters']]);
            if (isset($seen[$key]) || $s['node'] === null) {
                continue;
            }
            $seen[$key] = true;
            foreach ($s['visible'] as $option) {
                array_push($queue, ...$machine->click($s, $option));
            }
        }

        return false;
    }

    private function empty(string $reason): array
    {
        return ['version' => self::VERSION, 'status' => 'incomplete', 'complete' => false, 'issues' => [], 'uncertainty' => [$reason], 'metrics' => []];
    }
}
