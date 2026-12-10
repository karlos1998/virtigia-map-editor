<?php

namespace App\Mcp\Tools\Virtigia;

use App\Models\BaseNpc;
use App\Services\Mcp\MapReachabilityService;
use App\Services\NpcTileBlocking;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Plan mob spawns (expowiska) on one map before drafting place_npc or move_npc_location. Every BaseNPC other than type 4, including living mobs, blocks its tile. For the proposed positions it checks that each mob is reachable within interaction range (Chebyshev <= 1) from at least one entrance of the map, that no position is on collision, an NPC, a transition or an entrance landing tile, and that all of them together do not cut off any previously reachable area, transition, NPC or entrance. With suggest it also returns free reachable tiles in an optional area, spaced by min_spacing, that cannot disconnect the map. Read-only; draft the chosen positions with draft_change_set afterwards.')]
#[IsReadOnly]
class CheckMobPlacementsTool extends VirtigiaTool
{
    protected string $name = 'check_mob_placements';

    public function __construct(private readonly MapReachabilityService $reachability) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'world' => ['nullable', 'string'],
            'map_id' => ['nullable', 'integer', 'min:1', 'required_without:map_name'],
            'map_name' => ['nullable', 'string', 'max:255'],
            'placements' => ['nullable', 'array', 'max:200'],
            'placements.*.x' => ['required', 'integer'],
            'placements.*.y' => ['required', 'integer'],
            'placements.*.base_npc_id' => ['nullable', 'integer', 'min:1'],
            'placements.*.label' => ['nullable', 'string', 'max:100'],
            'min_spacing' => ['nullable', 'integer', 'min:0', 'max:50'],
            'level' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'suggest' => ['nullable', 'array'],
            'suggest.count' => ['required_with:suggest', 'integer', 'min:1', 'max:50'],
            'suggest.area' => ['nullable', 'array'],
            'suggest.area.x1' => ['required_with:suggest.area', 'integer', 'min:0'],
            'suggest.area.y1' => ['required_with:suggest.area', 'integer', 'min:0'],
            'suggest.area.x2' => ['required_with:suggest.area', 'integer', 'min:0'],
            'suggest.area.y2' => ['required_with:suggest.area', 'integer', 'min:0'],
        ]);
        if (($validated['placements'] ?? []) === [] && ! isset($validated['suggest'])) {
            return Response::structured(['ok' => false, 'errors' => ['placements' => ['Podaj placements do sprawdzenia albo suggest.count.']]]);
        }
        $world = $validated['world'] ?? (string) config('services.virtigia_mcp.default_world', 'retro');

        try {
            $map = $this->reachability->resolveMap($world, $validated['map_id'] ?? null, $validated['map_name'] ?? null);
        } catch (ValidationException $exception) {
            return Response::structured(['ok' => false, 'errors' => $exception->errors()]);
        }

        $baseNpcs = BaseNpc::query()
            ->whereIn('id', array_filter(array_column($validated['placements'] ?? [], 'base_npc_id')))
            ->get(['id', 'name', 'type', 'category'])
            ->keyBy('id');
        $placements = array_map(function (array $placement) use ($baseNpcs): array {
            $base = $baseNpcs->get($placement['base_npc_id'] ?? 0);

            return [
                'x' => (int) $placement['x'],
                'y' => (int) $placement['y'],
                'label' => $placement['label'] ?? $base?->name,
                'blocks_tile' => $base === null || NpcTileBlocking::blocksTile($base->type),
                'category' => $base === null || NpcTileBlocking::isMob($base->category) ? 'MOB' : 'NPC',
            ];
        }, array_values($validated['placements'] ?? []));
        $minSpacing = $validated['min_spacing'] ?? 0;
        $level = $validated['level'] ?? null;
        $context = $this->reachability->context($map);

        $response = ['ok' => true, 'world' => $world];
        if ($placements !== []) {
            $response += $this->reachability->checkPlacements($context, $placements, $level, $minSpacing);
        } else {
            $response['map'] = ['id' => $context['map']['id'], 'name' => $context['map']['name'], 'width' => $context['map']['width'], 'height' => $context['map']['height']];
        }
        if (isset($validated['suggest'])) {
            $response['suggestions'] = $this->reachability->suggestPlacements(
                $context,
                $placements,
                $validated['suggest']['area'] ?? null,
                $validated['suggest']['count'],
                max($minSpacing, 1),
                $level,
            );
        }
        $response['next_step'] = 'Po akceptacji pozycji utwórz szkic draft_change_set z operacjami place_npc (lub move_npc_location). Szkic ponownie sprawdza osiągalność i odrzuci pozycje, które odcinają drogę.';

        return Response::structured($response);
    }

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'world' => $schema->string()->description('World slug. Defaults to retro.'),
            'map_id' => $schema->integer()->min(1)->description('Map ID resolved with search_game_content. Required unless map_name is given.'),
            'map_name' => $schema->string()->description('Exact map name; ambiguous names return candidate IDs.'),
            'placements' => $schema->array()->items($schema->object([
                'x' => $schema->integer()->min(0)->required(),
                'y' => $schema->integer()->min(0)->required(),
                'base_npc_id' => $schema->integer()->min(1)->description('Optional BaseNPC; type 4 layers do not block. Without it the position is treated as a blocking mob.'),
                'label' => $schema->string(),
            ]))->description('Proposed new mob positions to validate together.'),
            'min_spacing' => $schema->integer()->min(0)->max(50)->description('Minimum Chebyshev distance between mobs; closer positions produce warnings. Suggestions use at least 1.'),
            'level' => $schema->integer()->min(1)->description('Player level for level-restricted entrances. Without it every entrance counts.'),
            'suggest' => $schema->object([
                'count' => $schema->integer()->min(1)->max(50)->required(),
                'area' => $schema->object([
                    'x1' => $schema->integer()->min(0)->required(),
                    'y1' => $schema->integer()->min(0)->required(),
                    'x2' => $schema->integer()->min(0)->required(),
                    'y2' => $schema->integer()->min(0)->required(),
                ])->description('Inclusive tile rectangle. Defaults to the whole map.'),
            ])->description('Ask for free reachable tiles that keep the map connected, in addition to the given placements.'),
        ];
    }
}
