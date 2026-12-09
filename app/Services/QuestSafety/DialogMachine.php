<?php

namespace App\Services\QuestSafety;

use App\Enums\MinigameOutcome;
use App\Enums\Profession;

class DialogMachine
{
    public array $unknown = [];

    public function __construct(private readonly WorldSnapshot $world, private readonly array $itemCaps = [], private readonly int $counterCap = 1000) {}

    /** Three-valued check: unknown conditions must never prove a route impossible. */
    public function check(array $rules, array $state): ?bool
    {
        $unknown = false;
        foreach ($rules as $kind => $rule) {
            $v = $rule['value'] ?? null;
            $v2 = $rule['value2'] ?? null;
            $result = true;
            if (in_array($kind, ['questStep', 'questBeforeStep', 'questAfterStep'], true)) {
                $checks = [];
                $quests = [];
                foreach ((array) $v as $ref) {
                    if (! is_string($ref) || ! preg_match('/^([qs])[-:](\d+)$/D', $ref, $match)) {
                        $checks[] = null;

                        continue;
                    }
                    $id = (int) $match[2];
                    $quest = $match[1] === 'q' ? $id : ($this->world->stepQuests[$id] ?? null);
                    if ($quest !== $state['quest']) {
                        $checks[] = null;

                        continue;
                    }
                    if ($match[1] === 'q') {
                        $quests[] = $kind === 'questStep' ? $state['step'] !== null : $state['step'] === null;
                    } else {
                        $checks[] = $state['step'] !== null && match ($kind) {
                            'questStep' => $state['step'] === $id, 'questBeforeStep' => $state['step'] < $id, default => $state['step'] > $id
                        };
                    }
                }
                if ($quests !== []) {
                    $checks[] = ! in_array(false, $quests, true);
                }
                $result = in_array(true, $checks, true) ? true : (in_array(null, $checks, true) ? null : false);
            } elseif ($kind === 'items' || $kind === 'equippedItems') {
                foreach (array_values((array) $v) as $i => $item) {
                    if ($kind === 'equippedItems') {
                        $result = null;

                        continue;
                    }
                    if (($state['items'][(int) $item] ?? 0) < max(1, (int) (((array) $v2)[$i] ?? 1))) {
                        $result = false;
                        break;
                    }
                }
            } elseif ($kind === 'level') {
                $result = $state['level'] >= (int) $v;
            } elseif ($kind === 'levelBelow') {
                $result = $state['level'] < (int) $v;
            } elseif ($kind === 'dialogCounter') {
                if (($this->world->data['counters'][(int) $v]['scope'] ?? 'character') !== 'character') {
                    $this->unknown['shared_counter:'.$v] = true;
                }
                $actual = $state['counters'][(int) $v] ?? null;
                if ($actual === null) {
                    $result = null;
                } else {
                    [$operator,$value] = is_array($v2) ? [$v2[0] ?? '=', $v2[1] ?? 0] : ['=', 0];
                    $result = match ($operator) {
                        '=', '==' => $actual == $value, '!=' => $actual != $value, '>' => $actual > $value, '>=' => $actual >= $value, '<' => $actual < $value, '<=' => $actual <= $value, default => null
                    };
                }
            } elseif ($kind === 'percentageChance') {
                $result = (float) $v <= 0 ? false : ((float) $v >= 100 ? true : null);
            } else {
                $result = null;
            }
            if ($result === false) {
                return false;
            }
            if ($result === null) {
                $unknown = true;
                $this->unknown['rule:'.$kind] = true;
            }
        }

        return $unknown ? null : true;
    }

    public function edges(array $edges, array $state): array
    {
        usort($edges, fn ($a, $b): int => [count($b['rules']), $a['id']] <=> [count($a['rules']), $b['id']]);
        $choices = [];
        foreach ($edges as $edge) {
            $result = $this->check($edge['rules'], $state);
            if ($result === false) {
                continue;
            }
            $choices[] = $edge;
            if ($result === true) {
                break;
            }
        }

        return $choices;
    }

    public function consume(array $rules, array $state): array
    {
        foreach ($rules as $kind => $rule) {
            if (! ($rule['consume'] ?? false)) {
                continue;
            }
            if ($kind === 'items') {
                foreach (array_values((array) ($rule['value'] ?? [])) as $i => $item) {
                    $state['items'][$item] = max(0, ($state['items'][$item] ?? 0) - max(1, (int) (((array) ($rule['value2'] ?? []))[$i] ?? 1)));
                    if ($state['items'][$item] === 0) {
                        unset($state['items'][$item]);
                    }
                }
            }
        }

        return $state;
    }

