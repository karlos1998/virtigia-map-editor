<?php

namespace App\Services;

use App\Enums\DialogIntegrityIssueCode;
use App\Enums\DialogNodeAdditionalAction;
use App\Enums\DialogNodeOptionAdditionalAction;
use App\Enums\DialogNodeOptionRule;

class DialogIntegrityAnalyzer
{
    public const VERSION = 1;

    public const SCOPE = 'Wymiany: zużycie zasobów przed następnym kliknięciem, bez zapisania postępu lub otrzymania świadczenia. To analiza ryzyka, nie dowód blokady. Nie bada jeszcze powrotów po śmierci, map, utraty przedmiotów ani wszystkich warunków silnika.';

    /** @return array{version: int, complete: bool, scope: string, issues: array} */
    public function analyze(array $graph): array
    {
        $nodes = [];
        $options = [];
        foreach ($graph['nodes'] as $node) {
            $node['additional_actions'] = $this->decode($node['additional_actions'] ?? null);
            foreach ($node['options'] ?? [] as $option) {
                $option['node_id'] = $node['id'];
                $option['rules'] = $this->decode($option['rules'] ?? null);
                $option['additional_actions'] = $this->decode($option['additional_actions'] ?? null);
                $options[$option['id']] = $option;
            }
            $nodes[$node['id']] = $node;
        }
        if (count($nodes) > 5000 || count($graph['edges']) > 20000) {
            return $this->result([], false);
        }
        $outgoing = [];
        foreach ($graph['edges'] as $edge) {
            $source = isset($edge['source_option_id']) ? ($options[$edge['source_option_id']]['node_id'] ?? null) : ($edge['source_node_id'] ?? null);
            $edge['rules'] = $this->decode($edge['rules'] ?? null);
            $outgoing[$source][] = $edge;
        }
        $paths = [];
        $pending = [];
        foreach ($nodes as $node) {
            if ($node['type'] === 'start') {
                $paths[$node['id']] = [];
                $pending[] = $node['id'];
            }
        }
        $complete = $pending !== [];
        for ($index = 0; $index < count($pending); $index++) {
            $id = $pending[$index];
            if (count($paths[$id]) >= 256) {
                $complete = false;

                continue;
            }
            foreach ($outgoing[$id] ?? [] as $edge) {
                if ($this->terminates($options[$edge['source_option_id'] ?? 0] ?? [])) {
                    continue;
                }
                $target = $edge['target_node_id'];
                if (! isset($nodes[$target])) {
                    $complete = false;

                    continue;
                }
                if (! array_key_exists($target, $paths)) {
                    $paths[$target] = [...$paths[$id], $edge['id']];
                    $pending[] = $target;
                }
            }
        }
        $issues = [];
        $budget = 20000;
        $transitions = $options;
        foreach ($outgoing as $nodeId => $edges) {
            if (collect($edges)->contains(fn (array $edge): bool => ($edge['source_option_id'] ?? null) === null)) {
                $transitions['node-'.$nodeId] = ['id' => null, 'node_id' => $nodeId, 'label' => '[Automatyczne przejście]', 'rules' => [], 'additional_actions' => []];
            }
        }
        foreach ($transitions as $option) {
            if (count($issues) >= 1000) {
                $complete = false;
                break;
            }
            if (! array_key_exists($option['node_id'], $paths) || $this->terminates($option)) {
                continue;
            }
            $edges = array_values(array_filter($outgoing[$option['node_id']] ?? [], fn (array $edge): bool => ($edge['source_option_id'] ?? null) === $option['id']));
            foreach ($edges ?: [null] as $edge) {
                $rules = [$option['rules'], $edge['rules'] ?? []];
                $consumed = $this->resources($rules, true);
                if ($consumed === [] || $this->hasOutcome($option['additional_actions']) || ($option['additional_action'] ?? null) === DialogNodeOptionAdditionalAction::HEAL->value) {
                    continue;
                }
                foreach ($this->nextInteraction($edge['target_node_id'] ?? null, $nodes, $outgoing, [], $complete, $budget) as $target) {
                    $later = [];
                    foreach ($target['options'] ?? [] as $nextOption) {
                        $later = array_merge($later, $this->resources([$this->decode($nextOption['rules'] ?? null)]));
                    }
                    $code = DialogIntegrityIssueCode::UncheckpointedConsumption;
                    $fingerprint = hash('sha256', $code->value.':'.$option['id'].':'.($edge['id'] ?? 'end').':'.($target['id'] ?? 'end'));
                    $issues[$fingerprint] = [
                        'fingerprint' => $fingerprint,
                        'code' => $code->value,
                        'severity' => 'warning',
                        'certainty' => 'risk',
                        'node_id' => $option['node_id'], 'option_id' => $option['id'],
                        'edge_id' => $edge['id'] ?? null, 'target_node_id' => $target['id'] ?? null,
                        'title' => 'Zużycie zasobów przed zapisaniem wyniku wymiany',
                        'message' => 'Zasoby znikają, ale przed następnym kliknięciem nie zapisano kroku/licznika ani nie przekazano nagrody lub usługi. Przerwanie rozmowy może wymusić ponowną opłatę. Sprawdź również alternatywną drogę wznowienia.',
                        'source_text' => $nodes[$option['node_id']]['content'] ?? null,
                        'option_label' => $option['label'] ?? '', 'target_text' => $target['content'] ?? null,
                        'consumed' => $consumed, 'later_requirements' => $later,
                        'checked_before_payment' => $this->resources($rules),
                        'path_edge_ids' => [...$paths[$option['node_id']], ...($edge ? [$edge['id']] : [])],
                        'suggestion' => 'Sprawdź i pobierz całość przy jednym przekazaniu nagrody albo zapisz etap oddania składników oraz osobne wejście do dalszej rozmowy bez ponownej opłaty. Sam przycisk „Zakończ” nie usuwa ryzyka.',
                    ];
                }
            }
        }

        return $this->result(array_values($issues), $complete);
    }

