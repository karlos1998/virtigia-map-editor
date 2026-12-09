<?php

namespace App\Services\QuestSafety;

class WorldSnapshot
{
    public array $npcsByMap = [];

    public array $doorsByMap = [];

    public array $stepQuests = [];

    public array $options = [];

    public array $edgesByOption = [];

    public array $edgesByNode = [];

    public array $starts = [];

    public array $nodesByDialog = [];

    public array $lootByBaseNpc = [];

    public array $speciesByBaseNpc = [];

    public readonly array $data;

    private array $geometryCache = [];

    private array $geometryHashes = [];

    public function __construct(array $data, private readonly ?\Closure $geometry = null)
    {
        foreach ($data['nodes'] as &$node) {
            $node['additional_actions'] = (array) ($node['additional_actions'] ?? []);
            $node['action_data'] = (array) ($node['action_data'] ?? []);
            foreach ($node['options'] as &$option) {
                $option['rules'] = (array) ($option['rules'] ?? []);
                $option['additional_actions'] = (array) ($option['additional_actions'] ?? []);
            }
            unset($option);
        }
        unset($node);
        foreach ($data['edges'] as &$edge) {
            $edge['rules'] = (array) ($edge['rules'] ?? []);
        }
        unset($edge);
        $this->data = $data;
        foreach ($data['loot'] ?? [] as $loot) {
            $this->lootByBaseNpc[$loot['base_npc_id']][] = $loot;
        }
        foreach ($data['species'] ?? [] as $species) {
            $this->speciesByBaseNpc[$species['base_npc_id']][] = $species;
        }
        foreach ($data['npcs'] ?? [] as $npc) {
            foreach ($npc['locations'] as $location) {
                $this->npcsByMap[$location['map_id']][] = [...$npc, 'location' => $location];
            }
        }
        foreach ($data['doors'] ?? [] as $door) {
            $this->doorsByMap[$door['map_id']][] = $door;
        }
        foreach ($data['steps'] ?? [] as $step) {
            $this->stepQuests[$step['id']] = $step['quest_id'];
        }
        foreach ($data['nodes'] ?? [] as $node) {
            $this->nodesByDialog[$node['dialog_id']][] = $node;
            if ($node['type'] === 'start') {
                $this->starts[$node['dialog_id']] = $node['id'];
            }
            foreach ($node['options'] ?? [] as $option) {
                $this->options[$option['id']] = [...$option, 'node_id' => $node['id']];
            }
        }
        foreach ($data['edges'] ?? [] as $edge) {
            if ($edge['source_option_id'] !== null) {
                $this->edgesByOption[$edge['source_option_id']][] = $edge;
            } else {
                $this->edgesByNode[$edge['source_node_id']][] = $edge;
            }
        }
    }

    public function refs(mixed $value): array
    {
        $ids = [];
        if (is_string($value) && preg_match('/^([qs])[-:](\d+)$/D', $value, $match)) {
            $id = $match[1] === 'q' ? (int) $match[2] : ($this->stepQuests[(int) $match[2]] ?? null);

            return $id === null ? [] : [(int) $id];
        }
        foreach (is_array($value) ? $value : [] as $key => $entry) {
            if ($key === 'setQuestStep' && isset($this->stepQuests[(int) ($entry['value'] ?? 0)])) {
                $ids[] = $this->stepQuests[(int) $entry['value']];
            }
            $ids = [...$ids, ...$this->refs($entry)];
        }

        return array_values(array_unique($ids));
    }

    public function relatedDialogs(int $questId): array
    {
        $ids = [];
        foreach ($this->data['nodes'] as $node) {
            if (in_array($questId, $this->refs($node), true)) {
                $ids[$node['dialog_id']] = true;
            }
        }
        foreach ($this->data['edges'] as $edge) {
            if (in_array($questId, $this->refs($edge['rules']), true)) {
                $source = $edge['source_node_id'] ?? ($this->options[$edge['source_option_id']]['node_id'] ?? null);
                $dialog = $this->data['nodes'][$source]['dialog_id'] ?? null;
                if ($dialog !== null) {
                    $ids[$dialog] = true;
                }
            }
        }

        return array_keys($ids);
    }

    public function map(int $id): array
    {
        $map = $this->data['maps'][$id] ?? [];
        if ($this->geometry === null || isset($map['collision'])) {
            return $map;
        }
        if (! isset($this->geometryCache[$id])) {
            if (count($this->geometryCache) >= 16) {
                unset($this->geometryCache[array_key_first($this->geometryCache)]);
            }
            $this->geometryCache[$id] = [...$map, 'collision' => ($this->geometry)($id)];
        }

        return $this->geometryCache[$id];
    }

    public function withData(array $data): self
    {
        return new self($data, $this->geometry);
    }

    public function geometryHash(int $id): string
    {
        return $this->geometryHashes[$id] ??= hash('sha256', $this->map($id)['collision'] ?? 'missing');
    }
}
