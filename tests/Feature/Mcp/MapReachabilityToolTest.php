<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\Virtigia\CheckMapReachabilityTool;
use App\Mcp\Tools\Virtigia\CheckMobPlacementsTool;
use App\Models\BaseItem;
use App\Models\BaseNpc;
use App\Models\Dialog;
use App\Models\Door;
use App\Models\DynamicModel;
use App\Models\Map as GameMap;
use App\Models\Npc;
use App\Models\User;
use App\Services\Mcp\AiChangeSetService;
use App\Services\Mcp\McpWorldService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Tests\TestCase;

class MapReachabilityToolTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A 10×6 swamp split by a wall at x=3 with a single gap at (3,3); (9,5) is a sealed pocket.
     */
    private const SWAMP = [
        '0001000000',
        '0001000000',
        '0001000000',
        '0000000000',
        '0001000011',
        '0001000010',
    ];

    private GameMap $swamp;

    private GameMap $village;

    private Door $entrance;

    private Door $exit;

    protected function setUp(): void
    {
        parent::setUp();
        app(McpWorldService::class)->use('test');
        $this->removeFixtures();
        $this->swamp = $this->createMap('Krzywuchowe Moczary MCP reach', 10, 6, implode('', self::SWAMP));
        $this->village = $this->createMap('Wioska przy moczarach MCP reach', 4, 4, str_repeat('0', 16));
        $this->entrance = Door::query()->create(['map_id' => $this->village->id, 'x' => 1, 'y' => 1, 'go_map_id' => $this->swamp->id, 'go_x' => 0, 'go_y' => 0]);
        $this->exit = Door::query()->create(['map_id' => $this->swamp->id, 'x' => 6, 'y' => 4, 'go_map_id' => $this->village->id, 'go_x' => 0, 'go_y' => 0]);
    }

    protected function tearDown(): void
    {
        app(McpWorldService::class)->use('test');
        $this->removeFixtures();
        DynamicModel::clearGlobalConnection();

        parent::tearDown();
    }

    public function test_goal_reached_through_transition_by_map_name(): void
    {
        $result = $this->reachability(['map_name' => 'Krzywuchowe Moczary MCP reach', 'x' => 2, 'y' => 2]);

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['reachable']);
        $this->assertSame('reachable', $result['status']);
        $this->assertSame(['transition:'.$this->entrance->id], $result['reaching_entrances']);
        $this->assertSame(['x' => 0, 'y' => 0], $result['example_path']['path'][0]);
        $this->assertSame(['x' => 2, 'y' => 2], end($result['example_path']['path']));
        $this->assertSame(4, $result['example_path']['steps']);
        $this->assertTrue($result['reachable_without_fighting']);
        $this->assertSame('Wioska przy moczarach MCP reach', $result['entrances'][0]['source']['map_name']);

        $behindWall = $this->reachability(['map_id' => $this->swamp->id, 'x' => 6, 'y' => 1]);
        $this->assertTrue($behindWall['reachable']);
        $this->assertContains(['x' => 3, 'y' => 3], $behindWall['example_path']['path']);
    }

    public function test_invalid_goal_collision_and_unknown_map_are_explained(): void
    {
        $outside = $this->reachability(['map_id' => $this->swamp->id, 'x' => 20, 'y' => 2]);
        $this->assertFalse($outside['reachable']);
        $this->assertSame(['invalid_goal'], $outside['reasons']);

        $wall = $this->reachability(['map_id' => $this->swamp->id, 'x' => 3, 'y' => 0]);
        $this->assertFalse($wall['reachable']);
        $this->assertContains('goal_on_collision', $wall['reasons']);
        $this->assertSame(1, $wall['closest_reachable_tile']['distance']);

        $pocket = $this->reachability(['map_id' => $this->swamp->id, 'x' => 9, 'y' => 5]);
        $this->assertSame('unreachable', $pocket['status']);
        $this->assertContains('blocked_by_collision', $pocket['reasons']);
        $this->assertSame(2, $pocket['closest_reachable_tile']['distance']);

        $missing = $this->reachability(['map_name' => 'Nieistniejące bagno MCP', 'x' => 0, 'y' => 0]);
        $this->assertFalse($missing['ok']);
        $this->assertArrayHasKey('map_name', $missing['errors']);
    }

    public function test_blocking_npc_level_and_item_requirements_are_reported(): void
    {
        $this->placeNpc('Strażnik przesmyku MCP reach', 'NPC', 0, 3, 3);
        $blocked = $this->reachability(['map_id' => $this->swamp->id, 'x' => 6, 'y' => 1]);
        $this->assertSame('unreachable', $blocked['status']);
        $this->assertContains('blocked_by_npc', $blocked['reasons']);
        $this->assertSame('Strażnik przesmyku MCP reach', $blocked['blocking_npcs'][0]['name']);
        $this->assertSame(2, $blocked['closest_reachable_tile']['x']);

        $key = BaseItem::query()->create(['stats' => '', 'cl' => 0, 'pr' => 0, 'edited_manually' => true, 'name' => 'Klucz do moczar MCP reach', 'src' => 'test.gif', 'category' => 'neutrals', 'rarity' => 'common', 'price' => 1, 'currency' => 'gold', 'attributes' => []]);
        $keyed = new Door;
        $keyed->forceFill(['map_id' => $this->village->id, 'x' => 2, 'y' => 2, 'go_map_id' => $this->swamp->id, 'go_x' => 8, 'go_y' => 0, 'required_base_item_id' => $key->id])->save();
        $withKey = $this->reachability(['map_id' => $this->swamp->id, 'x' => 6, 'y' => 1]);
        $this->assertSame('reachable_with_requirements', $withKey['status']);
        $this->assertSame(['requires_item'], $withKey['reasons']);
        $this->assertSame(['transition:'.$keyed->id], $withKey['reaching_entrances']);

        $this->entrance->update(['min_lvl' => 30]);
        $tooLow = $this->reachability(['map_id' => $this->swamp->id, 'x' => 2, 'y' => 2, 'level' => 10]);
        $this->assertSame('unreachable', $tooLow['status']);
        $this->assertContains('requires_level', $tooLow['reasons']);
        $this->assertTrue($this->reachability(['map_id' => $this->swamp->id, 'x' => 2, 'y' => 2, 'level' => 30])['reachable']);
    }

    public function test_mobs_on_the_only_route_and_teleport_entrances_are_reported(): void
    {
        $this->placeNpc('Bagienny szczur MCP reach', 'MOB', 0, 3, 3);
        $result = $this->reachability(['map_id' => $this->swamp->id, 'x' => 6, 'y' => 1]);
        $this->assertTrue($result['reachable']);
        $this->assertFalse($result['reachable_without_fighting']);
        $this->assertSame('Bagienny szczur MCP reach', $result['mobs_on_example_path'][0]['name']);

        $scroll = BaseItem::query()->create(['stats' => '', 'cl' => 0, 'pr' => 0, 'edited_manually' => true, 'name' => 'Zwój moczar MCP reach', 'src' => 'test.gif', 'category' => 'consumable', 'rarity' => 'common', 'price' => 1, 'currency' => 'gold',
            'attributes' => ['teleportTo' => [$this->swamp->id, 8, 1, 'Krzywuchowe Moczary MCP reach'], 'needLevel' => 20, 'needProfessions' => ['m']]]);
        $dialog = Dialog::query()->create(['name' => 'Przewoźnik MCP reach']);
        $node = $dialog->nodes()->create(['type' => 'teleportation', 'position' => ['x' => 0, 'y' => 0], 'action_data' => ['teleportation' => ['mapId' => $this->swamp->id, 'x' => 9, 'y' => 0]]]);

        $result = $this->reachability(['map_id' => $this->swamp->id, 'x' => 6, 'y' => 1, 'level' => 25, 'profession' => 'w']);
        $entrances = collect($result['entrances'])->keyBy('key');
        $this->assertSame('denied', $entrances['item_teleport:'.$scroll->id]['access']);
        $this->assertSame(['requires_profession'], $entrances['item_teleport:'.$scroll->id]['access_reasons']);
        $this->assertSame('usable', $entrances['dialog_teleport:'.$node->id]['access']);
        $this->assertTrue($entrances['dialog_teleport:'.$node->id]['reaches_goal']);
        $this->assertTrue($result['reachable_without_fighting']);
        $this->assertSame('dialog_teleport:'.$node->id, $result['example_path']['entrance']);
    }

    public function test_mob_placements_are_checked_for_reachability_and_cut_offs(): void
    {
        $spaced = $this->mobPlacements(['placements' => [['x' => 1, 'y' => 4], ['x' => 5, 'y' => 1], ['x' => 5, 'y' => 2]], 'min_spacing' => 2]);
        $this->assertTrue($spaced['valid'], implode(' ', $spaced['errors']));
        $this->assertSame(['x' => 1, 'y' => 3], $spaced['placements'][0]['approach_tile']);
        $this->assertSame([], $spaced['placements'][0]['warnings']);
        $this->assertSame(['too_close'], $spaced['placements'][1]['warnings']);
        $this->assertSame(['placement:2'], $spaced['placements'][1]['too_close_to']);

        $gap = $this->mobPlacements(['placements' => [['x' => 3, 'y' => 3]]]);
        $this->assertFalse($gap['valid']);
        $this->assertSame(['cuts_off_route'], $gap['placements'][0]['errors']);
        $this->assertSame([$this->exit->id], $gap['placements'][0]['cuts_off']['transition_ids']);
        $this->assertSame([$this->exit->id], array_column($gap['cut_off']['transitions'], 'id'));
        $this->assertGreaterThan(0, $gap['cut_off']['tile_count']);
        $this->assertLessThan($gap['reachable_tiles_before'], $gap['reachable_tiles_after']);

        $this->assertSame(['unreachable'], $this->mobPlacements(['placements' => [['x' => 9, 'y' => 5]]])['placements'][0]['errors']);
        $this->assertContains('tile_blocked_by_collision', $this->mobPlacements(['placements' => [['x' => 3, 'y' => 0]]])['placements'][0]['errors']);
        $this->assertContains('tile_is_transition', $this->mobPlacements(['placements' => [['x' => 6, 'y' => 4]]])['placements'][0]['errors']);
        $landing = $this->mobPlacements(['placements' => [['x' => 0, 'y' => 0]]]);
        $this->assertContains('blocks_entrance_landing', $landing['placements'][0]['errors']);
        $this->assertSame(['transition:'.$this->entrance->id], $landing['cut_off']['entrances']);

        $fine = $this->mobPlacements(['placements' => [['x' => 1, 'y' => 4], ['x' => 8, 'y' => 2]], 'min_spacing' => 2]);
        $this->assertTrue($fine['valid'], implode(' ', $fine['errors']));
        $this->assertSame([], $fine['warnings']);
    }

    public function test_mob_placements_do_not_cut_off_existing_npcs(): void
    {
        $this->placeNpc('Zielarka MCP reach', 'NPC', 0, 9, 0);
        $result = $this->mobPlacements(['placements' => [['x' => 8, 'y' => 0], ['x' => 9, 'y' => 1], ['x' => 8, 'y' => 1]]]);

        $this->assertFalse($result['valid']);
        $this->assertSame('Zielarka MCP reach', $result['cut_off']['npcs'][0]['name']);
        $this->assertStringContainsString('odcina NPC', implode(' ', $result['errors']));
        $this->assertStringContainsString('kombinacja', implode(' ', $result['warnings']));
    }

    public function test_suggested_tiles_keep_the_map_connected(): void
    {
        $result = $this->mobPlacements(['suggest' => ['count' => 6], 'min_spacing' => 2]);
        $tiles = $result['suggestions']['tiles'];

        $this->assertCount(6, $tiles);
        $this->assertTrue($result['suggestions']['validation']['valid'], implode(' ', $result['suggestions']['validation']['errors']));
        $this->assertNotContains(['x' => 3, 'y' => 3], $tiles);
        foreach ($tiles as $tile) {
            $this->assertGreaterThan(1, max(abs($tile['x'] - $this->exit->x), abs($tile['y'] - $this->exit->y)));
            $this->assertGreaterThan(1, max($tile['x'], $tile['y']));
            $this->assertSame('0', self::SWAMP[$tile['y']][$tile['x']]);
        }

        $area = $this->mobPlacements(['suggest' => ['count' => 50, 'area' => ['x1' => 4, 'y1' => 0, 'x2' => 9, 'y2' => 2]], 'min_spacing' => 2]);
        $this->assertNotEmpty($area['suggestions']['tiles']);
        foreach ($area['suggestions']['tiles'] as $tile) {
            $this->assertTrue($tile['x'] >= 4 && $tile['y'] <= 2);
        }
        $this->assertStringContainsString('Znaleziono', $area['suggestions']['message']);
    }

    public function test_draft_change_set_rejects_mob_placements_that_cut_off_or_are_unreachable(): void
    {
        $mob = BaseNpc::query()->create(['name' => 'Topielec MCP reach', 'src' => 'test/mcp.gif', 'lvl' => 12, 'category' => 'MOB', 'profession' => 'w']);
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $place = fn (array ...$locations): array => ['type' => 'place_npc', 'base_npc_id' => $mob->id, 'locations' => array_map(fn (array $location): array => ['map_id' => $this->swamp->id, ...$location], $locations)];

        $gap = $service->validateOperations([$place(['x' => 3, 'y' => 3])]);
        $this->assertFalse($gap['valid']);
        $this->assertStringContainsString('odcina przejścia', implode(' ', $gap['errors']));

        $pocket = $service->validateOperations([$place(['x' => 9, 'y' => 5])]);
        $this->assertFalse($pocket['valid']);
        $this->assertStringContainsString('nieosiągalny', implode(' ', $pocket['errors']));

        $draft = $service->draft($user, 'test', 'Expowisko topielców', null, [$place(['x' => 1, 'y' => 4], ['x' => 8, 'y' => 2])]);
        $this->assertTrue($draft->validation['valid']);

        $existing = $this->placeNpc('Stary topielec MCP reach', 'MOB', 0, 5, 1);
        $location = $existing->locations()->first();
        $move = ['type' => 'move_npc_location', 'npc_id' => $existing->id, 'data' => ['location_id' => $location->id, 'expected_map_id' => $this->swamp->id, 'expected_x' => 5, 'expected_y' => 1, 'map_id' => $this->swamp->id, 'x' => 3, 'y' => 3]];
        try {
            $service->draft($user, 'test', 'Przesunięcie w przesmyk', null, [$move]);
            $this->fail('Moving a mob into the only gap must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('check_mob_placements', implode(' ', $exception->validator->errors()->all()));
        }

        $layer = BaseNpc::query()->create(['name' => 'Mgła MCP reach', 'src' => 'test/mcp.gif', 'lvl' => 1, 'category' => 'NPC', 'profession' => 'w', 'type' => 4]);
        $this->assertTrue($service->validateOperations([['type' => 'place_npc', 'base_npc_id' => $layer->id, 'locations' => [['map_id' => $this->swamp->id, 'x' => 3, 'y' => 3]]]])['valid']);
    }

    /** @return array<string, mixed> */
    private function reachability(array $arguments): array
    {
        return app(CheckMapReachabilityTool::class)->handle(new Request(['world' => 'test', ...$arguments]))->getStructuredContent();
    }

    /** @return array<string, mixed> */
    private function mobPlacements(array $arguments): array
    {
        return app(CheckMobPlacementsTool::class)->handle(new Request(['world' => 'test', 'map_id' => $this->swamp->id, ...$arguments]))->getStructuredContent();
    }

    private function placeNpc(string $name, string $category, int $type, int $x, int $y): Npc
    {
        $base = BaseNpc::query()->create(['name' => $name, 'src' => 'test/mcp.gif', 'lvl' => 10, 'category' => $category, 'profession' => 'w', 'type' => $type]);
        $npc = new Npc;
        $npc->forceFill(['base_npc_id' => $base->id, 'enabled' => true])->save();
        $npc->locations()->create(['map_id' => $this->swamp->id, 'x' => $x, 'y' => $y]);

        return $npc;
    }

    /** The test world is a shared, persistent database, so fixtures from an interrupted run are removed too. */
    private function removeFixtures(): void
    {
        $mapIds = GameMap::query()->where('name', 'like', '%MCP reach')->pluck('id');
        Door::query()->whereIn('map_id', $mapIds)->orWhereIn('go_map_id', $mapIds)->delete();
        $npcIds = Npc::query()->whereHas('locations', fn ($query) => $query->whereIn('map_id', $mapIds))->pluck('id');
        Npc::query()->whereIn('id', $npcIds)->get()->each(function (Npc $npc): void {
            $npc->locations()->delete();
            $npc->delete();
        });
        BaseNpc::query()->where('name', 'like', '%MCP reach')->delete();
        BaseItem::query()->where('name', 'like', '%MCP reach')->forceDelete();
        Dialog::query()->where('name', 'like', '%MCP reach')->get()->each(function (Dialog $dialog): void {
            $dialog->nodes()->delete();
            $dialog->delete();
        });
        GameMap::query()->whereIn('id', $mapIds)->delete();
    }

    private function createMap(string $name, int $width, int $height, string $collision): GameMap
    {
        return GameMap::query()->create([
            'name' => $name,
            'src' => 'maps/test.gif',
            'x' => $width,
            'y' => $height,
            'col' => $collision,
            'battleground' => '',
            'water' => '',
            'pvp' => 0,
        ]);
    }
}