    private function nextInteraction(?int $id, array $nodes, array $outgoing, array $visited, bool &$complete, int &$budget): array
    {
        if (--$budget < 0) {
            $complete = false;

            return [];
        }
        if ($id === null) {
            return [[]];
        }
        if (! isset($nodes[$id]) || count($visited) > 128 || isset($visited[$id])) {
            $complete = false;

            return [];
        }
        $node = $nodes[$id];
        if ($this->hasOutcome($node['additional_actions']) || in_array($node['type'], ['shop', 'hotel', 'teleportation'], true)) {
            return [];
        }
        if (in_array($node['type'], ['start', 'profession', 'randomizer'], true)) {
            $visited[$id] = true;
            $targets = [];
            foreach ($outgoing[$id] ?? [] as $edge) {
                $targets = array_merge($targets, $this->nextInteraction($edge['target_node_id'], $nodes, $outgoing, $visited, $complete, $budget));
            }

            return $targets;
        }
        if (! in_array($node['type'], ['special', 'minigame'], true)) {
            $complete = false;
        }

        return [$node];
    }

    private function hasOutcome(array $actions): bool
    {
        foreach ([DialogNodeAdditionalAction::SET_QUEST_STEP, DialogNodeAdditionalAction::ADD_DIALOG_COUNTER, DialogNodeAdditionalAction::ADD_ITEMS, DialogNodeAdditionalAction::ADD_GOLD, DialogNodeAdditionalAction::ADD_EXP, DialogNodeAdditionalAction::ADD_EXP_PERCENT, DialogNodeAdditionalAction::ADD_HONOR_POINTS, DialogNodeAdditionalAction::ADD_STAMINA, DialogNodeAdditionalAction::RESET_ADDITIONAL_ATTRIBUTE_POINTS, DialogNodeAdditionalAction::BLESSING, DialogNodeAdditionalAction::SET_OUTFIT] as $action) {
            if (! empty($actions[$action->value]['value'])) {
                return true;
            }
        }

        return false;
    }

    private function terminates(array $option): bool
    {
        return in_array($option['additional_action'] ?? null, array_map(fn (DialogNodeOptionAdditionalAction $action): string => $action->value, [DialogNodeOptionAdditionalAction::BATTLE, DialogNodeOptionAdditionalAction::KILL_AND_LOOT, DialogNodeOptionAdditionalAction::KILL, DialogNodeOptionAdditionalAction::SELF_KILL, DialogNodeOptionAdditionalAction::SHOW_MAIL, DialogNodeOptionAdditionalAction::SHOW_AUCTIONS, DialogNodeOptionAdditionalAction::SHOW_DEPOSIT, DialogNodeOptionAdditionalAction::SHOW_CLAN_DEPOSIT]), true);
    }

    private function resources(array $ruleSets, bool $consumedOnly = false): array
    {
        $resources = [];
        foreach ($ruleSets as $rules) {
            foreach ([DialogNodeOptionRule::ITEMS, DialogNodeOptionRule::GOLD, DialogNodeOptionRule::HONOR_POINTS, DialogNodeOptionRule::DRAGON_TEARS] as $kind) {
                $rule = $rules[$kind->value] ?? null;
                if (! is_array($rule) || ($consumedOnly && ! ($rule['consume'] ?? false))) {
                    continue;
                }
                foreach ((array) ($rule['value'] ?? []) as $index => $value) {
                    $item = $kind === DialogNodeOptionRule::ITEMS ? (int) $value : null;
                    $quantity = $item !== null ? (int) (((array) ($rule['value2'] ?? []))[$index] ?? 1) : (int) $value;
                    if ($quantity > 0) {
                        $resources[] = ['kind' => $kind->value, 'item_id' => $item, 'quantity' => $quantity];
                    }
                }
            }
        }

        return $resources;
    }

    private function decode(mixed $value): array
    {
        return is_string($value) ? (json_decode($value, true, flags: JSON_THROW_ON_ERROR) ?? []) : (array) ($value ?? []);
    }

    private function result(array $issues, bool $complete): array
    {
        return ['version' => self::VERSION, 'complete' => $complete, 'scope' => self::SCOPE, 'issues' => $issues];
    }
}