    public function actions(array $actions, array $state): array
    {
        foreach ($actions as $kind => $action) {
            $v = $action['value'] ?? null;
            switch ($kind) {
                case 'setQuestStep':
                    if (($this->world->stepQuests[(int) $v] ?? null) === $state['quest']) {
                        $state['step'] = (int) $v;
                    } else {
                        $this->unknown['foreign_quest_action'] = true;
                    }
                    break;
                case 'addItems':
                    foreach (array_values((array) $v) as $i => $item) {
                        if (! isset($this->itemCaps[$item])) {
                            continue;
                        }
                        $amount = ($state['items'][$item] ?? 0) + max(1, (int) (((array) ($action['value2'] ?? []))[$i] ?? 1));
                        if ($amount > $this->itemCaps[$item]) {
                            $this->unknown['inventory_saturation:'.$item] = true;
                        }
                        $state['items'][$item] = min($this->itemCaps[$item], $amount);
                        $binding = ((array) ($action['bindings'] ?? []))[$i] ?? null;
                        if ($binding !== null) {
                            $state['bindings'][$item] = $binding;
                        }
                    }
                    break;
                case 'addDialogCounter':
                    if (! array_key_exists((int) $v, $state['counters'])) {
                        $this->unknown['initial_counter_value_assumed_zero:'.$v] = true;
                    }
                    $quantity = (int) ($action['value2'] ?? 1);
                    if (abs(($state['counters'][(int) $v] ?? 0) + $quantity) > $this->counterCap) {
                        $this->unknown['counter_saturation:'.$v] = true;
                    }
                    $state['counters'][(int) $v] = max(-$this->counterCap, min($this->counterCap, ($state['counters'][(int) $v] ?? 0) + $quantity));
                    break;
                case 'resetDialogCounter': $state['counters'][(int) $v] = 0;
                    break;
                case 'addExp': case 'addExpPercent': case 'addGold': case 'addHonorPoints': case 'addStamina': case 'blessing': case 'setOutfit': case 'resetAdditionalAttributePoints': break;
                default: $this->unknown['action:'.$kind] = true;
            }
        }

        return $state;
    }

    public function enter(array $edge, array $state, array $trace = [], int $depth = 0): array
    {
        if ($depth > 48) {
            $this->unknown['automatic_dialog_cycle'] = true;

            return [];
        }
        $state = $this->consume($edge['rules'], $state);
        $node = $this->world->data['nodes'][$edge['target_node_id']] ?? null;
        $trace[] = ['type' => 'edge', 'id' => $edge['id'], 'target_node_id' => $edge['target_node_id']];
        if ($node === null) {
            $this->unknown['missing_dialog_node'] = true;

            return [];
        }
        if (in_array($node['type'], ['start', 'profession', 'randomizer', 'minigame'], true)) {
            $next = [];
            if ($node['type'] === 'profession') {
                foreach ($node['options'] as $option) {
                    if (Profession::tryFrom($option['label']) === null) {
                        $this->unknown['invalid_profession'] = true;

                        continue;
                    }
                    if ($option['label'] === $state['profession']) {
                        $next = $this->edges($this->world->edgesByOption[$option['id']] ?? [], $state);
                        break;
                    }
                }
            } elseif (in_array($node['type'], ['randomizer', 'minigame'], true)) {
                $next = array_values(array_filter($this->world->edgesByNode[$node['id']] ?? [], fn ($e) => $this->check($e['rules'], $state) !== false));
                if ($node['type'] === 'minigame') {
                    $handles = array_column($next, 'source_handle');
                    foreach (MinigameOutcome::valuesToList() as $handle) {
                        if (! in_array($handle, $handles, true)) {
                            $this->unknown['minigame_missing_outcome:'.$node['id'].':'.$handle] = true;
                        }
                    }
                }
            } else {
                $next = $this->edges($this->world->edgesByNode[$node['id']] ?? [], $state);
            }
            $results = [];
            foreach ($next as $e) {
                $results = [...$results, ...$this->enter($e, $state, $trace, $depth + 1)];
            }

            return $results;
        }
        $visible = [];
        foreach ($node['options'] as $option) {
            if ($this->check($option['rules'], $state) !== false) {
                $visible[] = $option['id'];
            }
        }
        $state = $this->actions($node['additional_actions'], $state);
        $trace[] = ['type' => 'node', 'dialog_id' => $node['dialog_id'], 'node_id' => $node['id'], 'text' => $node['content'] ?? null];
        $state['node'] = $node['id'];
        $state['visible'] = $visible;
        $event = null;
        if ($node['type'] === 'teleportation') {
            $p = $node['action_data']['teleportation'] ?? [];
            if (! isset($p['mapId'],$p['x'],$p['y'])) {
                $this->unknown['invalid_teleport'] = true;

                return [];
            }
            $state['position'] = ['map_id' => (int) $p['mapId'], 'x' => (int) $p['x'], 'y' => (int) $p['y']];
            $state['node'] = null;
            $state['visible'] = [];
            if ($p['createInstance'] ?? false) {
                $this->unknown['instance_lifecycle'] = true;
            }
            $event = 'teleport';
        } elseif ($node['type'] === 'shop') {
            $event = 'shop';
        } elseif ($node['type'] === 'hotel') {
            $this->unknown['hotel_rental'] = true;
            $state['node'] = null;
        } elseif ($node['type'] !== 'special') {
            $this->unknown['node:'.$node['type']] = true;
        }

        return [['state' => $state, 'trace' => $trace, 'event' => $event, 'shop_id' => $node['shop_id'] ?? null]];
    }

