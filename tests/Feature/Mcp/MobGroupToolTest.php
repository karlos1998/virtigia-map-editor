<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\Virtigia\CheckMobGroupTool;
use App\Models\BaseNpc;
use App\Models\DynamicModel;
use App\Models\Map as GameMap;
use App\Models\Npc;
use App\Models\NpcGroup;
use App\Models\User;
use App\Services\Mcp\AiChangeSetService;
use App\Services\Mcp\GameContentSearchService;
use App\Services\Mcp\McpWorldService;
use App\Services\QuestSafety\WorldAuditInvalidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobGroupToolTest extends TestCase
{
    use RefreshDatabase;

    private GameMap $map;

    protected function setUp(): void
    {
        parent::setUp();
        app(McpWorldService::class)->use('test');
        $this->removeFixtures();
        $this->map = GameMap::query()->create(['name' => 'Polana MCP groups', 'src' => 'maps/test.gif',
            'x' => 14, 'y' => 8, 'col' => str_repeat('0', 112), 'battleground' => '', 'water' => '', 'pvp' => 0]);
    }

    protected function tearDown(): void
    {
        app(McpWorldService::class)->use('test');
        $this->removeFixtures();
        DynamicModel::clearGlobalConnection();
        parent::tearDown();
    }

    public function test_real_groups_are_previewed_created_read_back_and_reverted(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(3, 1);
        $c = $this->mob(2, 3);
        $a->update(['manually_group_detached' => true]);
        $locationIds = [$a->locations()->sole()->id, $b->locations()->sole()->id, $c->locations()->sole()->id];
        $report = $this->check($a, $b, $c);
        $this->assertTrue($report['valid'], implode(' ', $report['errors']));
        $this->assertCount(3, $report['pairs']);
        $this->assertSame(2, $report['pairs'][0]['steps']);
        $this->assertSame(['x' => 1, 'y' => 1], $report['pairs'][0]['path'][0]);
        $this->assertSame(['x' => 3, 'y' => 1], end($report['pairs'][0]['path']));
        $user = User::factory()->create();
        $service = app(AiChangeSetService::class);
        $draft = $service->draft($user, 'test', 'Grupa na polanie', null, [$this->operation($a, $b, $c)]);
        $this->assertNull($a->fresh()->group_id);
        $this->assertCount(3, $draft->validation['mob_groups']['groups'][0]['members']);
        $applied = $service->apply($user, $draft->id, $draft->revision);
        $groupId = $applied->result['created']['npc_groups'][0];
        foreach ([$a, $b, $c] as $npc) {
            $this->assertSame($groupId, (int) $npc->fresh()->group_id);
            $this->assertFalse($npc->fresh()->manually_group_detached);
        }
        $read = app(GameContentSearchService::class)->search('test', 'Mob MCP groups', ['npcs'], $this->map->name, 25);
        $this->assertSame([$groupId], array_values(array_unique(array_column($read['results']['npcs'], 'group_id'))));
        $this->assertFalse($this->check($a, $b)['valid']);
        $service->revert($user, $draft->id);
        $this->assertNull($a->fresh()->group_id);
        $this->assertNull($b->fresh()->group_id);
        $this->assertNull($c->fresh()->group_id);
        $this->assertTrue($a->fresh()->manually_group_detached);
        $this->assertFalse(NpcGroup::query()->whereKey($groupId)->exists());
        $this->assertSame($locationIds, [$a->locations()->sole()->id, $b->locations()->sole()->id, $c->locations()->sole()->id]);
    }

    public function test_group_only_batches_can_create_separate_pairs_without_merging_them(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(2, 1);
        $c = $this->mob(9, 6);
        $d = $this->mob(10, 6);
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $draft = $service->draft($user, 'test', 'Dwie grupy', null, [$this->operation($a, $b), $this->operation($c, $d)]);
        $service->apply($user, $draft->id, $draft->revision);
        $this->assertSame($a->fresh()->group_id, $b->fresh()->group_id);
        $this->assertSame($c->fresh()->group_id, $d->fresh()->group_id);
        $this->assertNotSame($a->fresh()->group_id, $c->fresh()->group_id);
        $service->revert($user, $draft->id);
    }

    #[DataProvider('walls')]
    public function test_mobs_cannot_be_grouped_through_walls_or_diagonal_corners(array $rows, array $first, array $second, ?int $expectedSteps): void
    {
        $this->map->update(['x' => strlen($rows[0]), 'y' => count($rows), 'col' => implode('', $rows)]);
        $a = $this->mob(...$first);
        $b = $this->mob(...$second);
        $report = $this->check($a, $b);
        $this->assertFalse($report['valid']);
        $this->assertFalse($report['pairs'][0]['clear_line']);
        $this->assertSame($expectedSteps, $report['pairs'][0]['steps']);
        $validation = app(AiChangeSetService::class)->validateOperations([$this->operation($a, $b)]);
        $this->assertFalse($validation['valid']);
    }

    public static function walls(): array
    {
        return [
            'sealed wall' => [['00100', '00100', '00100'], [1, 1], [3, 1], null],
            'distant opening' => [['00100', '00100', '00100', '00100', '00100', '00000'], [1, 0], [3, 0], 12],
            'near opening still separates mobs' => [['00000', '00100', '00000'], [1, 1], [3, 1], 4],
            'diagonal corner' => [['010', '100', '000'], [0, 0], [1, 1], null],
        ];
    }

    public function test_all_pairs_have_short_paths_instead_of_only_nearby_chain_links(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(5, 1);
        $c = $this->mob(10, 1);
        $this->assertTrue($this->check($a, $b)['valid']);
        $this->assertTrue($this->check($b, $c)['valid']);
        $report = $this->check($a, $b, $c);
        $this->assertFalse($report['valid']);
        $this->assertSame(9, $report['pairs'][1]['steps']);
    }

    public function test_other_npcs_block_group_paths_but_members_do_not_block_each_other(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(5, 1);
        $blocker = $this->mob(3, 1);
        $this->assertFalse($this->check($a, $b)['valid']);
        $this->assertTrue($this->check($a, $blocker, $b)['valid']);
        $blocker->update(['enabled' => false]);
        $this->assertTrue($this->check($a, $b)['valid']);
    }

    public function test_invalid_or_ambiguous_members_and_mixed_batches_are_rejected(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(3, 1);
        $service = app(AiChangeSetService::class);
        $operation = $this->operation($a, $b);
        $this->assertFalse($service->validateOperations([$operation, $operation])['valid']);
        $invalid = $operation;
        $invalid['data']['npc_ids'] = [$a->id, $a->id];
        $this->assertFalse($service->validateOperations([$invalid])['valid']);
        $invalid['data']['npc_ids'] = [$a->id, PHP_INT_MAX];
        $this->assertFalse($service->validateOperations([$invalid])['valid']);
        $this->assertFalse($service->validateOperations([$operation, ['type' => 'update_map_collisions', 'map_id' => $this->map->id, 'data' => ['collision' => $this->map->col]]])['valid']);
        $this->assertFalse($service->validateOperations([array_replace($operation, ['data' => $operation['data'] + ['max_path_steps' => 100]])])['valid']);
        $b->update(['enabled' => false]);
        $this->assertFalse($this->check($a, $b)['valid']);
        $b->update(['enabled' => true]);
        $b->base->update(['category' => 'NPC']);
        $this->assertFalse($this->check($a, $b)['valid']);
        $b->base->update(['category' => 'MOB']);
        $b->locations()->create(['map_id' => $this->map->id, 'x' => 4, 'y' => 1]);
        $this->assertFalse($this->check($a, $b)['valid']);
        $b->locations()->orderByDesc('id')->first()->delete();
        $this->map->update(['col' => '0']);
        $this->assertFalse($this->check($a, $b)['valid']);
    }

    public function test_mobs_on_other_maps_or_collision_tiles_cannot_join(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(3, 1);
        $other = $this->map->replicate();
        $other->name = 'Druga polana MCP groups';
        $other->save();
        $b->locations()->sole()->update(['map_id' => $other->id]);
        $this->assertFalse($this->check($a, $b)['valid']);
        $b->locations()->sole()->update(['map_id' => $this->map->id]);
        $collision = $this->map->col;
        $collision[17] = '1';
        $this->map->update(['col' => $collision]);
        $this->assertFalse($this->check($a, $b)['valid']);
    }

    #[DataProvider('staleChanges')]
    public function test_stale_drafts_never_create_groups(string $change): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(3, 1);
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $draft = $service->draft($user, 'test', 'Nieaktualna grupa', null, [$this->operation($a, $b)]);
        if ($change === 'collision') {
            $collision = $this->map->col;
            $collision[100] = '1';
            $this->map->update(['col' => $collision]);
        } elseif ($change === 'position') {
            $b->locations()->sole()->update(['x' => 4]);
        } else {
            $group = NpcGroup::query()->create();
            $b->update(['group_id' => $group->id]);
        }
        try {
            $service->apply($user, $draft->id, $draft->revision);
            $this->fail('A stale group draft must fail.');
        } catch (ValidationException) {
            $this->assertNull($a->fresh()->group_id);
            $this->assertSame('draft', $draft->fresh()->status);
        }
    }

    public static function staleChanges(): array
    {
        return [['collision'], ['position'], ['membership']];
    }

    public function test_apply_rechecks_geometry_inside_the_write_transaction(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(3, 1);
        $user = User::factory()->create();
        $service = app(AiChangeSetService::class);
        $draft = $service->draft($user, 'test', 'Zmiana w trakcie zapisu', null, [$this->operation($a, $b)]);
        $mutated = false;
        $this->mock(WorldAuditInvalidator::class)->shouldReceive('invalidate')->andReturnUsing(function () use (&$mutated): void {
            if ($mutated) {
                return;
            }
            $mutated = true;
            $collision = $this->map->col;
            $collision[16] = '1';
            GameMap::query()->whereKey($this->map->id)->getQuery()->update(['col' => $collision]);
        });
        try {
            $service->apply($user, $draft->id, $draft->revision);
            $this->fail('A collision introduced before the locked check must reject the group.');
        } catch (ValidationException) {
            $this->assertTrue($mutated);
            $this->assertNull($a->fresh()->group_id);
            $this->assertNull($b->fresh()->group_id);
            $this->assertSame('draft', $draft->fresh()->status);
        }
    }

    public function test_revert_refuses_to_delete_a_group_with_a_later_member(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(3, 1);
        $outsider = $this->mob(5, 3);
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $draft = $service->draft($user, 'test', 'Chroniona grupa', null, [$this->operation($a, $b)]);
        $applied = $service->apply($user, $draft->id, $draft->revision);
        $groupId = $applied->result['created']['npc_groups'][0];
        $outsider->update(['group_id' => $groupId]);
        try {
            $service->revert($user, $draft->id);
            $this->fail('An outsider must prevent rollback.');
        } catch (ValidationException) {
            $this->assertTrue(NpcGroup::query()->whereKey($groupId)->exists());
            $this->assertSame($groupId, (int) $outsider->fresh()->group_id);
        }
        $outsider->update(['group_id' => null]);
        $service->revert($user, $draft->id);
    }

    public function test_later_spatial_edits_cannot_break_an_existing_group(): void
    {
        $a = $this->mob(1, 1);
        $b = $this->mob(3, 1);
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $draft = $service->draft($user, 'test', 'Grupa chroniona przed przesunięciem', null, [$this->operation($a, $b)]);
        $service->apply($user, $draft->id, $draft->revision);
        $location = $b->locations()->sole();
        foreach (['move_npc_location', 'remove_npc_location'] as $type) {
            $data = ['location_id' => $location->id, 'expected_map_id' => $this->map->id, 'expected_x' => 3, 'expected_y' => 1];
            if ($type === 'move_npc_location') {
                $data += ['map_id' => $this->map->id, 'x' => 10, 'y' => 7];
            }
            $this->assertFalse($service->validateOperations([['type' => $type, 'npc_id' => $b->id, 'data' => $data]])['valid']);
        }
        $this->assertFalse($service->validateOperations([['type' => 'update_map_collisions', 'map_id' => $this->map->id, 'data' => ['collision' => $this->map->col]]])['valid']);
        $service->revert($user, $draft->id);
    }

    /** @return array<string, mixed> */
    private function check(Npc ...$npcs): array
    {
        return app(CheckMobGroupTool::class)->handle(new Request(['world' => 'test', 'map_id' => $this->map->id,
            'npc_ids' => array_map(fn (Npc $npc): int => (int) $npc->id, $npcs)]))->getStructuredContent();
    }

    /** @return array<string, mixed> */
    private function operation(Npc ...$npcs): array
    {
        return ['type' => 'create_npc_group', 'data' => ['map_id' => $this->map->id,
            'npc_ids' => array_map(fn (Npc $npc): int => (int) $npc->id, $npcs)]];
    }

    private function mob(int $x, int $y): Npc
    {
        $base = BaseNpc::factory()->create(['name' => 'Mob MCP groups', 'src' => 'test.gif', 'lvl' => 272, 'category' => 'MOB', 'profession' => 'w', 'rank' => 'NORMAL', 'type' => 0]);
        $npc = new Npc;
        $npc->forceFill(['base_npc_id' => $base->id])->save();
        $npc->locations()->create(['map_id' => $this->map->id, 'x' => $x, 'y' => $y]);

        return $npc;
    }

    private function removeFixtures(): void
    {
        $bases = BaseNpc::query()->where('name', 'Mob MCP groups')->get();
        $npcs = Npc::query()->whereIn('base_npc_id', $bases->pluck('id'))->get();
        $groups = $npcs->pluck('group_id')->filter()->all();
        $npcs->each(function (Npc $npc): void {
            $npc->locations()->delete();
            $npc->delete();
        });
        NpcGroup::query()->whereKey($groups)->delete();
        $bases->each->delete();
        GameMap::query()->where('name', 'like', '%MCP groups')->delete();
    }
}
