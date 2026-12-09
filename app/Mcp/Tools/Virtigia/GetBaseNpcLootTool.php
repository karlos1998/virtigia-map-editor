<?php

namespace App\Mcp\Tools\Virtigia;

use App\Services\Mcp\GameContentSearchService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Read the stored loot table of a BaseNPC in any world, including each loot ID, item ID and actual destroy_on_level_gap flag. false prevents level-gap destruction but does not guarantee a drop. Call this before update_base_npc_loot.')]
#[IsReadOnly]
class GetBaseNpcLootTool extends VirtigiaTool
{
    protected string $name = 'get_base_npc_loot';

    public function __construct(private readonly GameContentSearchService $searchService) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'world' => ['nullable', 'string'],
            'base_npc_id' => ['required', 'integer', 'min:1'],
        ]);

        return Response::structured($this->searchService->baseNpcLoot(
            $validated['world'] ?? (string) config('services.virtigia_mcp.default_world', 'retro'),
            $validated['base_npc_id'],
        ));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'world' => $schema->string()->description('World slug. Defaults to retro.'),
            'base_npc_id' => $schema->integer()->min(1)->description('Existing BaseNPC ID.')->required(),
        ];
    }
}