    public function click(array $state, int $optionId): array
    {
        $option = $this->world->options[$optionId];
        if (! in_array($optionId, $state['visible'], true)) {
            return [];
        }
        $state = $this->actions($option['additional_actions'], $this->consume($option['rules'], $state));
        $trace = [['type' => 'choose', 'option_id' => $optionId, 'node_id' => $option['node_id'], 'label' => $option['label']]];
        $action = $option['additional_action'] ?? null;
        if (in_array($action, ['BATTLE', 'KILL_AND_LOOT', 'KILL', 'SELF_KILL'], true)) {
            $state['node'] = null;
            $state['visible'] = [];

            return [['state' => $state, 'trace' => $trace, 'event' => strtolower($action)]];
        }
        if (in_array($action, ['SHOW_MAIL', 'SHOW_AUCTIONS', 'SHOW_DEPOSIT', 'SHOW_CLAN_DEPOSIT'], true)) {
            $state['node'] = null;
            $state['visible'] = [];

            return [['state' => $state, 'trace' => $trace, 'event' => $action === 'SHOW_DEPOSIT' ? 'deposit' : 'close']];
        }
        if ($action !== null && ! in_array($action, ['HEAL', 'SUBTRACT_EXP'], true)) {
            $this->unknown['option_action:'.$action] = true;
        }
        $choices = $this->edges($this->world->edgesByOption[$optionId] ?? [], $state);
        if ($choices === []) {
            $state['node'] = null;
            $state['visible'] = [];

            return [['state' => $state, 'trace' => $trace, 'event' => 'close']];
        }
        $results = [];
        foreach ($choices as $edge) {
            $results = [...$results, ...$this->enter($edge, $state, $trace)];
        }

        return $results;
    }

    public function timeout(array $state): array
    {
        $timeout = $this->world->data['nodes'][$state['node']]['action_data']['answerTimeout'] ?? null;
        if ($timeout === null) {
            return [];
        }
        $trace = [['type' => 'answer_timeout', 'seconds' => $timeout['seconds'] ?? null, 'action' => $timeout['action'] ?? null]];
        $action = $timeout['action'] ?? null;
        if (in_array($action, ['DEATH', 'CLOSE_DIALOG'], true)) {
            return [['state' => [...$state, 'node' => null, 'visible' => []], 'trace' => $trace, 'event' => $action === 'DEATH' ? 'self_kill' : 'close']];
        }
        if (! in_array($action, ['RANDOM_OPTION', 'SELECT_OPTION'], true)) {
            $this->unknown['unknown_answer_timeout'] = true;

            return [];
        }
        $options = $action === 'SELECT_OPTION' ? [(int) ($timeout['optionId'] ?? 0)] : $state['visible'];
        $results = [];
        foreach ($options as $optionId) {
            $option = $this->world->options[$optionId] ?? null;
            if ($option === null || $this->check($option['rules'], $state) === false) {
                continue;
            }
            foreach ($this->click($state, $optionId) as $result) {
                $result['trace'] = [...$trace, ...$result['trace']];
                $results[] = $result;
            }
        }
        if ($results === []) {
            $results[] = ['state' => [...$state, 'node' => null, 'visible' => []], 'trace' => $trace, 'event' => 'close'];
        }

        return $results;
    }
}
