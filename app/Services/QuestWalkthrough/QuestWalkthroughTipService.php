<?php

namespace App\Services\QuestWalkthrough;

use App\Facades\AssetUrl;
use App\Models\BaseItem;
use App\Models\BaseNpc;

class QuestWalkthroughTipService
{
    /** @return array{items: object, npcs: object} */
    public function forWalkthrough(string $connection, array $walkthrough): array
    {
        $itemIds = array_keys((array) ($walkthrough['references']['items'] ?? []));
        $npcIds = [];
        $sections = $walkthrough['sections'] ?? [];
        array_walk_recursive($sections, function (mixed $value, string|int $key) use (&$npcIds): void {
            if ($key === 'base_npc_id' && is_numeric($value)) {
                $npcIds[(int) $value] = (int) $value;
            }
        });
        foreach ((array) ($walkthrough['references']['items'] ?? []) as $item) {
            foreach ($item['sources'] ?? [] as $source) {
                if (is_numeric($source['npc']['id'] ?? null)) {
                    $npcIds[(int) $source['npc']['id']] = (int) $source['npc']['id'];
                }
            }
        }

        $items = $itemIds === [] ? [] : BaseItem::on($connection)->whereIn('id', $itemIds)->get()
            ->mapWithKeys(fn (BaseItem $item): array => [$item->id => [
                ...$item->toArray(),
                'src' => AssetUrl::item($item->src),
                'stack_value' => $item->stackValue(),
            ]])->all();
        $npcs = $npcIds === [] ? [] : BaseNpc::on($connection)->whereIn('id', $npcIds)->get()
            ->mapWithKeys(fn (BaseNpc $npc): array => [$npc->id => [
                ...$npc->toArray(),
                'src' => AssetUrl::npc($npc->src),
            ]])->all();

        return ['items' => (object) $items, 'npcs' => (object) $npcs];
    }
}
