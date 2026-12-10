<?php

namespace App\Mcp\Tools\Virtigia;

use App\Enums\Profession;
use App\Services\Mcp\MapReachabilityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Check whether a player can walk to a tile of one map. Collects every way onto the map (incoming transitions with level bounds, required items and hotel keys, dialog teleport nodes, BaseItems with teleportTo, respawn points), then runs the client 4-neighbour pathfinding from each landing tile. NPCs other than decorative layers (type 4) and mobs block their tile. Returns which entrances reach the goal, an example path, whether mobs stand on every route, and for an unreachable goal the closest reachable tile and reasons such as invalid_goal, goal_on_collision, blocked_by_collision, blocked_by_npc, requires_level, requires_item or no_entrances. Accepts map_id or an exact map_name.')]
#[IsReadOnly]
class CheckMapReachabilityTool extends VirtigiaTool
{
    protected string $name = 'check_map_reachability';

    public function __construct(private readonly MapReachabilityService $reachability) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'world' => ['nullable', 'string'],
            'map_id' => ['nullable', 'integer', 'min:1', 'required_without:map_name'],
            'map_name' => ['nullable', 'string', 'max:255'],
            'x' => ['required', 'integer'],
            'y' => ['required', 'integer'],
            'level' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'profession' => ['nullable', 'string', Rule::in(Profession::valuesToList())],
            'interaction_radius' => ['nullable', 'integer', 'min:0', 'max:1'],
        ]);
        $world = $validated['world'] ?? (string) config('services.virtigia_mcp.default_world', 'retro');

        try {
            $map = $this->reachability->resolveMap($world, $validated['map_id'] ?? null, $validated['map_name'] ?? null);
        } catch (ValidationException $exception) {
            return Response::structured(['ok' => false, 'errors' => $exception->errors()]);
        }

        return Response::structured([
            'ok' => true,
            'world' => $world,
            ...$this->reachability->checkReachability(
                $this->reachability->context($map),
                $validated['x'],
                $validated['y'],
                $validated['level'] ?? null,
                $validated['profession'] ?? null,
                $validated['interaction_radius'] ?? 0,
            ),
        ]);
    }

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'world' => $schema->string()->description('World slug. Defaults to retro.'),
            'map_id' => $schema->integer()->min(1)->description('Map ID resolved with search_game_content. Required unless map_name is given.'),
            'map_name' => $schema->string()->description('Exact map name; ambiguous names return candidate IDs.'),
            'x' => $schema->integer()->description('Zero-based goal tile X.')->required(),
            'y' => $schema->integer()->description('Zero-based goal tile Y.')->required(),
            'level' => $schema->integer()->min(1)->description('Player level. Without it level bounds are reported but not enforced.'),
            'profession' => $schema->string()->enum(Profession::valuesToList())->description('Player profession code, used for teleport items with needProfessions.'),
            'interaction_radius' => $schema->integer()->min(0)->max(1)->description('0 = stand on the tile (default), 1 = reach an adjacent tile, e.g. to talk to an NPC or attack a mob.'),
        ];
    }
}
