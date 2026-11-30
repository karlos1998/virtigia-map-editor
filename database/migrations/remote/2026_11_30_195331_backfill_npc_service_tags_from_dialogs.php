<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection($this->getConnection());
        $connection->table('dialogs')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('npcs')->whereColumn('npcs.dialog_id', 'dialogs.id'))
            ->chunkById(100, function (Collection $dialogs) use ($connection): void {
                $dialogIds = $dialogs->pluck('id');
                $nodes = $connection->table('dialog_nodes')->whereIn('source_dialog_id', $dialogIds)
                    ->get(['id', 'source_dialog_id', 'type', 'shop_id', 'hotel_id']);
                $options = $connection->table('dialog_node_options')->whereIn('node_id', $nodes->pluck('id'))
                    ->get(['id', 'node_id', 'additional_action']);
                $edges = $connection->table('dialog_edges')->whereIn('source_dialog_id', $dialogIds)
                    ->get(['source_dialog_id', 'source_node_id', 'source_option_id', 'target_node_id']);
                $tagsByDialog = [];
                $nodesByDialog = $nodes->groupBy('source_dialog_id');
                $optionsByNode = $options->groupBy('node_id');
                $edgesByDialog = $edges->groupBy('source_dialog_id');

                foreach ($dialogIds as $dialogId) {
                    $dialogNodes = $nodesByDialog->get($dialogId, collect())->keyBy('id');
                    $dialogOptions = $optionsByNode->only($dialogNodes->keys()->all())->flatten(1);
                    $tagsByDialog[$dialogId] = $this->tagsForDialog($dialogNodes, $dialogOptions, $edgesByDialog->get($dialogId, collect()));
                }

                $this->assignTags($connection, $dialogIds, $tagsByDialog);
            });
    }

    /**
     * @param  Collection<int, stdClass>  $nodes
     * @param  Collection<int, stdClass>  $options
     * @param  Collection<int, stdClass>  $edges
     * @return list<string>
     */
    private function tagsForDialog(Collection $nodes, Collection $options, Collection $edges): array
    {
        $starts = $nodes->where('type', 'start')->keys()->all();
        $optionsById = $options->keyBy('id');
        $optionsByNode = $options->groupBy('node_id');
        $targetsByNode = [];
        foreach ($edges as $edge) {
            if (! $nodes->has($edge->target_node_id)) {
                continue;
            }
            if ($edge->source_option_id !== null) {
                $sourceId = $optionsById->get($edge->source_option_id)?->node_id;
                if ($sourceId !== null) {
                    $targetsByNode[$sourceId][] = $edge->target_node_id;
                }
            } elseif ($edge->source_node_id === null) {
                foreach ($starts as $startId) {
                    $targetsByNode[$startId][] = $edge->target_node_id;
                }
            } elseif (in_array($nodes->get($edge->source_node_id)?->type, ['start', 'randomizer', 'minigame'], true)) {
                $targetsByNode[$edge->source_node_id][] = $edge->target_node_id;
            }
        }

        $actionTags = [
            'HEAL' => 'HEAL',
            'SHOW_MAIL' => 'MAIL',
            'SHOW_DEPOSIT' => 'DEPOSIT',
            'SHOW_CLAN_DEPOSIT' => 'CLAN_DEPOSIT',
            'SHOW_AUCTIONS' => 'AUCTION',
        ];
        $pending = $starts;
        $visited = [];
        $tags = [];
        for ($index = 0; $index < count($pending); $index++) {
            $nodeId = $pending[$index];
            if (isset($visited[$nodeId])) {
                continue;
            }
            $visited[$nodeId] = true;
            $node = $nodes->get($nodeId);
            $tag = match ($node->type) {
                'shop' => $node->shop_id !== null ? 'SHOP' : null,
                'hotel' => $node->hotel_id !== null ? 'INN' : null,
                'teleportation' => 'TELEPORT',
                default => null,
            };
            if ($tag !== null) {
                $tags[$tag] = true;
            }
            foreach ($optionsByNode->get($nodeId, collect()) as $option) {
                if (isset($actionTags[$option->additional_action])) {
                    $tags[$actionTags[$option->additional_action]] = true;
                }
            }
            foreach ($targetsByNode[$nodeId] ?? [] as $targetId) {
                if (! isset($visited[$targetId])) {
                    $pending[] = $targetId;
                }
            }
        }

        return array_keys($tags);
    }

    /** @param array<int, list<string>> $tagsByDialog */
    private function assignTags(Connection $connection, Collection $dialogIds, array $tagsByDialog): void
    {
        $connection->table('npcs')->select(['id', 'dialog_id'])->whereIn('dialog_id', $dialogIds)->chunkById(250, function (Collection $npcs) use ($connection, $tagsByDialog): void {
            $rows = [];
            foreach ($npcs as $npc) {
                foreach ($tagsByDialog[$npc->dialog_id] ?? [] as $tag) {
                    $rows[] = ['npc_id' => $npc->id, 'tag' => $tag];
                }
            }
            foreach (array_chunk($rows, 250) as $chunk) {
                $connection->table('npc_tags')->insertOrIgnore($chunk);
            }
        }, 'id');
    }

    /** Inferred tags are retained on rollback because they may have since been edited manually. */
    public function down(): void {}
};
