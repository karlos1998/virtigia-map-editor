<?php

namespace Tests\Feature\Mcp;

use App\Models\BaseNpc;
use App\Models\DynamicModel;
use App\Models\Npc;
use App\Models\User;
use App\Services\Mcp\AiChangeSetService;
use App\Services\Mcp\GameContentSearchService;
use App\Services\Mcp\McpWorldService;
use App\Services\QuestSafety\WorldAuditInvalidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BaseNpcRenameTest extends TestCase
{
    use RefreshDatabase;

    private BaseNpc $npc;

    protected function setUp(): void
    {
        parent::setUp();
        app(McpWorldService::class)->use('test');
        $this->removeFixtures();
        $this->npc = BaseNpc::factory()->create(['name' => '<i>Traktaty MCP rename</i>', 'src' => 'test.gif',
            'lvl' => 0, 'category' => 'NPC', 'rank' => 'NORMAL', 'profession' => 'w', 'guaranteed_loot' => true]);
    }

    protected function tearDown(): void
    {
        app(McpWorldService::class)->use('test');
        $this->removeFixtures();
        DynamicModel::clearGlobalConnection();
        parent::tearDown();
    }

    public function test_name_is_previewed_changed_for_shared_npcs_and_reverted_without_other_changes(): void
    {
        foreach ([true, false] as $enabled) {
            $placed = new Npc;
            $placed->forceFill(['base_npc_id' => $this->npc->id, 'enabled' => $enabled])->save();
        }
        $before = $this->npc->refresh()->getAttributes();
        $placements = Npc::query()->where('base_npc_id', $this->npc->id)->orderBy('id')->get()->map->getAttributes()->all();
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $draft = $service->draft($user, 'test', 'Oczyszczenie nazwy', null, [$this->operation()]);
        $this->assertSame($before['name'], $this->npc->fresh()->name);
        $applied = $service->apply($user, $draft->id, $draft->revision);
        $this->assertSame('Traktaty MCP rename', $this->npc->fresh()->name);
        $this->assertSame(Arr::except($before, ['name', 'updated_at']), Arr::except($this->npc->fresh()->getAttributes(), ['name', 'updated_at']));
        $read = app(GameContentSearchService::class)->search('test', 'Traktaty MCP rename', ['base_npcs', 'npcs'], null, 25);
        $this->assertSame('Traktaty MCP rename', $read['results']['base_npcs'][0]['name']);
        $this->assertSame(['Traktaty MCP rename', 'Traktaty MCP rename'], array_column($read['results']['npcs'], 'name'));
        $this->assertSame($placements, Npc::query()->where('base_npc_id', $this->npc->id)->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame([$this->npc->id], $applied->result['renamed_base_npcs']);
        $service->revert($user, $draft->id);
        $this->assertSame(Arr::except($before, ['updated_at']), Arr::except($this->npc->fresh()->getAttributes(), ['updated_at']));
    }

    public function test_invalid_name_changes_are_rejected(): void
    {
        $service = app(AiChangeSetService::class);
        $operation = $this->operation();
        foreach ([[], ['name' => 'Traktaty MCP rename'], ['expected_name' => $this->npc->name],
            ['name' => '', 'expected_name' => $this->npc->name], ['name' => '   ', 'expected_name' => $this->npc->name],
            ['name' => 12, 'expected_name' => $this->npc->name], ['name' => str_repeat('x', 256), 'expected_name' => $this->npc->name],
            ['name' => 'Traktaty MCP rename', 'expected_name' => 12], ['name' => 'Traktaty MCP rename', 'expected_name' => 'Nieaktualna'],
            $operation['data'] + ['lvl' => 500]] as $data) {
            $invalid = $operation;
            $invalid['data'] = $data;
            $this->assertFalse($service->validateOperations([$invalid])['valid']);
        }
        $this->assertFalse($service->validateOperations([array_replace($operation, ['base_npc_id' => 0])])['valid']);
        $this->assertFalse($service->validateOperations([array_replace($operation, ['base_npc_id' => PHP_INT_MAX])])['valid']);
        $this->assertSame('<i>Traktaty MCP rename</i>', $this->npc->fresh()->name);
    }

    public function test_later_name_changes_prevent_apply_and_revert(): void
    {
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $draft = $service->draft($user, 'test', 'Nieaktualna nazwa', null, [$this->operation()]);
        $this->npc->update(['name' => 'Inne traktaty MCP rename']);
        try {
            $service->apply($user, $draft->id, $draft->revision);
            $this->fail('A changed name must prevent apply.');
        } catch (ValidationException) {
            $this->assertSame('Inne traktaty MCP rename', $this->npc->fresh()->name);
        }
        $this->npc->update(['name' => '<i>Traktaty MCP rename</i>']);
        $draft = $service->draft($user, 'test', 'Chronione cofnięcie nazwy', null, [$this->operation()]);
        $service->apply($user, $draft->id, $draft->revision);
        $this->npc->update(['name' => 'Nowa nazwa MCP rename']);
        try {
            $service->revert($user, $draft->id);
            $this->fail('A later edit must prevent revert.');
        } catch (ValidationException) {
            $this->assertSame('Nowa nazwa MCP rename', $this->npc->fresh()->name);
        }
        $this->npc->update(['name' => 'Traktaty MCP rename']);
        $service->revert($user, $draft->id);
        $this->assertSame('<i>Traktaty MCP rename</i>', $this->npc->fresh()->name);
    }

    public function test_name_and_loot_changes_on_the_same_npc_are_both_reverted(): void
    {
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $draft = $service->draft($user, 'test', 'Nazwa i flaga', null, [$this->operation(),
            ['type' => 'update_base_npc', 'base_npc_id' => $this->npc->id, 'data' => ['expected_guaranteed_loot' => true, 'guaranteed_loot' => false]]]);
        $service->apply($user, $draft->id, $draft->revision);
        $this->assertSame('Traktaty MCP rename', $this->npc->fresh()->name);
        $this->assertFalse($this->npc->fresh()->guaranteed_loot);
        $service->revert($user, $draft->id);
        $this->assertSame('<i>Traktaty MCP rename</i>', $this->npc->fresh()->name);
        $this->assertTrue($this->npc->fresh()->guaranteed_loot);
    }

    public function test_name_is_checked_again_under_the_write_lock(): void
    {
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $draft = $service->draft($user, 'test', 'Zmiana przed blokadą', null, [$this->operation()]);
        $mutated = false;
        $this->mock(WorldAuditInvalidator::class)->shouldReceive('invalidate')->andReturnUsing(function () use (&$mutated): void {
            if ($mutated) {
                return;
            }
            $mutated = true;
            BaseNpc::query()->whereKey($this->npc->id)->getQuery()->update(['name' => 'Nazwa równoległa MCP rename']);
        });
        try {
            $service->apply($user, $draft->id, $draft->revision);
            $this->fail('The name changed before the row lock must prevent apply.');
        } catch (ValidationException) {
            $this->assertTrue($mutated);
            $this->assertSame('draft', $draft->fresh()->status);
            $this->assertSame('<i>Traktaty MCP rename</i>', $this->npc->fresh()->name);
        }
    }

    /** @return array<string, mixed> */
    private function operation(): array
    {
        return ['type' => 'rename_base_npc', 'base_npc_id' => $this->npc->id,
            'data' => ['name' => 'Traktaty MCP rename', 'expected_name' => '<i>Traktaty MCP rename</i>']];
    }

    private function removeFixtures(): void
    {
        BaseNpc::query()->where('name', 'like', '%MCP rename%')->get()->each(function (BaseNpc $base): void {
            $base->locations()->get()->each(function (Npc $npc): void {
                $npc->locations()->delete();
                $npc->delete();
            });
            $base->delete();
        });
    }
}
