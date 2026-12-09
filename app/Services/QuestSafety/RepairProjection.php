<?php

namespace App\Services\QuestSafety;

use Illuminate\Validation\ValidationException;

class RepairProjection
{
    /** Apply exactly the supported MCP patch semantics to an isolated snapshot, never to the database. */
    public function apply(WorldSnapshot $world, array $operations): array
    {
        $data = $world->data;
        $changes = [];
        $dialogs = [];
        $nextNode = max([0, ...array_keys($data['nodes'])]) + 1;
        $nextOption = max([0, ...array_keys($world->options)]) + 1;
        $nextEdge = max([0, ...array_column($data['edges'], 'id')]) + 1;
        foreach ($operations as $operation) {
            $type = $operation['type'] ?? null;
            if ($type !== 'patch_dialog') {
                $this->fail('Symulacja napraw obsługuje obecnie wyłącznie precyzyjne patche dialogów. Inne zmiany wymagają osobnego rozszerzenia modelu.');
            }
            $this->keys($operation, ['type', 'dialog_id', 'data']);
            $dialog = (int) ($operation['dialog_id'] ?? 0);
            if (! isset($world->starts[$dialog])) {
                $this->fail('Nieznany dialog albo brak węzła początkowego.');
            }
            $dialogs[$dialog] = true;
            $patch = $operation['data'] ?? [];
            $this->keys($patch, ['nodes', 'edges']);
            $nodeKeys = [];
            $optionKeys = [];
            foreach ($patch['nodes'] ?? [] as $nodePatch) {
                if (isset($nodePatch['type']) && ! in_array($nodePatch['type'], ['start', 'special', 'shop', 'hotel', 'teleportation', 'randomizer', 'profession', 'minigame'], true)) {
                    $this->fail('Nieobsługiwany typ węzła w planie naprawy.');
                }
                $this->keys($nodePatch, ['id', 'key', 'type', 'content', 'action_data', 'additional_actions', 'shop_id', 'hotel_id', 'options']);
                $id = isset($nodePatch['id']) ? (int) $nodePatch['id'] : $nextNode++;
                $old = $data['nodes'][$id] ?? null;
                if (isset($nodePatch['id']) && ($old['dialog_id'] ?? null) !== $dialog) {
                    $this->fail('Węzeł nie należy do wskazanego dialogu.');
                }
                $node = $old ?? ['id' => $id, 'dialog_id' => $dialog, 'type' => 'special', 'content' => null, 'action_data' => [], 'additional_actions' => [], 'options' => [], 'shop_id' => null, 'hotel_id' => null];
                foreach (['type', 'content', 'action_data', 'additional_actions', 'shop_id', 'hotel_id'] as $field) {
                    if (array_key_exists($field, $nodePatch)) {
                        $value = $nodePatch[$field];
                        if ($field === 'action_data' && is_array($value) && ($nodePatch['type'] ?? $node['type']) === 'special' && ! array_key_exists('effects', $value) && isset($node['action_data']['effects'])) {
                            $value['effects'] = $node['action_data']['effects'];
                        }
                        $this->change($changes, 'node', $id, $field, $node[$field] ?? null, $value);
                        $node[$field] = $value;
                    }
                }
                if (isset($nodePatch['key'])) {
                    $nodeKeys[$nodePatch['key']] = $id;
                }
                foreach ($nodePatch['options'] ?? [] as $index => $optionPatch) {
                    $this->keys($optionPatch, ['id', 'key', 'label', 'rules', 'additional_action', 'additional_actions', 'cooldown', 'order']);
                    $optionId = isset($optionPatch['id']) ? (int) $optionPatch['id'] : $nextOption++;
                    $found = null;
                    foreach ($node['options'] as $i => $option) {
                        if ($option['id'] === $optionId) {
                            $found = $i;
                            break;
                        }
                    }
                    if (isset($optionPatch['id']) && $found === null) {
                        $this->fail('Opcja nie należy do wskazanego węzła.');
                    }
                    $option = $found === null ? ['id' => $optionId, 'node_id' => $id, 'label' => $optionPatch['label'] ?? '', 'rules' => [], 'additional_action' => null, 'additional_actions' => [], 'cooldown' => null, 'order' => $optionPatch['order'] ?? $index] : $node['options'][$found];
                    foreach (['label', 'rules', 'additional_action', 'additional_actions', 'cooldown', 'order'] as $field) {
                        if (array_key_exists($field, $optionPatch)) {
                            $this->change($changes, 'option', $optionId, $field, $option[$field] ?? null, $optionPatch[$field]);
                            $option[$field] = $optionPatch[$field];
                        }
                    }
                    if ($found === null) {
                        $node['options'][] = $option;
                    } else {
                        $node['options'][$found] = $option;
                    }
                    if (isset($optionPatch['key'])) {
                        $optionKeys[($nodePatch['key'] ?? 'node-'.$id).':'.$optionPatch['key']] = $optionId;
                    }
                }
                usort($node['options'], fn ($a, $b) => [($a['order'] ?? 0), $a['id']] <=> [($b['order'] ?? 0), $b['id']]);
                $data['nodes'][$id] = $node;
            }
            foreach ($patch['edges'] ?? [] as $edgePatch) {
                $this->keys($edgePatch, ['id', 'source_node_id', 'source_node_key', 'source_option_id', 'source_option_key', 'target_node_id', 'target_node_key', 'source_handle', 'rules']);
                $id = isset($edgePatch['id']) ? (int) $edgePatch['id'] : $nextEdge++;
                $index = null;
                foreach ($data['edges'] as $i => $candidate) {
                    if ($candidate['id'] === $id) {
                        $index = $i;
                        break;
                    }
                }
                $edge = $index === null ? ['id' => $id, 'source_node_id' => null, 'source_option_id' => null, 'target_node_id' => null, 'rules' => [], 'source_handle' => null] : $data['edges'][$index];
                if (isset($edgePatch['id'])) {
                    $source = $edge['source_node_id'] ?? $world->options[$edge['source_option_id']]['node_id'] ?? null;
                    if (($data['nodes'][$source]['dialog_id'] ?? null) !== $dialog) {
                        $this->fail('Krawędź nie należy do dialogu.');
                    }
                }
                foreach (['source_node', 'target_node'] as $ref) {
                    if (array_key_exists($ref.'_id', $edgePatch)) {
                        $edge[$ref.'_id'] = $edgePatch[$ref.'_id'];
                    } elseif (isset($edgePatch[$ref.'_key'])) {
                        $edge[$ref.'_id'] = $nodeKeys[$edgePatch[$ref.'_key']] ?? throw ValidationException::withMessages(['operations' => 'Nieznany klucz węzła.']);
                    }
                }
                if (array_key_exists('source_option_id', $edgePatch)) {
                    $edge['source_option_id'] = $edgePatch['source_option_id'];
                } elseif (isset($edgePatch['source_option_key'])) {
                    $edge['source_option_id'] = $optionKeys[($edgePatch['source_node_key'] ?? 'node-'.$edgePatch['source_node_id']).':'.$edgePatch['source_option_key']] ?? throw ValidationException::withMessages(['operations' => 'Nieznany klucz opcji.']);
                }
                foreach (['source_handle', 'rules'] as $field) {
                    if (array_key_exists($field, $edgePatch)) {
                        $edge[$field] = $edgePatch[$field];
                    }
                }
                $this->change($changes, 'edge', $id, 'edge', $index === null ? null : $data['edges'][$index], $edge);
                if ($index === null) {
                    $data['edges'][] = $edge;
                } else {
                    $data['edges'][$index] = $edge;
                }
            }
        }

        // Rebuild every index from the changed graph; no relation from the original snapshot may survive.
        return ['world' => new WorldSnapshot($data), 'changes' => $changes, 'dialog_ids' => array_keys($dialogs)];
    }

    private function change(array &$changes, string $entity, int $id, string $field, mixed $before, mixed $after): void
    {
        if ($before !== $after) {
            $changes[] = ['entity' => $entity, 'id' => $id, 'field' => $field, 'before' => $before, 'after' => $after];
        }
    }

    private function keys(array $value, array $allowed): void
    {
        if (array_diff(array_keys($value), $allowed) !== []) {
            $this->fail('Patch zawiera pola nieobsługiwane przez symulację napraw.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['operations' => $message]);
    }
}
