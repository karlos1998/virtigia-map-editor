<?php

namespace App\Mcp\Tools\Virtigia;

use App\Services\Mcp\MapReachabilityService;
use App\Services\Mcp\MobGroupService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Check a proposed real combat group of 2–10 existing, enabled, ungrouped mobs on one map. Each mob must have exactly one spawn. Every pair must have a collision-free line (including diagonal corners) and an exact four-neighbour path of at most 8 steps; other blocking NPCs remain obstacles. Being reachable from the same entrance or close through a wall is insufficient. Returns member IDs, current group IDs and pair paths. Read-only; create valid groups with draft_change_set create_npc_group using data.map_id and data.npc_ids, in a group-only batch. Draft and apply repeat the checks; stale geometry or members invalidate the draft.')]
#[IsReadOnly]
class CheckMobGroupTool extends VirtigiaTool
{
    protected string $name = 'check_mob_group';

    public function __construct(
        private readonly MapReachabilityService $reachability,
        private readonly MobGroupService $groups,
    ) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'world' => ['nullable', 'string'],
            'map_id' => ['nullable', 'integer', 'min:1', 'required_without:map_name'],
            'map_name' => ['nullable', 'string', 'max:255'],
            'npc_ids' => ['required', 'array', 'list', 'min:2', 'max:10'],
            'npc_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $world = $validated['world'] ?? (string) config('services.virtigia_mcp.default_world', 'retro');
        try {
            $map = $this->reachability->resolveMap($world, $validated['map_id'] ?? null, $validated['map_name'] ?? null);
        } catch (ValidationException $exception) {
            return Response::structured(['ok' => false, 'errors' => $exception->errors()]);
        }

        return Response::structured(['ok' => true, 'world' => $world, ...$this->groups->check($map, array_map('intval', $validated['npc_ids']))]);
    }

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'world' => $schema->string()->description('World slug. Defaults to retro.'),
            'map_id' => $schema->integer()->min(1)->description('Map ID resolved with search_game_content. Required unless map_name is given.'),
            'map_name' => $schema->string()->description('Exact map name.'),
            'npc_ids' => $schema->array()->items($schema->integer()->min(1))->min(2)->max(10)->required()->description('Distinct placed NPC IDs, not BaseNPC IDs. All must be ungrouped mobs with one spawn each.'),
        ];
    }
}
