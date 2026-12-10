<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\VirtigiaContentServer;
use App\Mcp\Tools\Virtigia\AnalyzeRetroLootTool;
use App\Mcp\Tools\Virtigia\ApplyChangeSetTool;
use App\Mcp\Tools\Virtigia\BrowseVisualReferencesTool;
use App\Mcp\Tools\Virtigia\DraftChangeSetTool;
use App\Mcp\Tools\Virtigia\GetBaseItemTool;
use App\Mcp\Tools\Virtigia\GetBaseNpcLootTool;
use App\Mcp\Tools\Virtigia\GetDialogCapabilitiesTool;
use App\Mcp\Tools\Virtigia\GetDialogGraphTool;
use App\Mcp\Tools\Virtigia\GetQuestTool;
use App\Mcp\Tools\Virtigia\GetRetroBuildOptionsTool;
use App\Mcp\Tools\Virtigia\GetShopInventoryTool;
use App\Mcp\Tools\Virtigia\GetWritingContextTool;
use App\Mcp\Tools\Virtigia\InspectMapTool;
use App\Mcp\Tools\Virtigia\InspectMapTransitionsTool;
use App\Mcp\Tools\Virtigia\InspectRetroNpcTool;
use App\Mcp\Tools\Virtigia\ListChangeSetsTool;
use App\Mcp\Tools\Virtigia\ListOutfitDirectoriesTool;
use App\Mcp\Tools\Virtigia\ProfileTool;
use App\Mcp\Tools\Virtigia\RevertChangeSetTool;
use App\Mcp\Tools\Virtigia\SearchGameContentTool;
use App\Mcp\Tools\Virtigia\SimulateRetroCombatTool;
use App\Models\BaseItem;
use App\Models\BaseNpc;
use App\Models\BaseNpcLoot;
use App\Models\Dialog;
use App\Models\DialogCounter;
use App\Models\Door;
use App\Models\DynamicModel;
use App\Models\Hotel;
use App\Models\HotelRoom;
use App\Models\Map as GameMap;
use App\Models\Npc;
use App\Models\Quest;
use App\Models\QuestStepAutoProgress;
use App\Models\QuestStepAutoProgressMob;
use App\Models\Shop;
use App\Models\ShopItem;
use App\Models\User;
use App\Models\WorldTemplate;
use App\Services\Mcp\AiChangeSetService;
use App\Services\Mcp\GameContentSearchService;
use App\Services\Mcp\McpWorldService;
use App\Services\Mcp\RetroEngineAnalysisService;
use App\Services\OutfitAssetService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use Laravel\Mcp\Server\Transport\JsonRpcRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class VirtigiaContentServerTest extends TestCase
{
    use RefreshDatabase;

    public function test_complete_tool_catalog_is_returned_in_one_page(): void
    {
        $server = app()->make(VirtigiaContentServer::class, [
            'transport' => new FakeTransporter,
        ]);
        $request = new JsonRpcRequest(1, 'tools/list', []);
        $response = app(ListTools::class)->handle($request, $server->createContext());
        $payload = json_decode($response->toJson(), true, flags: JSON_THROW_ON_ERROR);
        $toolNames = array_column($payload['result']['tools'], 'name');

        $this->assertCount(count(self::toolNames()), $toolNames);
        $this->assertArrayNotHasKey('nextCursor', $payload['result']);
        $this->assertContains('inspect_map_transitions', $toolNames);
        $this->assertContains('draft_change_set', $toolNames);
        $this->assertContains('apply_change_set', $toolNames);
        $this->assertContains('revert_change_set', $toolNames);

        $draftSchema = collect($payload['result']['tools'])->firstWhere('name', 'draft_change_set')['inputSchema'];
        $operationTypes = data_get($draftSchema, 'properties.operations.items.properties.type.enum');
        $this->assertContains('copy_map_bundle', $operationTypes);
        $this->assertContains('clone_map', $operationTypes);
        $this->assertContains('rename_map', $operationTypes);
        $this->assertContains('update_map_image', $operationTypes);
        $this->assertContains('create_hotel', $operationTypes);
        $this->assertContains('create_shop', $operationTypes);
        $this->assertContains('update_base_npc', $operationTypes);
        $this->assertContains('rename_base_npc', $operationTypes);
        $this->assertContains('update_base_npc_loot', $operationTypes);
        $this->assertContains('get_base_npc_loot', $toolNames);
        $this->assertArrayHasKey('shop_key', data_get($draftSchema, 'properties.operations.items.properties'));
        $this->assertContains('replace_hotel_rooms', $operationTypes);
        $this->assertContains('move_npc_location', $operationTypes);
        $this->assertContains('remove_npc_location', $operationTypes);
        $this->assertContains('create_npc_group', $operationTypes);
        $this->assertContains('check_mob_group', $toolNames);
        $operationData = data_get($draftSchema, 'properties.operations.items.properties.data.properties');
        $this->assertArrayHasKey('buy_price_percent', $operationData);
        $this->assertArrayHasKey('npc_ids', $operationData);
        $this->assertArrayHasKey('currency_item_key', $operationData);
        $this->assertArrayHasKey('replace_map_ids', $operationData);
        $this->assertArrayHasKey('npc_links', $operationData);
        $this->assertArrayHasKey('transition_overrides', $operationData);
    }

    public function test_existing_loot_policy_is_readable_previewed_updated_and_reverted(): void
    {
        app(McpWorldService::class)->use('test');
        $npc = BaseNpc::factory()->create(['name' => 'Polityka łupu MCP', 'src' => 'test.gif', 'lvl' => 40, 'rank' => 'NORMAL', 'category' => 'MOB', 'profession' => 'w']);
        $items = collect([true, false])->map(fn (bool $flag) => BaseItem::query()->create(['stats' => '', 'cl' => 0, 'pr' => 0, 'edited_manually' => true, 'name' => 'Test polityki łupu', 'src' => 'test.gif', 'category' => 'neutrals', 'rarity' => 'common', 'price' => 175, 'currency' => 'gold', 'attributes' => []]));
        $loots = $items->map(function (BaseItem $item, int $index) use ($npc): BaseNpcLoot {
            $loot = new BaseNpcLoot;
            $loot->forceFill(['base_npc_id' => $npc->id, 'base_item_id' => $item->id, 'destroy_on_level_gap' => $index === 0])->save();

            return $loot;
        });
        $user = User::factory()->create();
        $service = app(AiChangeSetService::class);
        try {
            $read = app(GetBaseNpcLootTool::class)->handle(new Request(['world' => 'test', 'base_npc_id' => $npc->id]))->getStructuredContent();
            $this->assertSame([true, false], array_column($read['loots'], 'destroy_on_level_gap'));
            $this->assertSame($loots->pluck('id')->all(), array_column($read['loots'], 'loot_id'));
            $sources = app(GameContentSearchService::class)->baseItem('test', $items[0]->id)['item']['base_npc_loots'];
            $this->assertTrue($sources[0]['destroy_on_level_gap']);
            $this->assertSame($loots[0]->id, $sources[0]['loot_id']);
            $operation = ['type' => 'update_base_npc_loot', 'base_npc_id' => $npc->id, 'item_id' => $items[0]->id,
                'data' => ['expected_destroy_on_level_gap' => true, 'destroy_on_level_gap' => false]];
            $draft = $service->draft($user, 'test', 'Ochrona istniejącego łupu', null, [$operation]);
            $this->assertTrue((bool) $loots[0]->fresh()->destroy_on_level_gap);
            $this->assertSame($operation, $service->present($draft)['operations'][0]);
            $applied = $service->apply($user, $draft->id, $draft->revision);
            $this->assertFalse((bool) $loots[0]->fresh()->destroy_on_level_gap);
            $this->assertSame([$loots[0]->id], $applied->result['updated']['base_npc_loots']);
            $this->assertTrue($applied->before_snapshot['base_npc_loots'][$loots[0]->id]['destroy_on_level_gap']);
            $this->assertFalse($applied->after_snapshot['base_npc_loots'][$loots[0]->id]['destroy_on_level_gap']);
            $this->assertCount(2, BaseNpcLoot::query()->where('base_npc_id', $npc->id)->get());
            $this->assertFalse((bool) $loots[1]->fresh()->destroy_on_level_gap);

            $loots[0]->refresh()->forceFill(['destroy_on_level_gap' => true])->save();
            try {
                $service->revert($user, $draft->id);
                $this->fail('A later edit must prevent revert.');
            } catch (ValidationException) {
                $this->assertTrue((bool) $loots[0]->fresh()->destroy_on_level_gap);
            }
            $loots[0]->refresh()->forceFill(['destroy_on_level_gap' => false])->save();
            $service->revert($user, $draft->id);
            $this->assertTrue((bool) $loots[0]->fresh()->destroy_on_level_gap);

            $reverse = $operation;
            $reverse['item_id'] = $items[1]->id;
            $reverse['data'] = ['expected_destroy_on_level_gap' => false, 'destroy_on_level_gap' => true];
            $draft = $service->draft($user, 'test', 'Włączenie niszczenia', null, [$reverse]);
            $service->apply($user, $draft->id, $draft->revision);
            $this->assertTrue((bool) $loots[1]->fresh()->destroy_on_level_gap);
            $service->revert($user, $draft->id);
            $this->assertFalse((bool) $loots[1]->fresh()->destroy_on_level_gap);

            $stale = $service->draft($user, 'test', 'Nieaktualna ochrona', null, [$operation]);
            $loots[0]->refresh()->forceFill(['destroy_on_level_gap' => false])->save();
            $this->expectException(ValidationException::class);
            $service->apply($user, $stale->id, $stale->revision);
        } finally {
            BaseNpcLoot::query()->where('base_npc_id', $npc->id)->delete();
            $npc->delete();
            $items->each(fn (BaseItem $item) => $item->forceDelete());
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_loot_policy_update_rejects_missing_ambiguous_stale_or_invalid_input(): void
    {
        app(McpWorldService::class)->use('test');
        $npc = BaseNpc::factory()->create(['name' => 'Walidacja łupu MCP', 'src' => 'test.gif', 'lvl' => 40, 'rank' => 'NORMAL', 'category' => 'MOB', 'profession' => 'w']);
        $item = BaseItem::query()->create(['stats' => '', 'cl' => 0, 'pr' => 0, 'edited_manually' => true, 'name' => 'Test łupu', 'src' => 'test.gif', 'category' => 'neutrals', 'rarity' => 'common', 'price' => 175, 'currency' => 'gold', 'attributes' => []]);
        $service = app(AiChangeSetService::class);
        $operation = ['type' => 'update_base_npc_loot', 'base_npc_id' => $npc->id, 'item_id' => $item->id,
            'data' => ['expected_destroy_on_level_gap' => true, 'destroy_on_level_gap' => false]];
        try {
            $this->assertFalse($service->validateOperations([$operation])['valid']);
            $loot = new BaseNpcLoot;
            $loot->forceFill(['base_npc_id' => $npc->id, 'base_item_id' => $item->id, 'destroy_on_level_gap' => true])->save();
            $this->assertTrue($service->validateOperations([$operation])['valid']);
            foreach ([[], ['destroy_on_level_gap' => false], ['expected_destroy_on_level_gap' => true, 'destroy_on_level_gap' => 'false'], ['expected_destroy_on_level_gap' => 1, 'destroy_on_level_gap' => false], ['expected_destroy_on_level_gap' => false, 'destroy_on_level_gap' => false], $operation['data'] + ['price' => 500]] as $data) {
                $invalid = $operation;
                $invalid['data'] = $data;
                $this->assertFalse($service->validateOperations([$invalid])['valid']);
            }
            $this->assertFalse($service->validateOperations([$operation, $operation])['valid']);
            $this->assertFalse($service->validateOperations([array_replace($operation, ['base_npc_id' => 0])])['valid']);
            $this->assertFalse($service->validateOperations([array_replace($operation, ['item_id' => '1'])])['valid']);
            $this->assertFalse($service->validateOperations([$operation + ['item_key' => 'other']])['valid']);
            $duplicate = new BaseNpcLoot;
            $duplicate->forceFill(['base_npc_id' => $npc->id, 'base_item_id' => $item->id, 'destroy_on_level_gap' => true])->save();
            $this->assertFalse($service->validateOperations([$operation])['valid']);
            $this->assertTrue((bool) $loot->fresh()->destroy_on_level_gap);
        } finally {
            BaseNpcLoot::query()->where('base_npc_id', $npc->id)->delete();
            $npc->delete();
            $item->forceDelete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_mcp_guaranteed_loot_can_be_previewed_applied_with_item_and_reverted(): void
    {
        app(McpWorldService::class)->use('test');
        $npc = BaseNpc::factory()->create(['name' => 'NPC łupu MCP', 'src' => 'test.gif', 'lvl' => 70, 'rank' => 'NORMAL', 'category' => 'NPC', 'profession' => 'w', 'guaranteed_loot' => false]);
        $item = BaseItem::query()->create(['stats' => '', 'cl' => 0, 'pr' => 0, 'edited_manually' => true, 'name' => 'Posążek testowy MCP', 'src' => 'test.gif', 'category' => 'quests', 'rarity' => 'common', 'price' => 0, 'currency' => 'unset', 'attributes' => []]);
        $user = User::factory()->create();
        $service = app(AiChangeSetService::class);

        try {
            $operation = [
                'type' => 'update_base_npc', 'base_npc_id' => $npc->id,
                'data' => ['expected_guaranteed_loot' => false, 'guaranteed_loot' => true],
            ];
            $draft = $service->draft($user, 'test', 'Gwarantowany posążek', null, [
                $operation,
                ['type' => 'attach_item_to_base_npc_loot', 'base_npc_id' => $npc->id, 'item_id' => $item->id, 'data' => ['destroy_on_level_gap' => false]],
            ]);
            $this->assertFalse($npc->fresh()->guaranteed_loot);
            $this->assertFalse(BaseNpcLoot::query()->where('base_npc_id', $npc->id)->exists());
            $before = $npc->getAttributes();
            $applied = $service->apply($user, $draft->id, $draft->revision);
            $this->assertTrue($npc->fresh()->guaranteed_loot);
            $this->assertSame([$npc->id], $applied->result['updated']['base_npcs']);
            $loot = BaseNpcLoot::query()->where('base_npc_id', $npc->id)->sole();
            $this->assertSame($item->id, $loot->base_item_id);
            $this->assertFalse((bool) $loot->destroy_on_level_gap);
            $this->assertSame($before['name'], $npc->fresh()->name);
            $this->assertSame($before['lvl'], $npc->fresh()->lvl);

            $npc->refresh()->update(['guaranteed_loot' => false]);
            try {
                $service->revert($user, $draft->id);
                $this->fail('A conflicting edit must prevent revert.');
            } catch (ValidationException) {
                $this->assertNotNull($loot->fresh());
            }
            $npc->refresh()->update(['guaranteed_loot' => true]);
            $service->revert($user, $draft->id);
            $this->assertFalse($npc->fresh()->guaranteed_loot);
            $this->assertNull($loot->fresh());

            $stale = $service->draft($user, 'test', 'Stary szkic', null, [$operation]);
            $npc->refresh()->update(['guaranteed_loot' => true]);
            $this->expectException(ValidationException::class);
            $service->apply($user, $stale->id, $stale->revision);
        } finally {
            BaseNpcLoot::query()->where('base_npc_id', $npc->id)->delete();
            $npc->delete();
            $item->forceDelete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_mcp_guaranteed_loot_rejects_missing_npcs_non_booleans_and_unrelated_fields(): void
    {
        app(McpWorldService::class)->use('test');
        $npc = BaseNpc::factory()->create(['name' => 'NPC łupu MCP', 'src' => 'test.gif', 'lvl' => 70, 'rank' => 'NORMAL', 'category' => 'NPC', 'profession' => 'w', 'guaranteed_loot' => false]);
        $service = app(AiChangeSetService::class);
        try {
            foreach ([
                [],
                ['guaranteed_loot' => 'true', 'expected_guaranteed_loot' => false],
                ['guaranteed_loot' => true, 'expected_guaranteed_loot' => 0],
                ['guaranteed_loot' => true, 'expected_guaranteed_loot' => true],
                ['guaranteed_loot' => true, 'expected_guaranteed_loot' => false, 'lvl' => 999],
            ] as $data) {
                $this->assertFalse($service->validateOperations([[
                    'type' => 'update_base_npc', 'base_npc_id' => $npc->id, 'data' => $data,
                ]])['valid']);
            }
            $this->assertFalse($service->validateOperations([[
                'type' => 'update_base_npc', 'base_npc_id' => 0,
                'data' => ['guaranteed_loot' => true, 'expected_guaranteed_loot' => false],
            ]])['valid']);
            $invalidLoot = $service->validateOperations([[
                'type' => 'attach_item_to_base_npc_loot', 'base_npc_id' => $npc->id, 'item_id' => 0,
                'data' => ['destroy_on_level_gap' => 'false'],
            ]]);
            $this->assertFalse($invalidLoot['valid']);
            $this->assertStringContainsString('destroy_on_level_gap', implode(' ', $invalidLoot['errors']));
            $this->assertFalse($npc->fresh()->guaranteed_loot);
        } finally {
            $npc->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_mcp_shop_creation_inventory_dialog_and_revert(): void
    {
        Storage::fake('s3');
        app(McpWorldService::class)->use('test');
        $user = User::factory()->create();
        $service = app(AiChangeSetService::class);
        try {
            $operations = [
                ['type' => 'create_base_item', 'key' => 'ink', 'data' => [
                    'name' => 'Kałamarz testowy MCP', 'image_data_uri' => $this->itemImageDataUri(),
                    'category' => 'neutrals', 'rarity' => 'common', 'price' => 750000, 'currency' => 'gold', 'attributes' => [],
                ]],
                ['type' => 'create_shop', 'key' => 'scribe', 'data' => [
                    'name' => 'Sklep skryby MCP', 'buy_price_percent' => 70,
                    'sell_price_percent' => 100, 'max_buy_price' => 100000,
                    'binds_items_permanently' => false, 'currency_item_key' => 'ink',
                ]],
                ['type' => 'attach_item_to_shop', 'shop_key' => 'scribe', 'item_key' => 'ink', 'row' => 1, 'column' => 2],
                ['type' => 'create_dialog', 'key' => 'scribe-dialog', 'data' => [
                    'name' => 'Rozmowa skryby MCP',
                    'nodes' => [
                        ['key' => 'start', 'type' => 'start'],
                        ['key' => 'greeting', 'type' => 'special', 'content' => 'Czego potrzebujesz?', 'options' => [['key' => 'buy', 'label' => 'Chcę kupić kałamarz.']]],
                        ['key' => 'shop', 'type' => 'shop', 'shop_key' => 'scribe'],
                    ],
                    'edges' => [
                        ['source_node_key' => 'start', 'target_node_key' => 'greeting'],
                        ['source_node_key' => 'greeting', 'source_option_key' => 'buy', 'target_node_key' => 'shop'],
                    ],
                ]],
            ];
            $count = Shop::query()->count();
            $draft = $service->draft($user, 'test', 'Sklep MCP', null, $operations);
            $this->assertSame($count, Shop::query()->count());
            $applied = $service->apply($user, $draft->id, $draft->revision);
            $refs = $applied->result['references'];
            $shop = Shop::query()->findOrFail($refs['shops']['scribe']);
            $this->assertSame($refs['items']['ink'], $shop->currency_item_id);
            $this->assertFalse($shop->binds_items_permanently);
            $inventory = app(GameContentSearchService::class)->shopInventory('test', $shop->id)['shop'];
            $this->assertSame(70, $inventory['buy_price_percent']);
            $this->assertSame(100, $inventory['sell_price_percent']);
            $this->assertSame(100000, $inventory['max_buy_price']);
            $this->assertFalse($inventory['binds_items_permanently']);
            $this->assertSame([10], $inventory['occupied_positions']);
            $this->assertCount(79, $inventory['free_positions']);
            $dialog = Dialog::query()->findOrFail($refs['dialogs']['scribe-dialog']);
            $node = $dialog->nodes()->where('type', 'shop')->sole();
            $this->assertSame($shop->id, $node->shop_id);

            $patch = $service->draft($user, 'test', 'Zachowanie sklepu', null, [[
                'type' => 'patch_dialog', 'dialog_id' => $dialog->id,
                'data' => ['nodes' => [['id' => $node->id, 'position' => ['x' => 100, 'y' => 200]]]],
            ]]);
            $service->apply($user, $patch->id, $patch->revision);
            $this->assertSame($shop->id, $node->fresh()->shop_id);
            $service->revert($user, $patch->id);

            $shop->update(['name' => 'Zmieniony sklep MCP']);
            try {
                $service->revert($user, $draft->id);
                $this->fail('Edited shops must block rollback.');
            } catch (ValidationException) {
                $this->assertNotNull($shop->fresh());
            }
            $shop->getConnection()->table('shops')->where('id', $shop->id)->update($applied->after_snapshot['shops'][0]);
            $outside = Dialog::query()->create(['name' => 'Obcy dialog sklepu MCP']);
            $outsideNode = $outside->nodes()->create(['type' => 'shop', 'shop_id' => $shop->id, 'position' => ['x' => 0, 'y' => 0]]);
            try {
                $service->revert($user, $draft->id);
                $this->fail('Outside dialog references must block rollback.');
            } catch (ValidationException) {
                $this->assertNotNull($shop->fresh());
            }
            $outsideNode->delete();
            $outside->delete();
            $extra = new ShopItem;
            $extra->forceFill(['shop_id' => $shop->id, 'item_id' => $refs['items']['ink'], 'position' => 11])->save();
            try {
                $service->revert($user, $draft->id);
                $this->fail('Later inventory additions must block rollback.');
            } catch (ValidationException) {
                $this->assertNotNull($shop->fresh());
            }
            $extra->delete();
            $service->revert($user, $draft->id);
            $this->assertNull(Shop::query()->find($shop->id));
            $this->assertFalse(ShopItem::query()->where('shop_id', $shop->id)->exists());
            $this->assertNull(Dialog::query()->find($dialog->id));
        } finally {
            $dialogs = Dialog::query()->whereIn('name', ['Rozmowa skryby MCP', 'Obcy dialog sklepu MCP'])->get();
            foreach ($dialogs as $dialog) {
                $dialog->edges()->delete();
                foreach ($dialog->nodes as $node) {
                    $node->options()->delete();
                }
                $dialog->nodes()->delete();
                $dialog->delete();
            }
            $shops = Shop::query()->whereIn('name', ['Sklep skryby MCP', 'Zmieniony sklep MCP'])->pluck('id');
            ShopItem::query()->whereIn('shop_id', $shops)->delete();
            Shop::query()->whereKey($shops)->delete();
            BaseItem::withTrashed()->where('name', 'Kałamarz testowy MCP')->forceDelete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_mcp_shop_can_be_created_with_gold_and_connected_to_an_existing_dialog(): void
    {
        app(McpWorldService::class)->use('test');
        $service = app(AiChangeSetService::class);
        $user = User::factory()->create();
        $dialog = Dialog::query()->create(['name' => 'Stary dialog sklepu MCP']);
        $node = $dialog->nodes()->create(['type' => 'special', 'content' => 'Witaj w sklepie.', 'position' => ['x' => 0, 'y' => 0]]);
        try {
            $operations = [
                ['type' => 'create_shop', 'key' => 'gold-shop', 'data' => [
                    'name' => 'Złoty sklep MCP', 'buy_price_percent' => 0, 'sell_price_percent' => 1000,
                    'max_buy_price' => 0, 'binds_items_permanently' => true,
                ]],
                ['type' => 'patch_dialog', 'dialog_id' => $dialog->id, 'data' => [
                    'nodes' => [['id' => $node->id, 'type' => 'shop', 'shop_key' => 'gold-shop']],
                ]],
            ];
            $draft = $service->draft($user, 'test', 'Sklep w starym dialogu', null, $operations);
            $applied = $service->apply($user, $draft->id, $draft->revision);
            $shopId = $applied->result['references']['shops']['gold-shop'];
            $shop = Shop::query()->findOrFail($shopId);
            $this->assertTrue($shop->binds_items_permanently);
            $this->assertNull($shop->currency_item_id);
            $this->assertSame($shopId, $node->fresh()->shop_id);
            $this->assertSame('shop', $node->fresh()->type);
            $this->assertCount(80, app(GameContentSearchService::class)->shopInventory('test', $shopId)['shop']['free_positions']);
            $service->revert($user, $draft->id);
            $this->assertNull(Shop::query()->find($shopId));
            $this->assertSame('special', $node->fresh()->type);
            $this->assertSame('Witaj w sklepie.', $node->fresh()->content);
            $this->assertNull($node->fresh()->shop_id);
        } finally {
            $dialog->nodes()->delete();
            $dialog->delete();
            Shop::query()->where('name', 'Złoty sklep MCP')->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_mcp_shop_validation_rejects_bad_settings_references_and_inventory(): void
    {
        app(McpWorldService::class)->use('test');
        try {
            $service = app(AiChangeSetService::class);
            $create = ['type' => 'create_shop', 'key' => 'scribe', 'data' => [
                'name' => 'Sklep walidacja MCP', 'buy_price_percent' => 70, 'sell_price_percent' => 100, 'max_buy_price' => 100000,
            ]];
            $this->assertTrue($service->validateOperations([$create])['valid']);
            foreach ([['buy_price_percent' => -1], ['buy_price_percent' => 101], ['sell_price_percent' => 99], ['sell_price_percent' => 1001], ['max_buy_price' => 1000001], ['binds_items_permanently' => 'yes'], ['name' => ' '], ['unexpected' => true], ['currency_item_id' => 2147483647], ['currency_item_key' => 'missing']] as $fields) {
                $bad = $create;
                $bad['data'] = array_replace($bad['data'], $fields);
                $this->assertFalse($service->validateOperations([$bad])['valid'], json_encode($fields));
            }
            $this->assertFalse($service->validateOperations([$create, $create])['valid']);
            foreach ([
                ['key' => 'shop', 'type' => 'shop', 'shop_key' => 'missing'],
                ['key' => 'shop', 'type' => 'shop'],
                ['key' => 'shop', 'type' => 'shop', 'shop_key' => 'scribe', 'shop_id' => 2147483647],
                ['key' => 'shop', 'type' => 'special', 'shop_key' => 'scribe'],
            ] as $node) {
                $dialog = ['type' => 'create_dialog', 'key' => 'dialog', 'data' => ['name' => 'Dialog', 'nodes' => [$node]]];
                $this->assertFalse($service->validateOperations([$create, $dialog])['valid'], json_encode($node));
            }
            $dialog = ['type' => 'create_dialog', 'key' => 'dialog', 'data' => ['name' => 'Dialog', 'nodes' => [['key' => 'shop', 'type' => 'shop', 'shop_key' => 'scribe']]]];
            $this->assertTrue($service->validateOperations([$create, $dialog])['valid']);
            $this->assertFalse($service->validateOperations([$dialog, $create])['valid']);
            $item = BaseItem::query()->create([
                'name' => 'Towar walidacja MCP', 'src' => 'items/test.png', 'stats' => '', 'cl' => 0, 'pr' => 0,
                'edited_manually' => true, 'attributes' => [], 'category' => 'neutrals', 'rarity' => 'common', 'price' => 100, 'currency' => 'gold',
            ]);
            $attach = ['type' => 'attach_item_to_shop', 'shop_key' => 'scribe', 'item_id' => $item->id, 'position' => 0];
            $this->assertTrue($service->validateOperations([$create, $attach])['valid']);
            $this->assertFalse($service->validateOperations([$create, $attach, $attach])['valid']);
            $duplicate = array_replace($attach, ['position' => 1]);
            $this->assertFalse($service->validateOperations([$create, $attach, $duplicate])['valid']);
            $this->assertFalse($service->validateOperations([$create, array_replace($attach, ['position' => 80])])['valid']);
            $this->assertFalse($service->validateOperations([$create, array_replace($attach, ['shop_id' => 2147483647])])['valid']);
        } finally {
            BaseItem::withTrashed()->where('name', 'Towar walidacja MCP')->forceDelete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_protected_resource_metadata_points_to_virtigia_oauth(): void
    {
        config()->set('services.virtigia_page.url', 'https://virtigia.example');

        $this->getJson('/.well-known/oauth-protected-resource')
            ->assertOk()
            ->assertJson([
                'resource' => url('/mcp/virtigia'),
                'authorization_servers' => ['https://virtigia.example'],
                'scopes_supported' => ['mcp:use'],
            ]);
    }

    public function test_mcp_endpoint_requires_a_virtigia_access_token(): void
    {
        $this->postJson('/mcp/virtigia', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ])->assertUnauthorized()
            ->assertHeader('WWW-Authenticate');
    }

    public function test_employee_can_initialize_an_authenticated_mcp_session(): void
    {
        config()->set('services.virtigia_page.url', 'https://virtigia.example');
        Http::fake([
            'https://virtigia.example/api/mcp/profile' => Http::response([
                'id' => 321,
                'login' => 'quest-maker',
                'name' => 'Quest Maker',
                'email' => 'quest-maker@example.com',
                'map_editor_access' => true,
                'forum_background_src' => null,
                'src' => '',
                'roles' => ['game_master'],
                'permissions' => ['map-editor-access'],
            ]),
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer valid-virtigia-token',
            'Accept' => 'application/json, text/event-stream',
        ])->postJson('/mcp/virtigia', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'Codex test', 'version' => '1.0.0'],
            ],
        ]);

        $response->assertOk();
        $this->assertStringContainsString('Virtigia Content Server', $response->getContent());
        $this->assertDatabaseHas('users', ['id' => 321, 'login' => 'quest-maker']);
    }

    public function test_incomplete_base_npc_creation_is_rejected(): void
    {
        $validation = app(AiChangeSetService::class)->validateOperations([
            ['type' => 'create_base_npc', 'data' => ['name' => 'NPC AI']],
        ]);

        $this->assertFalse($validation['valid']);
        $this->assertNotEmpty($validation['errors']);
    }

    public function test_map_and_base_npc_can_be_created_placed_inspected_and_reverted(): void
    {
        Storage::fake('s3');
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $service = app(AiChangeSetService::class);
            $changeSet = $service->draft($user, 'test', 'Nowa mapa i BaseNPC', null, [[
                'type' => 'create_map',
                'key' => 'training_ground',
                'data' => [
                    'name' => 'Polana treningowa',
                    'image_data_uri' => $this->imageDataUri(64, 64),
                    'blocked_tiles' => [
                        ['x' => 1, 'y' => 0],
                        ['x' => 0, 'y' => 1],
                    ],
                ],
            ], [
                'type' => 'create_base_npc',
                'key' => 'training_guard',
                'data' => [
                    'name' => 'Strażnik polany',
                    'image_data_uri' => $this->imageDataUri(32, 48),
                    'level' => 20,
                    'rank' => 'NORMAL',
                    'category' => 'NPC',
                    'profession' => 'w',
                    'type' => 0,
                    'facing' => 3,
                ],
            ], [
                'type' => 'place_npc',
                'base_npc_key' => 'training_guard',
                'locations' => [[
                    'map_key' => 'training_ground',
                    'x' => 0,
                    'y' => 0,
                ]],
            ], [
                'type' => 'update_map_collisions',
                'map_key' => 'training_ground',
                'data' => [
                    'mode' => 'block',
                    'tiles' => [['x' => 1, 'y' => 1]],
                ],
            ]]);

            $applied = $service->apply($user, $changeSet->id, 1);
            $mapId = $applied->result['references']['maps']['training_ground'];
            $baseNpcId = $applied->result['references']['base_npcs']['training_guard'];
            $map = GameMap::query()->findOrFail($mapId);
            $baseNpc = BaseNpc::query()->findOrFail($baseNpcId);
            $inspection = app(GameContentSearchService::class)->map('test', $mapId);

            $this->assertSame(2, $map->x);
            $this->assertSame(2, $map->y);
            $this->assertSame('0111', $map->col);
            $this->assertSame(['01', '11'], $inspection['map']['collision_rows']);
            $this->assertSame('index = y * width_tiles + x', $inspection['collision_format']['index_formula']);
            $this->assertSame(3, $baseNpc->wt);
            $this->assertTrue(\App\Models\Npc::query()->where('base_npc_id', $baseNpcId)->exists());
            $this->assertTrue(\App\Models\NpcLocation::query()->where([
                'map_id' => $mapId,
                'x' => 0,
                'y' => 0,
            ])->exists());
            Storage::disk('s3')->assertExists('img/locations/'.$map->src);
            Storage::disk('s3')->assertExists('img/npc/'.$baseNpc->src);

            $service->revert($user, $changeSet->id);

            $this->assertFalse(GameMap::query()->whereKey($mapId)->exists());
            $this->assertFalse(BaseNpc::query()->whereKey($baseNpcId)->exists());
            Storage::disk('s3')->assertMissing('img/locations/'.$map->src);
            Storage::disk('s3')->assertMissing('img/npc/'.$baseNpc->src);
        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_stamina_actions_are_validated_in_dialog_nodes_and_options(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $service = app(AiChangeSetService::class);
            $dialog = Dialog::query()->create(['name' => 'Dzwonek']);
            foreach (['create_dialog', 'patch_dialog'] as $type) {
                foreach (['node', 'option'] as $location) {
                    $node = ['key' => 'menu', 'type' => 'special', 'content' => 'Odpoczynek'];
                    if ($location === 'node') {
                        $node['additional_actions'] = ['addStamina' => ['value' => 30, 'value2' => 86400]];
                    } else {
                        $node['options'] = [['key' => 'rest', 'label' => 'Odpocznij', 'additional_actions' => [
                            'addStamina' => ['value' => 30, 'value2' => 86400],
                        ]]];
                    }
                    $operation = [
                        'type' => $type, 'key' => 'bell', 'dialog_id' => $dialog->id,
                        'data' => ['name' => 'Dzwonek', 'nodes' => [$node]],
                    ];
                    $this->assertTrue($service->validateOperations([$operation])['valid']);
                    if ($location === 'node') {
                        $operation['data']['nodes'][0]['additional_actions']['addStamina']['value'] = -30;
                    } else {
                        $operation['data']['nodes'][0]['options'][0]['additional_actions']['addStamina']['value2'] = -1;
                    }
                    $this->assertFalse($service->validateOperations([$operation])['valid']);
                }
            }
        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_map_graphic_can_be_replaced_and_reverted_preserving_original_assets_and_collisions(): void
    {
        $disk = Storage::fake('s3');
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $map = $this->createMap('Korytarz', 2, 2);
            $map->forceFill(['col' => '1001', 'thumbnail_src' => 'test/old-thumbnail.png'])->save();
            $oldSource = $map->src;
            $oldThumbnail = $map->thumbnail_src;
            $disk->put('img/locations/'.$oldSource, 'original');
            $disk->put('img/locations/'.$oldThumbnail, 'original thumbnail');
            $service = app(AiChangeSetService::class);
            $operation = [
                'type' => 'update_map_image',
                'map_id' => $map->id,
                'data' => ['expected_src' => $oldSource, 'image_data_uri' => $this->imageDataUri(64, 64)],
            ];
            $invalidSize = $operation;
            $invalidSize['data']['image_data_uri'] = $this->imageDataUri(32, 64);
            $this->assertFalse($service->validateOperations([$invalidSize])['valid']);
            $invalidSource = $operation;
            $invalidSource['data']['expected_src'] = 'another-map.png';
            $this->assertFalse($service->validateOperations([$invalidSource])['valid']);

            $changeSet = $service->draft($user, 'test', 'Drzwi korytarza', null, [$operation]);
            $this->assertSame($oldSource, $map->fresh()->src);
            $applied = $service->apply($user, $changeSet->id, 1);
            $map->refresh();
            $this->assertSame('1001', $map->col);
            $this->assertNotSame($oldSource, $map->src);
            $this->assertNotSame($oldThumbnail, $map->thumbnail_src);
            $newAssets = $applied->result['map_image_assets'];
            $this->assertCount(2, $newAssets);
            $disk->assertExists($newAssets);
            $disk->assertExists(['img/locations/'.$oldSource, 'img/locations/'.$oldThumbnail]);

            $service->revert($user, $changeSet->id);
            $this->assertSame($oldSource, $map->fresh()->src);
            $this->assertSame($oldThumbnail, $map->fresh()->thumbnail_src);
            $this->assertSame('1001', $map->fresh()->col);
            $disk->assertMissing($newAssets);
            $disk->assertExists(['img/locations/'.$oldSource, 'img/locations/'.$oldThumbnail]);
        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_existing_map_can_be_renamed_and_reverted_without_changing_its_id(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $map = $this->createMap('Izba 6', 16, 16);
            $service = app(AiChangeSetService::class);
            $operation = [
                'type' => 'rename_map',
                'map_id' => $map->id,
                'data' => ['name' => 'Knajpa pod Czarnym Tulipanem - Izba 6', 'expected_name' => 'Izba 6'],
            ];
            $this->assertFalse($service->validateOperations([array_replace($operation, ['map_id' => 0])])['valid']);
            $this->assertFalse($service->validateOperations([array_replace($operation, ['data' => ['name' => '']])])['valid']);

            $changeSet = $service->draft($user, 'test', 'Zmiana nazwy izby', null, [$operation]);
            $this->assertSame('Izba 6', $map->fresh()->name);

            $applied = $service->apply($user, $changeSet->id, 1);
            $this->assertSame([$map->id], $applied->result['updated']['maps']);
            $this->assertSame($operation['data']['name'], $map->fresh()->name);
            $this->assertSame($map->src, $map->fresh()->src);
            $this->assertSame($map->col, $map->fresh()->col);
            $this->assertFalse($service->validateOperations([$operation])['valid']);

            $service->revert($user, $changeSet->id);
            $this->assertSame('Izba 6', $map->fresh()->name);
        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_same_world_clone_and_gold_hotel_can_be_drafted_applied_and_reverted(): void
    {
        $disk = Storage::fake('s3');
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $floor = $this->createMap('Piętro zajazdu', 20, 20);
            $source = $this->createMap('Izba 6', 16, 16);
            $source->forceFill([
                'src' => 'maps/room.png',
                'thumbnail_src' => 'maps/room-thumb.png',
                'col' => '1'.str_repeat('0', 255),
                'parent_map_id' => $floor->id,
            ])->save();
            $disk->put('img/locations/'.$source->src, 'room graphic');
            $disk->put('img/locations/'.$source->thumbnail_src, 'room thumbnail');
            $oldDoor = Door::query()->create([
                'map_id' => $floor->id, 'x' => 14, 'y' => 9,
                'go_map_id' => $source->id, 'go_x' => 8, 'go_y' => 12,
            ]);
            $baseItem = BaseItem::query()->create([
                'name' => 'Klucz testowy',
                'src' => 'items/test/key.png',
                'stats' => '',
                'cl' => 0,
                'pr' => 0,
                'edited_manually' => true,
                'attributes' => ['description' => 'Stary zajazd'],
                'category' => 'keys',
                'rarity' => 'common',
                'price' => 0,
                'currency' => 'unset',
            ]);
            $dialog = Dialog::query()->create(['name' => 'Łucja']);
            $intro = $dialog->nodes()->create(['type' => 'special', 'content' => 'Słucham?', 'position' => ['x' => 0, 'y' => 0]]);
            $operations = [
                ['type' => 'clone_map', 'key' => 'room', 'data' => ['source_map_id' => $source->id, 'name' => 'Izba 5']],
                ['type' => 'create_map_transition', 'key' => 'entrance', 'data' => [
                    'source_map_id' => $floor->id, 'source_x' => 12, 'source_y' => 9,
                    'destination_map_key' => 'room', 'destination_x' => 8, 'destination_y' => 12,
                ]],
                ['type' => 'create_map_transition', 'data' => [
                    'source_map_key' => 'room', 'source_x' => 8, 'source_y' => 12,
                    'destination_map_id' => $floor->id, 'destination_x' => 12, 'destination_y' => 9,
                ]],
                ['type' => 'clone_base_item', 'key' => 'rental-key', 'source_base_item_id' => $baseItem->id, 'data' => [
                    'name' => 'Klucz do tawerny',
                    'attributes_patch' => ['description' => 'Knajpa pod Czarnym Tulipanem'],
                ]],
                ['type' => 'create_hotel', 'key' => 'tulipan', 'data' => [
                    'name' => 'Knajpa pod Czarnym Tulipanem',
                    'currency' => 'gold',
                    'period' => 'month',
                    'rooms' => [
                        ['transition_key' => 'entrance', 'item_key' => 'rental-key', 'price' => 1_000_000],
                        ['transition_id' => $oldDoor->id, 'item_key' => 'rental-key', 'price' => 1_000_000],
                    ],
                ]],
                ['type' => 'patch_dialog', 'dialog_id' => $dialog->id, 'data' => [
                    'nodes' => [
                        ['id' => $intro->id, 'key' => 'intro', 'options' => [['key' => 'rent', 'label' => 'Szukam izby.']]],
                        ['key' => 'hotel', 'type' => 'hotel', 'hotel_key' => 'tulipan'],
                    ],
                    'edges' => [['source_node_id' => null, 'source_node_key' => 'intro', 'source_option_key' => 'rent', 'target_node_key' => 'hotel']],
                ]],
            ];

            $service = app(AiChangeSetService::class);
            $duplicate = $operations;
            $duplicate[4]['data']['rooms'][] = $operations[4]['data']['rooms'][0];
            $this->assertFalse($service->validateOperations($duplicate)['valid']);
            $wrongOrder = $operations;
            [$wrongOrder[4], $wrongOrder[5]] = [$wrongOrder[5], $wrongOrder[4]];
            $this->assertFalse($service->validateOperations($wrongOrder)['valid']);
            $outsideMap = $operations;
            $outsideMap[1]['data']['destination_x'] = 16;
            $this->assertFalse($service->validateOperations($outsideMap)['valid']);

            $changeSet = $service->draft($user, 'test', 'Wynajem pod Czarnym Tulipanem', null, $operations);
            $this->assertFalse(Hotel::query()->where('name', 'Knajpa pod Czarnym Tulipanem')->exists());
            $this->assertFalse(GameMap::query()->where('name', 'Izba 5')->exists());

            $applied = $service->apply($user, $changeSet->id, 1);
            $references = $applied->result['references'];
            $hotel = Hotel::query()->with('rooms')->findOrFail($references['hotels']['tulipan']);
            $map = GameMap::query()->findOrFail($references['maps']['room']);
            $key = BaseItem::query()->findOrFail($references['items']['rental-key']);
            $entrance = Door::query()->findOrFail($references['map_transitions']['entrance']);

            $this->assertSame('gold', $hotel->currency->value);
            $this->assertSame('month', $hotel->period->value);
            $this->assertSame([$entrance->id, $oldDoor->id], $hotel->rooms->sortBy('id')->pluck('door_id')->values()->all());
            $this->assertSame([1_000_000], $hotel->rooms->pluck('price')->unique()->values()->all());
            $this->assertSame([$key->id], $hotel->rooms->pluck('base_item_id')->unique()->values()->all());
            $this->assertSame($baseItem->src, $key->src);
            $this->assertSame('Knajpa pod Czarnym Tulipanem', $key->attributes['description']);
            $hotelNode = $dialog->nodes()->where('type', 'hotel')->sole();
            $this->assertSame($hotel->id, $hotelNode->hotel_id);
            $edge = $dialog->edges()->sole();
            $this->assertNull($edge->source_node_id);
            $this->assertSame($intro->options()->sole()->id, $edge->source_option_id);
            $this->assertSame($hotelNode->id, $edge->target_node_id);
            $this->assertSame($map->id, $entrance->go_map_id);
            $this->assertSame($floor->id, $map->doors()->sole()->go_map_id);
            $this->assertSame($source->col, $map->col);
            $this->assertSame($floor->id, $map->parent_map_id);
            $this->assertNotSame($source->src, $map->src);
            $this->assertSame('room graphic', $disk->get('img/locations/'.$map->src));
            $this->assertSame('room thumbnail', $disk->get('img/locations/'.$map->thumbnail_src));

            $service->revert($user, $changeSet->id);

            $this->assertFalse(Hotel::query()->whereKey($hotel->id)->exists());
            $this->assertFalse(HotelRoom::query()->where('hotel_id', $hotel->id)->exists());
            $this->assertFalse(GameMap::query()->whereKey($map->id)->exists());
            $this->assertFalse(Door::query()->whereKey($entrance->id)->exists());
            $this->assertTrue(Door::query()->whereKey($oldDoor->id)->exists());
            $this->assertFalse(BaseItem::withTrashed()->whereKey($key->id)->exists());
            $this->assertSame([$intro->id], $dialog->nodes()->pluck('id')->all());
            $disk->assertMissing(['img/locations/'.$map->src, 'img/locations/'.$map->thumbnail_src]);
            $disk->assertExists(['img/locations/'.$source->src, 'img/locations/'.$source->thumbnail_src]);
        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_map_bundle_copies_assets_placements_and_explicit_external_transitions_and_can_be_reverted(): void
    {
        Storage::fake('s3');
        app(McpWorldService::class)->use('test');

        try {
            $outside = $this->createMap('Istniejąca mapa docelowa', 8, 8);
            $outside->forceFill(['col' => str_repeat('0', 64)])->save();
            $firstMapId = (int) GameMap::query()->max('id') + 10;
            $secondMapId = $firstMapId + 1;
            $source = $this->createMapBundleSource($firstMapId, $secondMapId);
            $user = User::factory()->create();
            $service = app(AiChangeSetService::class);
            $operation = [
                'type' => 'copy_map_bundle',
                'data' => [
                    'source_world' => 'bundle-source',
                    'map_ids' => [$firstMapId, $secondMapId],
                    'map_links' => [['source_id' => 80, 'target_id' => $outside->id]],
                ],
            ];

            $draft = $service->draft($user, 'test', 'Kopia budynku', null, [$operation]);
            $this->assertCount(4, $draft->validation['map_bundle']['transitions']);
            $this->assertCount(2, $draft->validation['map_bundle']['locations']);
            $this->assertStringContainsString('dwa nadmiarowe zera', implode(' ', $draft->validation['warnings']));
            $this->assertStringContainsString('Pominięto przejście 5', implode(' ', $draft->validation['warnings']));
            $this->assertFalse(GameMap::query()->whereKey($firstMapId)->exists());

            $applied = $service->apply($user, $draft->id, $draft->revision);
            $map = GameMap::query()->findOrFail($firstMapId);
            $this->assertSame('0100', $map->col);
            $this->assertSame($firstMapId, GameMap::query()->findOrFail($secondMapId)->parent_map_id);
            $this->assertSame($outside->id, $map->parent_map_id);
            $npc = Npc::query()->findOrFail($applied->result['created']['npcs'][0]);
            $this->assertSame([$firstMapId, $secondMapId], $npc->locations()->orderBy('map_id')->pluck('map_id')->all());
            $this->assertSame(3, $npc->base->wt);
            $this->assertSame('parter', Storage::disk('s3')->get('img/locations/'.$map->src));
            $npcAsset = 'img/npc/'.$npc->base->src;
            $this->assertSame('npc bytes', Storage::disk('s3')->get($npcAsset));
            $this->assertTrue(Door::query()->where(['map_id' => $outside->id, 'go_map_id' => $firstMapId, 'min_lvl' => null])->exists());
            $this->assertTrue(Door::query()->where(['map_id' => $firstMapId, 'go_map_id' => $outside->id, 'min_lvl' => 50])->exists());

            $service->revert($user, $draft->id);
            $this->assertFalse(GameMap::query()->whereKey($firstMapId)->exists());
            $this->assertTrue(GameMap::query()->whereKey($outside->id)->exists());
            $this->assertFalse(Door::query()->where('map_id', $outside->id)->exists());
            $this->assertSame('010000', $source->table('maps')->where('id', $firstMapId)->value('col'));
            Storage::disk('s3')->assertExists('img/locations/classic/parter.png');
            Storage::disk('s3')->assertMissing('img/locations/'.$map->src);
            Storage::disk('s3')->assertMissing($npcAsset);

            $staleDraft = $service->draft($user, 'test', 'Powtórny szkic', null, [$operation]);
            $source->table('maps')->where('id', $firstMapId)->update(['col' => '0000']);
            try {
                $service->apply($user, $staleDraft->id, $staleDraft->revision);
                $this->fail('Zmienione źródło powinno unieważnić szkic.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('zmienił się', $exception->getMessage());
            }
            $this->assertFalse(GameMap::query()->whereKey($firstMapId)->exists());
        } finally {
            DynamicModel::clearGlobalConnection();
            DB::purge('bundle_source');
        }
    }

    public function test_map_bundle_replaces_only_explicit_maps_reuses_npc_and_fully_restores_old_content(): void
    {
        $this->withMapBundleReplacement(function ($service, $user, $operation, $map, $outside, $npc, $source): void {
            $beforeMap = $map->fresh()->getAttributes();
            $beforeLocations = $npc->locations()->orderBy('id')->get()->map->getAttributes()->all();
            $beforeDoors = Door::query()->where(fn ($query) => $query->where('map_id', $map->id)->orWhere('go_map_id', $map->id))
                ->orderBy('id')->get()->map->getAttributes()->all();
            $draft = $service->draft($user, 'test', 'Wymiana budynku', null, [$operation]);
            $this->assertSame([$map->id], $draft->validation['map_bundle']['replaced_map_ids']);
            $this->assertCount(3, $draft->validation['map_bundle']['removed_transitions']);
            $this->assertStringContainsString('np. na meblu', implode(' ', $draft->validation['warnings']));
            $this->assertSame($beforeMap, $map->fresh()->getAttributes());
            $applied = $service->apply($user, $draft->id, $draft->revision);
            $newMapId = $operation['data']['map_ids'][1];
            $this->assertSame([$newMapId], $applied->result['created']['maps']);
            $this->assertSame([$map->id], $applied->result['updated']['maps']);
            $this->assertCount(1, $applied->result['created']['npcs']);
            $this->assertCount(1, $applied->result['created']['base_npcs']);
            $this->assertSame('Parter', $map->fresh()->name);
            $this->assertSame('0100', $map->fresh()->col);
            $this->assertSame(['rain' => false], $map->fresh()->weather_settings);
            $this->assertSame('Zachowany dialog', $npc->fresh()->dialog->name);
            $this->assertSame('NPC docelowy', $npc->fresh()->base->name);
            $this->assertTrue($npc->locations()->where(['map_id' => $outside->id, 'x' => 3, 'y' => 3])->exists());
            $this->assertTrue($npc->locations()->where(['map_id' => $newMapId, 'x' => 1, 'y' => 1])->exists());
            $this->assertTrue(Door::query()->where(['map_id' => $outside->id, 'x' => 4, 'y' => 4, 'go_map_id' => $map->id])->exists());
            $this->assertSame('parter', Storage::disk('s3')->get('img/locations/'.$map->fresh()->src));
            $newAssets = $applied->result['map_image_assets'];
            $this->assertNotEmpty($newAssets);
            $service->revert($user, $draft->id);
            $this->assertSame($beforeMap, $map->fresh()->getAttributes());
            $this->assertSame($beforeLocations, $npc->locations()->orderBy('id')->get()->map->getAttributes()->all());
            $this->assertSame($beforeDoors, Door::query()->where(fn ($query) => $query->where('map_id', $map->id)->orWhere('go_map_id', $map->id))
                ->orderBy('id')->get()->map->getAttributes()->all());
            $this->assertFalse(GameMap::query()->whereKey($newMapId)->exists());
            Storage::disk('s3')->assertMissing($newAssets);
            Storage::disk('s3')->assertExists(['img/locations/retro/old.png', 'img/locations/retro/old-thumb.png', 'img/locations/classic/parter.png']);
        });
    }

    public function test_map_bundle_requires_exact_replacement_and_npc_mapping_and_valid_transition_overrides(): void
    {
        $this->withMapBundleReplacement(function ($service, $user, $operation, $map, $outside): void {
            $invalidPayloads = [
                array_diff_key($operation['data'], ['replace_map_ids' => true]),
                array_replace($operation['data'], ['replace_map_ids' => [$outside->id]]),
                array_replace($operation['data'], ['replace_map_ids' => $operation['data']['map_ids']]),
                array_diff_key($operation['data'], ['npc_links' => true]),
                array_replace($operation['data'], ['npc_links' => [['source_id' => 999, 'target_id' => $operation['data']['npc_links'][0]['target_id']]]]),
                array_replace($operation['data'], ['transition_overrides' => [['source_id' => 999, 'source_x' => 1]]]),
                array_replace($operation['data'], ['transition_overrides' => [['source_id' => 1, 'source_x' => 99]]]),
                array_replace($operation['data'], ['transition_overrides' => [['source_id' => 1, 'destination_x' => 1, 'destination_y' => 0]]]),
                array_replace($operation['data'], ['transition_overrides' => [['source_id' => 1, 'destination_x' => 1, 'destination_y' => 1]]]),
                array_replace($operation['data'], ['transition_overrides' => [['source_id' => 1, 'unexpected' => true]]]),
                array_replace($operation['data'], ['npc_links' => [['source_id' => 18, 'target_id' => 99999999]]]),
                array_replace($operation['data'], ['npc_links' => [
                    ['source_id' => 18, 'target_id' => $operation['data']['npc_links'][0]['target_id']],
                    ['source_id' => 20, 'target_id' => $operation['data']['npc_links'][0]['target_id']],
                ]]),
                array_replace($operation['data'], ['unknown' => true]),
            ];
            foreach ($invalidPayloads as $data) {
                $validation = $service->validateOperations([['type' => 'copy_map_bundle', 'data' => $data]]);
                $this->assertFalse($validation['valid'], json_encode($data));
            }
            $this->assertSame('Stary parter', $map->fresh()->name);
        });
    }

    public static function bundleReplacementEdits(): array
    {
        return array_map(fn (string $edit): array => [$edit], ['map', 'door', 'location', 'npc', 'external_map']);
    }

    #[DataProvider('bundleReplacementEdits')]
    public function test_map_bundle_refuses_stale_destination_before_overwriting(string $edit): void
    {
        $this->withMapBundleReplacement(function ($service, $user, $operation, $map, $outside, $npc) use ($edit): void {
            $draft = $service->draft($user, 'test', 'Szkic przed cudzą edycją', null, [$operation]);
            match ($edit) {
                'map' => $map->forceFill(['name' => 'Nowsza edycja'])->save(),
                'door' => Door::query()->where('map_id', $outside->id)->update(['x' => 6]),
                'location' => $npc->locations()->where('map_id', $map->id)->update(['y' => 1]),
                'npc' => $npc->forceFill(['enabled' => false])->save(),
                'external_map' => $outside->forceFill(['name' => 'Nowsza mapa zewnętrzna'])->save(),
            };
            try {
                $service->apply($user, $draft->id, $draft->revision);
                $this->fail('Szkic nie może nadpisać nowszych danych docelowych.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('zmienił', $exception->getMessage());
            }
            $this->assertFalse(GameMap::query()->whereKey($operation['data']['map_ids'][1])->exists());
        });
    }

    public function test_map_bundle_rollback_refuses_later_map_edits_and_new_placements(): void
    {
        $this->withMapBundleReplacement(function ($service, $user, $operation, $map, $outside, $npc): void {
            $draft = $service->draft($user, 'test', 'Wymiana z ochroną cofania', null, [$operation]);
            $service->apply($user, $draft->id, $draft->revision);
            GameMap::query()->whereKey($map->id)->update(['name' => 'Nowsza nazwa']);
            try {
                $service->revert($user, $draft->id);
                $this->fail('Nie wolno cofnąć późniejszej edycji mapy.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('później edytowana', $exception->getMessage());
            }
            GameMap::query()->whereKey($map->id)->update(['name' => 'Parter']);
            $npc->locations()->create(['map_id' => $map->id, 'x' => 0, 'y' => 0]);
            try {
                $service->revert($user, $draft->id);
                $this->fail('Nie wolno usunąć nowego rozmieszczenia przy cofaniu.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('później edytowana', $exception->getMessage());
            }
            $this->assertSame('Parter', $map->fresh()->name);
        });
    }

    public function test_map_bundle_preserves_unmapped_npcs_and_rejects_restricted_old_transitions(): void
    {
        $this->withMapBundleReplacement(function ($service, $user, $operation, $map, $outside, $npc, $source): void {
            $source->table('maps')->where('id', $map->id)->update(['x' => 3, 'y' => 3, 'col' => '010000000']);
            $map->forceFill(['x' => 3, 'y' => 3, 'col' => '000000000'])->save();
            $base = BaseNpc::query()->create(['name' => 'Zachowany NPC', 'src' => 'test/existing.gif', 'category' => 'NPC', 'type' => 0]);
            $retained = new Npc;
            $retained->forceFill(['base_npc_id' => $base->id])->save();
            $location = $retained->locations()->create(['map_id' => $map->id, 'x' => 2, 'y' => 2]);
            $draft = $service->draft($user, 'test', 'Wymiana z zachowaniem NPC', null, [$operation]);
            $this->assertSame($location->id, $draft->validation['map_bundle']['preserved_locations'][0]['id']);
            $applied = $service->apply($user, $draft->id, $draft->revision);
            $this->assertSame(2, $location->fresh()->x);
            $service->revert($user, $draft->id);
            $oldDoor = Door::query()->where('map_id', $outside->id)->firstOrFail();
            $oldDoor->forceFill(['min_lvl' => 100])->save();
            $validation = $service->validateOperations([$operation]);
            $this->assertFalse($validation['valid']);
            $this->assertStringContainsString('wymagania klucza lub poziomu', implode(' ', $validation['errors']));
            $this->assertSame('Stary parter', $map->fresh()->name);
        });
    }

    public function test_map_bundle_trims_only_zero_padding_outside_map_bounds(): void
    {
        $this->withMapBundleReplacement(function ($service, $user, $operation, $map, $outside, $npc, $source): void {
            foreach ([2, 4, 16] as $padding) {
                $source->table('maps')->where('id', $map->id)->update(['col' => '0100'.str_repeat('0', $padding)]);
                $validation = $service->validateOperations([$operation]);
                $this->assertTrue($validation['valid'], implode(' ', $validation['errors']));
                $this->assertStringContainsString('końca kolizji', implode(' ', $validation['warnings']));
            }
            foreach (['01000001', '010', '010x'] as $invalid) {
                $source->table('maps')->where('id', $map->id)->update(['col' => $invalid]);
                $validation = $service->validateOperations([$operation]);
                $this->assertFalse($validation['valid']);
                $this->assertStringContainsString('nieprawidłową kolizję', implode(' ', $validation['errors']));
            }
            $source->table('maps')->where('id', $map->id)->update(['col' => '01000000']);
            $draft = $service->draft($user, 'test', 'Normalizacja starej kolizji', null, [$operation]);
            $service->apply($user, $draft->id, $draft->revision);
            $this->assertSame('0100', $map->fresh()->col);
            $this->assertSame('01000000', $source->table('maps')->where('id', $map->id)->value('col'));
            $service->revert($user, $draft->id);
        });
    }

    public function test_map_bundle_can_still_revert_legacy_snapshot_shape(): void
    {
        $this->withMapBundleReplacement(function ($service, $user, $operation, $map): void {
            $draft = $service->draft($user, 'test', 'Zgodność starszych snapshotów', null, [$operation]);
            $applied = $service->apply($user, $draft->id, $draft->revision);
            $result = $applied->result;
            $snapshot = $applied->after_snapshot;
            unset($result['map_bundle_version'], $snapshot['map_bundle']['locations'], $snapshot['map_bundle']['doors']);
            $applied->update(['result' => $result, 'after_snapshot' => $snapshot]);
            $service->revert($user, $applied->id);
            $this->assertSame('Stary parter', $map->fresh()->name);
        });
    }

    public function test_map_bundle_refuses_old_hotel_entrances_keys_and_unmapped_external_edges(): void
    {
        $this->withMapBundleReplacement(function ($service, $user, $operation, $map, $outside): void {
            $door = Door::query()->where('map_id', $outside->id)->firstOrFail();
            $item = BaseItem::query()->create(['name' => 'Klucz testowy', 'src' => 'test/key.png', 'stats' => '', 'cl' => 0, 'pr' => 0, 'attributes' => [], 'category' => 'keys', 'rarity' => 'common', 'price' => 0, 'currency' => 'unset']);
            $door->forceFill(['required_base_item_id' => $item->id])->save();
            $this->assertFalse($service->validateOperations([$operation])['valid']);
            $door->forceFill(['required_base_item_id' => null])->save();
            $hotel = Hotel::query()->create(['name' => 'Hotel pakietu', 'currency' => 'gold', 'period' => 'month']);
            $room = HotelRoom::query()->create(['hotel_id' => $hotel->id, 'door_id' => $door->id, 'base_item_id' => $item->id, 'price' => 1]);
            $validation = $service->validateOperations([$operation]);
            $this->assertFalse($validation['valid']);
            $this->assertStringContainsString('pokoju hotelowego', implode(' ', $validation['errors']));
            $room->delete();
            $unmapped = $operation;
            $unmapped['data']['map_links'] = [];
            $validation = $service->validateOperations([$unmapped]);
            $this->assertFalse($validation['valid']);
            $this->assertStringContainsString('poza mapy pakietu', implode(' ', $validation['errors']));
        });
    }

    private function withMapBundleReplacement(callable $test): void
    {
        Storage::fake('s3');
        app(McpWorldService::class)->use('test');
        try {
            $outside = $this->createMap('Mapa zewnętrzna', 8, 8);
            $outside->forceFill(['col' => str_repeat('0', 64)])->save();
            $map = $this->createMap('Stary parter', 2, 2);
            $map->forceFill(['col' => '0000', 'src' => 'retro/old.png', 'thumbnail_src' => 'retro/old-thumb.png', 'parent_map_id' => $outside->id, 'weather_settings' => ['rain' => true]])->save();
            Storage::disk('s3')->put('img/locations/retro/old.png', 'old map');
            Storage::disk('s3')->put('img/locations/retro/old-thumb.png', 'old thumbnail');
            $newMapId = $map->id + 10;
            $source = $this->createMapBundleSource($map->id, $newMapId);
            $source->table('maps')->where('id', $newMapId)->update(['col' => '0100']);
            $source->table('base_npcs')->insert(['id' => 19, 'name' => 'Nowy mieszkaniec', 'src' => 'classic/npc.gif', 'wt' => 0]);
            $source->table('npcs')->insert(['id' => 20, 'base_npc_id' => 19, 'enabled' => true]);
            $source->table('npc_locations')->insert(['map_id' => $newMapId, 'npc_id' => 20, 'x' => 1, 'y' => 0]);
            $source->statement('ALTER TABLE maps ADD COLUMN weather_settings TEXT');
            $source->table('maps')->where('id', $map->id)->update(['weather_settings' => '{"rain":false}']);
            $base = BaseNpc::query()->create(['name' => 'NPC docelowy', 'src' => 'test/existing.gif', 'category' => 'NPC', 'type' => 0]);
            $dialog = Dialog::query()->create(['name' => 'Zachowany dialog']);
            $npc = new Npc;
            $npc->forceFill(['base_npc_id' => $base->id, 'dialog_id' => $dialog->id, 'enabled' => true])->save();
            $npc->locations()->create(['map_id' => $map->id, 'x' => 1, 'y' => 0]);
            $npc->locations()->create(['map_id' => $outside->id, 'x' => 3, 'y' => 3]);
            Door::query()->create(['map_id' => $outside->id, 'x' => 4, 'y' => 4, 'go_map_id' => $map->id, 'go_x' => 0, 'go_y' => 0]);
            Door::query()->create(['map_id' => $map->id, 'x' => 0, 'y' => 0, 'go_map_id' => $outside->id, 'go_x' => 4, 'go_y' => 4]);
            Door::query()->create(['map_id' => $map->id, 'x' => 0, 'y' => 1, 'go_map_id' => $map->id, 'go_x' => 1, 'go_y' => 1]);
            $operation = ['type' => 'copy_map_bundle', 'data' => [
                'source_world' => 'bundle-source',
                'map_ids' => [$map->id, $newMapId],
                'replace_map_ids' => [$map->id],
                'map_links' => [['source_id' => 80, 'target_id' => $outside->id]],
                'npc_links' => [['source_id' => 18, 'target_id' => $npc->id]],
                'transition_overrides' => [
                    ['source_id' => 1, 'source_x' => 4, 'source_y' => 4],
                    ['source_id' => 2, 'destination_x' => 4, 'destination_y' => 4],
                ],
            ]];
            $test(app(AiChangeSetService::class), User::factory()->create(), $operation, $map, $outside, $npc, $source);
        } finally {
            DynamicModel::clearGlobalConnection();
            DB::purge('bundle_source');
        }
    }

    private function createMapBundleSource(int $firstMapId, int $secondMapId): \Illuminate\Database\Connection
    {
        // This fixture represents a separate source world and never points at a game database.
        config()->set('database.connections.bundle_source', ['driver' => 'sqlite', 'database' => ':memory:']);
        WorldTemplate::query()->create([
            'name' => 'Źródło testowe', 'slug' => 'bundle-source', 'connection_name' => 'bundle_source',
            'remote_database_server' => 'fixture', 'database_name' => 'fixture', 'is_active' => true,
        ]);
        $source = DB::connection('bundle_source');
        $source->statement('CREATE TABLE maps (id INTEGER PRIMARY KEY, name TEXT, src TEXT, x INTEGER, y INTEGER, col TEXT, parent_map_id INTEGER, pvp INTEGER, battleground TEXT, water TEXT)');
        $source->statement('CREATE TABLE npcs (id INTEGER PRIMARY KEY, base_npc_id INTEGER, dialog_id INTEGER, enabled INTEGER)');
        $source->statement('CREATE TABLE base_npcs (id INTEGER PRIMARY KEY, name TEXT, src TEXT, wt INTEGER)');
        $source->statement('CREATE TABLE npc_locations (id INTEGER PRIMARY KEY, map_id INTEGER, npc_id INTEGER, x INTEGER, y INTEGER)');
        $source->statement('CREATE TABLE doors (id INTEGER PRIMARY KEY, map_id INTEGER, x INTEGER, y INTEGER, go_map_id INTEGER, go_x INTEGER, go_y INTEGER, min_lvl INTEGER, max_lvl INTEGER)');
        $source->statement('CREATE TABLE hotel_rooms (id INTEGER PRIMARY KEY, door_id INTEGER)');
        $source->table('maps')->insert([
            ['id' => $firstMapId, 'name' => 'Parter', 'src' => 'classic/parter.png', 'x' => 2, 'y' => 2, 'col' => '010000', 'parent_map_id' => 80, 'pvp' => 0, 'battleground' => '', 'water' => ''],
            ['id' => $secondMapId, 'name' => 'Piętro', 'src' => 'classic/pietro.png', 'x' => 2, 'y' => 2, 'col' => '0000', 'parent_map_id' => $firstMapId, 'pvp' => 0, 'battleground' => '', 'water' => ''],
        ]);
        $source->table('base_npcs')->insert(['id' => 17, 'name' => 'Karczmarz', 'src' => 'classic/npc.gif', 'wt' => 3]);
        $source->table('npcs')->insert(['id' => 18, 'base_npc_id' => 17, 'enabled' => true]);
        $source->table('npc_locations')->insert([
            ['map_id' => $firstMapId, 'npc_id' => 18, 'x' => 1, 'y' => 1],
            ['map_id' => $secondMapId, 'npc_id' => 18, 'x' => 1, 'y' => 1],
        ]);
        $source->table('doors')->insert([
            ['id' => 1, 'map_id' => 80, 'x' => 5, 'y' => 5, 'go_map_id' => $firstMapId, 'go_x' => 0, 'go_y' => 1, 'min_lvl' => 0, 'max_lvl' => 0],
            ['id' => 2, 'map_id' => $firstMapId, 'x' => 0, 'y' => 1, 'go_map_id' => 80, 'go_x' => 5, 'go_y' => 5, 'min_lvl' => 50, 'max_lvl' => 0],
            ['id' => 3, 'map_id' => $firstMapId, 'x' => 0, 'y' => 0, 'go_map_id' => $secondMapId, 'go_x' => 0, 'go_y' => 0, 'min_lvl' => 0, 'max_lvl' => 0],
            ['id' => 4, 'map_id' => $secondMapId, 'x' => 0, 'y' => 0, 'go_map_id' => $firstMapId, 'go_x' => 0, 'go_y' => 0, 'min_lvl' => 0, 'max_lvl' => 0],
            ['id' => 5, 'map_id' => $secondMapId, 'x' => 1, 'y' => 0, 'go_map_id' => 81, 'go_x' => 1, 'go_y' => 0, 'min_lvl' => 0, 'max_lvl' => 0],
        ]);

        Storage::disk('s3')->put('img/locations/classic/parter.png', 'parter');
        Storage::disk('s3')->put('img/locations/classic/pietro.png', 'pietro');
        Storage::disk('s3')->put('img/npc/classic/npc.gif', 'npc bytes');

        return $source;
    }

    public function test_map_collision_rejects_wrong_row_major_string_length(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $map = $this->createMap('Mapa kolizji MCP', 4, 3);
            $validation = app(AiChangeSetService::class)->validateOperations([[
                'type' => 'update_map_collisions',
                'map_id' => $map->id,
                'data' => ['mode' => 'replace', 'collision' => '0101'],
            ]]);

            $this->assertFalse($validation['valid']);
            $this->assertStringContainsString('dokładnie 12 zer i jedynek', implode(' ', $validation['errors']));
        } finally {
            GameMap::query()->where('name', 'Mapa kolizji MCP')->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_existing_map_collision_patch_can_be_reverted(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $map = $this->createMap('Mapa cofania kolizji MCP', 3, 2);
            $map->forceFill(['col' => '000000'])->save();
            $service = app(AiChangeSetService::class);
            $changeSet = $service->draft($user, 'test', 'Blokada pola mapy', null, [[
                'type' => 'update_map_collisions',
                'map_id' => $map->id,
                'data' => ['mode' => 'block', 'tiles' => [['x' => 2, 'y' => 1]]],
            ]]);

            $service->apply($user, $changeSet->id, 1);
            $this->assertSame('000001', $map->fresh()->col);

            $service->revert($user, $changeSet->id);
            $this->assertSame('000000', $map->fresh()->col);
        } finally {
            GameMap::query()->where('name', 'Mapa cofania kolizji MCP')->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_new_base_item_with_valid_image_can_be_drafted(): void
    {
        $validation = app(AiChangeSetService::class)->validateOperations([[
            'type' => 'create_base_item',
            'key' => 'quest_token',
            'data' => [
                'name' => 'Żeton zadania',
                'category' => 'quests',
                'rarity' => 'common',
                'price' => 0,
                'currency' => 'unset',
                'attributes' => ['description' => 'Przedmiot testowy'],
                'image_data_uri' => $this->itemImageDataUri(),
            ],
        ]]);

        $this->assertTrue($validation['valid'], implode("\n", $validation['errors']));
    }

    public function test_new_base_item_rejects_image_with_wrong_dimensions(): void
    {
        $validation = app(AiChangeSetService::class)->validateOperations([[
            'type' => 'create_base_item',
            'key' => 'bad_icon',
            'data' => [
                'name' => 'Błędna ikona',
                'category' => 'quests',
                'rarity' => 'common',
                'price' => 0,
                'currency' => 'unset',
                'image_data_uri' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII=',
            ],
        ]]);

        $this->assertFalse($validation['valid']);
        $this->assertStringContainsString('32×32', implode(' ', $validation['errors']));
    }

    public function test_base_item_change_rejects_unsupported_fields_instead_of_ignoring_them(): void
    {
        $validation = app(AiChangeSetService::class)->validateOperations([[
            'type' => 'create_base_item',
            'key' => 'bad_item',
            'data' => [
                'name' => 'Niepoprawny item',
                'category' => 'quests',
                'rarity' => 'common',
                'price' => 0,
                'currency' => 'unset',
                'src' => 'unsafe/manual-path.png',
                'image_data_uri' => $this->itemImageDataUri(),
            ],
        ]]);

        $this->assertFalse($validation['valid']);
        $this->assertStringContainsString('nieobsługiwane pola BaseItemu: src', implode(' ', $validation['errors']));
    }

    public function test_presented_change_set_redacts_embedded_item_image(): void
    {
        $changeSet = new \App\Models\AiChangeSet([
            'operations' => [[
                'type' => 'create_base_item',
                'key' => 'quest_token',
                'data' => [
                    'name' => 'Żeton zadania',
                    'image_data_uri' => $this->itemImageDataUri(),
                ],
            ]],
        ]);

        $presented = app(AiChangeSetService::class)->present($changeSet);

        $this->assertStringStartsWith('[image data omitted;', $presented['operations'][0]['data']['image_data_uri']);
        $this->assertStringNotContainsString('base64,', $presented['operations'][0]['data']['image_data_uri']);
    }

    public function test_quest_rejects_invented_kill_fields_instead_of_ignoring_them(): void
    {
        $validation = app(AiChangeSetService::class)->validateOperations([[
            'type' => 'create_quest',
            'key' => 'broken_kill_quest',
            'data' => [
                'name' => 'Błędny quest zabójstw',
                'steps' => [[
                    'key' => 'kill_mobs',
                    'name' => 'Zabij przeciwników',
                    'description' => 'Zabij dziesięciu przeciwników.',
                    'kill_targets' => [['base_npc_id' => 1189, 'quantity' => 10]],
                    'on_complete_step_key' => 'return_to_npc',
                ], [
                    'key' => 'return_to_npc',
                    'name' => 'Wróć do zleceniodawcy',
                    'description' => 'Odbierz nagrodę.',
                ]],
            ],
        ]]);

        $this->assertFalse($validation['valid']);
        $this->assertStringContainsString('kill_targets', implode(' ', $validation['errors']));
        $this->assertStringContainsString('on_complete_step_key', implode(' ', $validation['errors']));
    }

    public function test_quest_commit_persists_reads_patches_and_reverts_real_mob_progress(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $monk = BaseNpc::query()->create([
                'name' => 'Mnich testowy MCP',
                'src' => 'test/monk.gif',
                'lvl' => 20,
                'category' => 'MOB',
                'profession' => 'w',
            ]);
            $leader = BaseNpc::query()->create([
                'name' => 'Przywódca testowy MCP',
                'src' => 'test/leader.gif',
                'lvl' => 25,
                'category' => 'MOB',
                'profession' => 'w',
            ]);
            $service = app(AiChangeSetService::class);
            $createChangeSet = $service->draft($user, 'test', 'Quest zabójstw MCP', null, [[
                'type' => 'create_quest',
                'key' => 'monk_hunt',
                'data' => [
                    'name' => 'Polowanie testowe MCP',
                    'steps' => [[
                        'key' => 'accept',
                        'name' => 'Przyjmij zadanie',
                        'description' => 'Porozmawiaj ze zleceniodawcą.',
                        'auto_advance_next_day' => true,
                        'auto_advance_to_step_key' => 'kill',
                    ], [
                        'key' => 'kill',
                        'name' => 'Pokonaj przeciwników',
                        'description' => 'Pokonaj mnichów i ich przywódcę.',
                        'auto_progress' => [
                            'type' => 'mobs',
                            'mobs' => [
                                ['type' => 'base_npc', 'base_npc_id' => $monk->id, 'quantity' => 10],
                                ['type' => 'base_npc', 'base_npc_id' => $leader->id, 'quantity' => 1],
                            ],
                        ],
                    ], [
                        'key' => 'return',
                        'name' => 'Wróć do zleceniodawcy',
                        'description' => 'Odbierz nagrodę.',
                    ]],
                ],
            ]]);

            $created = $service->apply($user, $createChangeSet->id, 1);
            $questId = $created->result['references']['quests']['monk_hunt'];
            $acceptStepId = $created->result['references']['steps']['monk_hunt:accept'];
            $killStepId = $created->result['references']['steps']['monk_hunt:kill'];
            $autoProgress = QuestStepAutoProgress::query()->where('quest_step_id', $killStepId)->firstOrFail();

            $this->assertSame('mobs', $autoProgress->type);
            $this->assertEqualsCanonicalizing([
                ['base_npc_id' => $monk->id, 'quantity' => 10],
                ['base_npc_id' => $leader->id, 'quantity' => 1],
            ], QuestStepAutoProgressMob::query()
                ->where('quest_step_auto_progress_id', $autoProgress->id)
                ->get(['base_npc_id', 'quantity'])
                ->map(fn (QuestStepAutoProgressMob $target): array => [
                    'base_npc_id' => $target->base_npc_id,
                    'quantity' => $target->quantity,
                ])->all());

            $readBack = app(GameContentSearchService::class)->quest('test', $questId);
            $killStep = collect($readBack['quest']['steps'])->firstWhere('id', $killStepId);
            $acceptStep = collect($readBack['quest']['steps'])->firstWhere('id', $acceptStepId);
            $this->assertSame('mobs', $killStep['auto_progress']['type']);
            $this->assertSame(10, $killStep['auto_progress']['mobs'][0]['quantity']);
            $this->assertTrue($acceptStep['auto_advance_next_day']);
            $this->assertSame($killStepId, $acceptStep['auto_advance_to_step_id']);
            $this->assertTrue($readBack['engine_behavior']['description_is_not_logic']);

            $patchChangeSet = $service->draft($user, 'test', 'Popraw ilość mnichów MCP', null, [[
                'type' => 'patch_quest',
                'quest_id' => $questId,
                'data' => [
                    'steps' => [[
                        'step_id' => $killStepId,
                        'auto_progress' => [
                            'type' => 'mobs',
                            'mobs' => [
                                ['type' => 'base_npc', 'base_npc_id' => $monk->id, 'quantity' => 15],
                                ['type' => 'base_npc', 'base_npc_id' => $leader->id, 'quantity' => 1],
                            ],
                        ],
                    ]],
                ],
            ]]);
            $service->apply($user, $patchChangeSet->id, 1);

            $patched = app(GameContentSearchService::class)->quest('test', $questId);
            $patchedKillStep = collect($patched['quest']['steps'])->firstWhere('id', $killStepId);
            $this->assertSame(15, $patchedKillStep['auto_progress']['mobs'][0]['quantity']);

            $service->revert($user, $patchChangeSet->id);
            $reverted = app(GameContentSearchService::class)->quest('test', $questId);
            $revertedKillStep = collect($reverted['quest']['steps'])->firstWhere('id', $killStepId);
            $this->assertSame(10, $revertedKillStep['auto_progress']['mobs'][0]['quantity']);

            $service->revert($user, $createChangeSet->id);
            $this->assertNull(Quest::query()->find($questId));
        } finally {
            app(McpWorldService::class)->use('test');
            Quest::query()->where('name', 'Polowanie testowe MCP')->delete();
            BaseNpc::query()->whereIn('name', ['Mnich testowy MCP', 'Przywódca testowy MCP'])->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_mcp_clones_an_item_with_an_uploaded_outfit_and_preserves_its_icon(): void
    {
        $disk = Storage::fake('s3');
        $disk->makeDirectory('img/outfits/retro');
        WorldTemplate::query()->where('slug', 'test')->update(['connection_name' => config('database.default')]);
        app(McpWorldService::class)->use('test');
        Schema::create('base_items', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
            $table->softDeletes();
            $table->string('name');
            $table->string('src');
            $table->text('stats');
            $table->integer('cl');
            $table->integer('pr');
            $table->boolean('edited_manually');
            $table->json('attributes');
            $table->string('rarity');
            $table->string('category');
            $table->integer('price');
            $table->string('currency');
        });
        foreach ([Quest::class, Dialog::class, Npc::class, ShopItem::class, BaseNpcLoot::class, Door::class, GameMap::class, BaseNpc::class] as $model) {
            Schema::create((new $model)->getTable(), fn (Blueprint $table) => $table->id());
        }

        $source = BaseItem::query()->create([
            'name' => 'Szablon stroju MCP',
            'src' => 'items/test/source.png',
            'stats' => '',
            'cl' => 0,
            'pr' => 0,
            'edited_manually' => true,
            'attributes' => ['teleportTo' => [1, 2, 3], 'quantity' => 10, 'maxQuantity' => 20, 'cooldownTime' => [7]],
            'rarity' => 'common',
            'category' => 'consumable',
            'price' => 100,
            'currency' => 'gold',
        ]);

        try {
            $this->actingAs($user = User::factory()->create());
            $service = app(AiChangeSetService::class);
            $outfit = [
                'image_data_uri' => $this->imageDataUri(128, 192),
                'filename' => 'Lis.png',
                'directory' => 'retro',
                'new_directory' => 'stroje',
            ];
            $operation = [
                'type' => 'clone_base_item',
                'key' => 'fox',
                'source_base_item_id' => $source->id,
                'data' => ['name' => 'Strój lisa MCP', 'outfit' => $outfit],
            ];

            $directories = app(ListOutfitDirectoriesTool::class)->handle(new Request)->getStructuredContent();
            $this->assertSame(['retro'], $directories['directories']);
            $response = app(DraftChangeSetTool::class)->handle(new Request([
                'world' => 'test',
                'title' => 'Strój MCP',
                'operations' => [$operation],
            ]))->getStructuredContent();
            $this->assertTrue($response['ok'], json_encode($response));
            $draft = $response['change_set'];
            $this->assertSame([], $disk->allFiles());
            $this->assertFalse($disk->directoryExists('img/outfits/retro/stroje'));
            $preview = $draft['operations'][0]['data']['outfit'];
            $this->assertSame(2, $preview['cooldown_minutes']);
            $this->assertNull($preview['uses']);
            $this->assertStringStartsWith('[image data omitted;', $preview['image_data_uri']);

            $response = app(ApplyChangeSetTool::class)->handle(new Request([
                'change_set_id' => $draft['id'],
                'expected_revision' => $draft['revision'],
            ]))->getStructuredContent();
            $this->assertTrue($response['ok'], json_encode($response));
            $clone = BaseItem::query()->findOrFail($response['change_set']['result']['created']['base_items'][0]);
            $src = $clone->attributes['useOutfit']['src'];
            $this->assertSame($source->src, $clone->src);
            $this->assertSame(['useOutfit' => ['src' => $src, 'time' => 0], 'cooldownTime' => [2]], $clone->attributes);
            $this->assertStringStartsWith('retro/stroje/', $src);
            $disk->assertExists('img/outfits/'.$src);
            $this->assertSame(10, $source->fresh()->attributes['quantity']);

            $activities = Activity::query()->inLog('outfits')->orderBy('id')->get();
            $this->assertSame(['outfit-directory-created', 'outfit-uploaded'], $activities->pluck('event')->all());
            $this->assertSame('img/outfits/'.$src, $activities[1]->getExtraProperty('path'));
            $this->assertSame('mcp', $activities[1]->getExtraProperty('source'));
            $this->assertSame('test', $activities[1]->world);
            $this->assertEquals($user->id, $activities[1]->causer_id);

            $operation['data']['outfit'] += ['duration_minutes' => 15, 'cooldown_minutes' => 0, 'uses' => 3];
            $draft = $service->draft($user, 'test', 'Strój z limitem', null, [$operation]);
            $applied = $service->apply($user, $draft->id, $draft->revision);
            $limited = BaseItem::query()->findOrFail($applied->result['created']['base_items'][0]);
            $this->assertSame(3, $limited->attributes['quantity']);
            $this->assertSame(15, $limited->attributes['useOutfit']['time']);
            $this->assertArrayNotHasKey('cooldownTime', $limited->attributes);
            $this->assertSame(1, Activity::query()->inLog('outfits')->where('event', 'outfit-directory-created')->count());

        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_mcp_outfit_decoding_enforces_the_five_megabyte_limit(): void
    {
        $service = app(OutfitAssetService::class);
        $image = base64_decode(explode(',', $this->imageDataUri(128, 192), 2)[1]);
        $limit = 5 * 1024 * 1024;
        $dataUri = fn (int $size): string => 'data:image/png;base64,'.base64_encode(str_pad($image, $size, "\0"));

        $this->assertSame($limit, strlen($service->decode($dataUri($limit))));
        $this->expectException(ValidationException::class);
        $service->decode($dataUri($limit + 1));
    }

    public function test_item_commit_can_create_assign_and_revert_everything(): void
    {
        Storage::fake('s3');
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $baseNpc = BaseNpc::query()->create([
                'name' => 'NPC testowy MCP',
                'src' => 'test/mcp.gif',
                'lvl' => 1,
                'category' => 'NPC',
                'profession' => 'w',
            ]);
            $shop = Shop::query()->create(['name' => 'Sklep testowy MCP']);
            $sourceItem = BaseItem::query()->create([
                'name' => 'Miecz źródłowy MCP',
                'src' => 'items/test/source.png',
                'stats' => '',
                'cl' => 0,
                'pr' => 0,
                'edited_manually' => true,
                'attributes' => ['physicalDamage' => 100, 'obsoleteBonus' => 1],
                'rarity' => 'common',
                'category' => 'oneHanded',
                'price' => 100,
                'currency' => 'gold',
            ]);
            $service = app(AiChangeSetService::class);
            $changeSet = $service->draft($user, 'test', 'Nowy przedmiot testowy', null, [
                [
                    'type' => 'clone_base_item',
                    'key' => 'improved_sword',
                    'source_base_item_id' => $sourceItem->id,
                    'data' => [
                        'name' => 'Lepszy miecz MCP',
                        'rarity' => 'unique',
                        'attribute_points' => [],
                        'manual_attribute_points' => [],
                        'attributes_patch' => ['physicalDamage' => 120],
                        'remove_attributes' => ['obsoleteBonus'],
                    ],
                ],
                [
                    'type' => 'update_base_item',
                    'item_id' => $sourceItem->id,
                    'data' => [
                        'attribute_points' => [],
                        'manual_attribute_points' => [],
                        'attributes_patch' => ['physicalDamage' => 110],
                    ],
                ],
                [
                    'type' => 'create_base_item',
                    'key' => 'quest_token',
                    'data' => [
                        'name' => 'Żeton zadania MCP',
                        'category' => 'quests',
                        'rarity' => 'common',
                        'price' => 0,
                        'currency' => 'unset',
                        'attributes' => ['description' => 'Nagroda z testowego zadania'],
                        'attribute_points' => [],
                        'manual_attribute_points' => [],
                        'image_data_uri' => $this->itemImageDataUri(),
                    ],
                ],
                [
                    'type' => 'attach_item_to_shop',
                    'shop_id' => $shop->id,
                    'item_key' => 'quest_token',
                    'row' => 9,
                    'column' => 7,
                ],
                [
                    'type' => 'attach_item_to_base_npc_loot',
                    'base_npc_id' => $baseNpc->id,
                    'item_key' => 'quest_token',
                ],
                [
                    'type' => 'create_quest',
                    'key' => 'item_quest',
                    'data' => [
                        'name' => 'Test itemu MCP',
                        'steps' => [[
                            'key' => 'start',
                            'name' => 'Odbierz przedmiot',
                            'description' => 'Odbierz nowy przedmiot.',
                        ]],
                    ],
                ],
                [
                    'type' => 'create_dialog',
                    'key' => 'item_dialog',
                    'data' => [
                        'name' => 'Nagroda itemowa MCP',
                        'nodes' => [[
                            'key' => 'reward',
                            'content' => 'Oto twoja nagroda.',
                            'additional_actions' => [
                                'addItems' => ['value' => ['@item:quest_token'], 'bindings' => ['permanentlyBounded']],
                            ],
                            'options' => [[
                                'key' => 'finish',
                                'label' => 'Dziękuję.',
                            ]],
                        ]],
                    ],
                ],
            ]);

            $applied = $service->apply($user, $changeSet->id, 1);
            $itemId = $applied->result['references']['items']['quest_token'];
            $clonedItemId = $applied->result['references']['items']['improved_sword'];
            $dialogId = $applied->result['references']['dialogs']['item_dialog'];
            $questId = $applied->result['references']['quests']['item_quest'];

            $item = BaseItem::query()->findOrFail($itemId);
            $clonedItem = BaseItem::query()->findOrFail($clonedItemId);
            foreach ([$item, $clonedItem, $sourceItem->fresh()] as $savedItem) {
                $this->assertSame('{}', $savedItem->getRawOriginal('attribute_points'));
                $this->assertSame('{}', $savedItem->getRawOriginal('manual_attribute_points'));
            }
            Storage::disk('s3')->assertExists('img/'.$item->src);
            $this->assertSame('items/test/source.png', $clonedItem->src);
            $this->assertSame(120, $clonedItem->attributes['physicalDamage']);
            $this->assertArrayNotHasKey('obsoleteBonus', $clonedItem->attributes);
            $this->assertSame(110, BaseItem::query()->findOrFail($sourceItem->id)->attributes['physicalDamage']);
            $this->assertTrue(ShopItem::query()->where(['shop_id' => $shop->id, 'item_id' => $itemId, 'position' => 79])->exists());
            $this->assertTrue(BaseNpcLoot::query()->where(['base_npc_id' => $baseNpc->id, 'base_item_id' => $itemId])->exists());
            $rewardNode = Dialog::query()->findOrFail($dialogId)->nodes()->firstOrFail();
            $this->assertSame([$itemId], $rewardNode->additional_actions['addItems']['value']);
            $this->assertSame(['permanentlyBounded'], $rewardNode->additional_actions['addItems']['bindings']);

            $rewardOption = $rewardNode->options()->firstOrFail();
            $patch = fn (array $bindings): array => [[
                'type' => 'patch_dialog',
                'dialog_id' => $dialogId,
                'data' => ['nodes' => [[
                    'id' => $rewardNode->id,
                    'options' => [[
                        'id' => $rewardOption->id,
                        'additional_actions' => [
                            'addItems' => ['value' => [$itemId], 'bindings' => $bindings],
                        ],
                    ]],
                ]]],
            ]];
            $this->assertFalse($service->validateOperations($patch(['unknown']))['valid']);
            $this->assertTrue($service->validateOperations($patch(['boundToOwner']))['valid']);

            $itemDetails = app(GameContentSearchService::class)->baseItem('test', $itemId);
            $shopInventory = app(GameContentSearchService::class)->shopInventory('test', $shop->id);
            $this->assertSame('Żeton zadania MCP', $itemDetails['item']['name']);
            $this->assertSame(79, $shopInventory['shop']['items'][0]['position']);
            $this->assertNotContains(79, $shopInventory['shop']['free_positions']);

            $reverted = $service->revert($user, $changeSet->id);

            $this->assertSame('reverted', $reverted->status);
            $this->assertNull(BaseItem::withTrashed()->find($itemId));
            $this->assertNull(BaseItem::withTrashed()->find($clonedItemId));
            $this->assertSame(['physicalDamage' => 100, 'obsoleteBonus' => 1], BaseItem::query()->findOrFail($sourceItem->id)->attributes);
            $this->assertNull(Dialog::query()->find($dialogId));
            $this->assertNull(Quest::query()->find($questId));
            $this->assertFalse(ShopItem::query()->where('item_id', $itemId)->exists());
            $this->assertFalse(BaseNpcLoot::query()->where('base_item_id', $itemId)->exists());
        } finally {
            app(McpWorldService::class)->use('test');
            ShopItem::query()->whereIn('shop_id', Shop::query()->where('name', 'Sklep testowy MCP')->pluck('id'))->delete();
            BaseNpcLoot::query()->whereIn('base_npc_id', BaseNpc::query()->where('name', 'NPC testowy MCP')->pluck('id'))->delete();
            Dialog::query()->where('name', 'Nagroda itemowa MCP')->delete();
            Quest::query()->where('name', 'Test itemu MCP')->delete();
            BaseItem::withTrashed()->where('name', 'Żeton zadania MCP')->forceDelete();
            BaseItem::withTrashed()->whereIn('name', ['Miecz źródłowy MCP', 'Lepszy miecz MCP'])->forceDelete();
            Shop::query()->where('name', 'Sklep testowy MCP')->delete();
            BaseNpc::query()->where('name', 'NPC testowy MCP')->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_retro_engine_proxy_fails_closed_without_server_side_token(): void
    {
        config()->set('services.virtigia_retro_engine.token', null);
        Http::preventStrayRequests();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('nie ma skonfigurowanych poświadczeń');

        app(RetroEngineAnalysisService::class)->npc(1);
    }

    public function test_retro_build_tool_exposes_availability_filters(): void
    {
        $schema = app(GetRetroBuildOptionsTool::class)->toArray()['inputSchema']['properties'];

        $this->assertArrayHasKey('max_rarity', $schema);
        $this->assertArrayHasKey('obtainable_only', $schema);
        $this->assertArrayHasKey('allowed_sources', $schema);
        $this->assertArrayHasKey('exclude_event_sources', $schema);
        $this->assertArrayHasKey('exclude_admin_shops', $schema);
    }

    public function test_dialog_capabilities_explain_advanced_editor_and_client_behaviour(): void
    {
        $capabilities = app(GameContentSearchService::class)->dialogCapabilities('test');

        $this->assertSame('option.rules decide whether the answer is available to the player.', $capabilities['graph_model']['option_rules']);
        $this->assertSame('edge.rules independently decide whether that particular outgoing branch may be followed. One option may lead to several targets with different edge rules.', $capabilities['graph_model']['edge_rules']);
        $this->assertSame('current character name', $capabilities['text_runtime']['placeholders']['#nick']);
        $this->assertStringContainsString('the engine replaces this', $capabilities['text_runtime']['placeholders']['[[counter:ID]]']);
        $this->assertSame('source-success', array_key_first($capabilities['node_types']['minigame']['outputs']));
        $this->assertSame(['w', 'p', 'm', 'b', 't', 'h'], $capabilities['node_types']['profession']['option_label_values']);
        $this->assertSame('npc', $capabilities['camera_focus']['npc']['type']);
        $this->assertSame('parallel array of quantities, each 1-1000', $capabilities['rules']['items']['value2']);
        $this->assertSame('existing DialogCounter ID', $capabilities['rules']['dialogCounter']['value']);
        $this->assertSame('optional signed 32-bit integer amount to add; defaults to 1; negative values subtract', $capabilities['additional_actions']['actions']['addDialogCounter']['value2']);
        $this->assertSame('start combat with the interacted NPC', $capabilities['option_additional_action']['values']['BATTLE']);
        $this->assertContains('directed map transitions with coordinates, level ranges and required BaseItems', $capabilities['supported_authoring']);
        $this->assertContains('dialog counters and seasonal-event creation', $capabilities['not_exposed_for_ai_writes']);
    }

    public function test_mcp_requires_exact_unique_profession_codes_for_dialog_creation_and_patching(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $codes = ['w', 'p', 'm', 'b', 't', 'h'];
            $options = array_map(fn (string $code): array => ['key' => $code, 'label' => $code], $codes);
            $create = [
                'type' => 'create_dialog',
                'key' => 'dialog',
                'data' => ['name' => 'Nagrody', 'nodes' => [['type' => 'profession', 'key' => 'route', 'options' => $options]]],
            ];
            $service = app(AiChangeSetService::class);
            $this->assertTrue($service->validateOperations([$create])['valid']);

            $dialog = Dialog::query()->create(['name' => 'Nagrody']);
            $node = $dialog->nodes()->create(['type' => 'profession', 'position' => ['x' => 0, 'y' => 0]]);
            foreach ($codes as $index => $code) {
                $node->options()->create(['label' => $code, 'order' => $index]);
            }
            $hunterId = $node->options()->where('label', 'h')->value('id');
            $patch = [
                'type' => 'patch_dialog',
                'dialog_id' => $dialog->id,
                'data' => ['nodes' => [['id' => $node->id, 'options' => [['id' => $hunterId, 'label' => 'h']]]]],
            ];
            $this->assertTrue($service->validateOperations([$patch])['valid']);

            foreach (['Łowca', 'h - Łowca', 'H', 't'] as $invalidLabel) {
                $create['data']['nodes'][0]['options'][5]['label'] = $invalidLabel;
                $patch['data']['nodes'][0]['options'][0]['label'] = $invalidLabel;
                foreach ([$create, $patch] as $operation) {
                    $validation = $service->validateOperations([$operation]);
                    $this->assertFalse($validation['valid']);
                    $this->assertStringContainsString('dokładną etykietą: w, p, m, b, t, h', implode(' ', $validation['errors']));
                }
            }

            $this->assertFalse($service->validateOperations([[
                'type' => 'patch_dialog',
                'dialog_id' => $dialog->id,
                'data' => ['delete_option_ids' => [$hunterId]],
            ]])['valid']);
        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_dialog_counter_references_are_validated_for_graph_creation_and_patching(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $counter = DialogCounter::query()->create(['name' => 'Wynik rozmowy', 'scope' => 'character']);
            $dialog = Dialog::query()->create(['name' => 'Rozmowa o wyniku']);
            $node = $dialog->nodes()->create([
                'type' => 'special',
                'position' => ['x' => 0, 'y' => 0],
                'content' => 'Dotychczasowa treść.',
            ]);
            $service = app(AiChangeSetService::class);

            foreach ([
                'Wynik: [[counter:'.$counter->id.']].' => true,
                'Wynik: [[counter:999999999]].' => false,
                'Wynik: [[counter:abc]].' => false,
            ] as $content => $expectedValid) {
                $createValidation = $service->validateOperations([[
                    'type' => 'create_dialog',
                    'key' => 'counter_dialog',
                    'data' => [
                        'name' => 'Rozmowa o wyniku',
                        'nodes' => [['key' => 'speech', 'content' => $content]],
                    ],
                ]]);
                $patchValidation = $service->validateOperations([[
                    'type' => 'patch_dialog',
                    'dialog_id' => $dialog->id,
                    'data' => ['nodes' => [['id' => $node->id, 'content' => $content]]],
                ]]);

                $this->assertSame($expectedValid, $createValidation['valid'], implode('; ', $createValidation['errors']));
                $this->assertSame($expectedValid, $patchValidation['valid'], implode('; ', $patchValidation['errors']));
            }
        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_dialog_patch_validates_effects_and_preserves_them_when_changing_camera_focus(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $dialog = Dialog::query()->create(['name' => 'Scena trzęsienia']);
            $effects = ['shake' => ['durationMs' => 800, 'intensity' => 10]];
            $node = $dialog->nodes()->create([
                'type' => 'special',
                'position' => ['x' => 0, 'y' => 0],
                'content' => 'Ziemia drży.',
                'action_data' => ['effects' => $effects],
            ]);
            $service = app(AiChangeSetService::class);

            $badPatch = $service->validateOperations([[
                'type' => 'patch_dialog',
                'dialog_id' => $dialog->id,
                'data' => ['nodes' => [[
                    'id' => $node->id,
                    'action_data' => ['effects' => ['shake' => ['durationMs' => 800, 'intensity' => 100]]],
                ]]],
            ]]);
            $this->assertFalse($badPatch['valid']);

            $focus = ['type' => 'coordinates', 'x' => 3, 'y' => 4];
            $changeSet = $service->draft($user, 'test', 'Przesunięcie kamery', null, [[
                'type' => 'patch_dialog',
                'dialog_id' => $dialog->id,
                'data' => ['nodes' => [[
                    'id' => $node->id,
                    'action_data' => ['focus' => $focus],
                ]]],
            ]]);
            $service->apply($user, $changeSet->id, 1);

            $this->assertSame($effects, $node->refresh()->action_data['effects']);
            $this->assertSame($focus, $node->action_data['focus']);
        } finally {
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_hotel_room_replacement_preserves_retained_ids_and_is_guarded_and_reversible(): void
    {
        app(McpWorldService::class)->use('test');
        $map = $this->createMap('Hotel replacement MCP', 32, 32);
        $hotel = Hotel::query()->create(['name' => 'Hotel replacement MCP', 'currency' => 'gold', 'period' => 'month']);
        $foreign = Hotel::query()->create(['name' => 'Other hotel replacement MCP', 'currency' => 'gold', 'period' => 'month']);
        $item = BaseItem::query()->create(['name' => 'Hotel replacement key MCP', 'src' => 'items/test/key.png', 'stats' => '', 'cl' => 0, 'pr' => 0, 'edited_manually' => true, 'attributes' => [], 'rarity' => 'common', 'category' => 'keys', 'price' => 0, 'currency' => 'unset']);
        $doors = collect(range(0, 35))->map(fn (int $i) => Door::query()->create(['map_id' => $map->id, 'x' => $i % 32, 'y' => intdiv($i, 32), 'go_map_id' => $map->id, 'go_x' => 1, 'go_y' => 1]));
        $old = $doors->take(2)->map(fn (Door $door) => HotelRoom::query()->create(['hotel_id' => $hotel->id, 'door_id' => $door->id, 'base_item_id' => $item->id, 'price' => 100]));
        $foreignRoom = HotelRoom::query()->create(['hotel_id' => $foreign->id, 'door_id' => $doors->last()->id, 'base_item_id' => $item->id, 'price' => 100]);
        try {
            $user = User::factory()->create();
            $service = app(AiChangeSetService::class);
            $definitions = $doors->slice(2, 33)->prepend($doors->first())->map(fn (Door $door): array => ['transition_id' => $door->id, 'item_id' => $item->id, 'price' => 200])->values()->all();
            $operation = ['type' => 'replace_hotel_rooms', 'hotel_id' => $hotel->id, 'data' => ['expected_room_ids' => $old->pluck('id')->all(), 'rooms' => $definitions]];
            $draft = $service->draft($user, 'test', 'Replace hotel rooms', null, [$operation]);
            $this->assertSame(2, $hotel->rooms()->count());
            $applied = $service->apply($user, $draft->id, 1);
            $this->assertSame(34, $hotel->rooms()->count());
            $this->assertSame(200, (int) $old->first()->fresh()->price);
            $this->assertNull($old->last()->fresh());
            $this->assertSame('gold', $hotel->fresh()->currency->value);
            $this->assertSame('month', $hotel->fresh()->period->value);
            $this->assertSame(1, $foreign->rooms()->count());
            $service->revert($user, $applied->id);
            $this->assertSame($old->pluck('id')->all(), $hotel->rooms()->orderBy('id')->pluck('id')->all());
            $this->assertSame(100, (int) $old->first()->fresh()->price);

            $duplicate = $operation;
            $duplicate['data']['rooms'][] = $definitions[0];
            $this->assertFalse($service->validateOperations([$duplicate])['valid']);
            $foreignDoor = $operation;
            $foreignDoor['data']['rooms'] = [['transition_id' => $foreignRoom->door_id, 'item_id' => $item->id, 'price' => 1]];
            $this->assertFalse($service->validateOperations([$foreignDoor])['valid']);
            $duplicateIds = $operation;
            $duplicateIds['data']['expected_room_ids'][] = $old->first()->id;
            $this->assertFalse($service->validateOperations([$duplicateIds])['valid']);
            $staleIds = $operation;
            $staleIds['data']['expected_room_ids'] = [];
            $this->assertFalse($service->validateOperations([$staleIds])['valid']);
            $missingHotel = $operation;
            $missingHotel['hotel_id'] = 99999999;
            $this->assertFalse($service->validateOperations([$missingHotel])['valid']);

            $stale = $service->draft($user, 'test', 'Stale hotel rooms', null, [$operation]);
            $old->first()->update(['price' => 101]);
            try {
                $service->apply($user, $stale->id, 1);
                $this->fail('Concurrent price edits must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('zmieniła', implode(' ', $exception->validator->errors()->all()));
            }
            $this->assertSame(101, (int) $old->first()->fresh()->price);
            $old->first()->update(['price' => 100]);
            $clear = $operation;
            $clear['data']['rooms'] = [];
            $clearDraft = $service->draft($user, 'test', 'Clear hotel rooms', null, [$clear]);
            $service->apply($user, $clearDraft->id, 1);
            $this->assertSame(0, $hotel->rooms()->count());
            $service->revert($user, $clearDraft->id);
            $this->assertSame($old->pluck('id')->all(), $hotel->rooms()->orderBy('id')->pluck('id')->all());

            $guard = $service->draft($user, 'test', 'Guard hotel rollback', null, [$operation]);
            $service->apply($user, $guard->id, 1);
            $old->first()->update(['price' => 999]);
            try {
                $service->revert($user, $guard->id);
                $this->fail('Later edits must block rollback.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('później edytowana', implode(' ', $exception->validator->errors()->all()));
            }
            $this->assertSame(999, (int) $old->first()->fresh()->price);
        } finally {
            HotelRoom::query()->whereIn('hotel_id', [$hotel->id, $foreign->id])->delete();
            $hotel->delete();
            $foreign->delete();
            Door::query()->where('map_id', $map->id)->delete();
            $item->forceDelete();
            $map->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_npc_location_removal_is_guarded_preserves_other_occurrences_and_can_be_reverted(): void
    {
        app(McpWorldService::class)->use('test');
        $map = $this->createMap('NPC removal MCP', 16, 16);
        $baseNpc = BaseNpc::query()->create(['name' => 'NPC removal MCP', 'src' => 'test/mcp.gif', 'lvl' => 1, 'category' => 'NPC', 'profession' => 'w']);
        $npc = Npc::query()->create(['base_npc_id' => $baseNpc->id, 'enabled' => false, 'auto_start_dialog_range' => 4]);
        $location = $npc->locations()->create(['map_id' => $map->id, 'x' => 9, 'y' => 9]);
        $other = $npc->locations()->create(['map_id' => $map->id, 'x' => 3, 'y' => 3]);
        try {
            $user = User::factory()->create();
            $service = app(AiChangeSetService::class);
            $remove = ['type' => 'remove_npc_location', 'npc_id' => $npc->id, 'data' => ['location_id' => $location->id, 'expected_map_id' => $map->id, 'expected_x' => 9, 'expected_y' => 9]];
            foreach ([['location_id' => $other->id], ['expected_x' => 8], ['expected_map_id' => 99999999], ['x' => 4], ['unrecognized' => 1]] as $invalid) {
                $operation = $remove;
                $operation['data'] = array_replace($remove['data'], $invalid);
                $this->assertFalse($service->validateOperations([$operation])['valid']);
            }
            $wrongOwner = $remove;
            $wrongOwner['npc_id'] = 99999999;
            $this->assertFalse($service->validateOperations([$wrongOwner])['valid']);
            $missingGuard = $remove;
            unset($missingGuard['data']['expected_x']);
            $this->assertFalse($service->validateOperations([$missingGuard])['valid']);
            $this->assertFalse($service->validateOperations([$remove, $remove])['valid']);
            $move = $remove;
            $move['type'] = 'move_npc_location';
            $move['data'] += ['map_id' => $map->id, 'x' => 4, 'y' => 4];
            $this->assertFalse($service->validateOperations([$move, $remove])['valid']);

            $draft = $service->draft($user, 'test', 'Remove one occurrence', null, [$remove]);
            $this->assertNotNull($location->fresh());
            $service->apply($user, $draft->id, 1);
            $this->assertNull($location->fresh());
            $this->assertSame(3, (int) $other->fresh()->x);
            $this->assertFalse($npc->fresh()->enabled);
            $this->assertSame(4, $npc->fresh()->auto_start_dialog_range);
            $this->assertNotNull($baseNpc->fresh());
            $service->revert($user, $draft->id);
            $this->assertSame(9, (int) $location->fresh()->x);
            $this->assertCount(2, $npc->fresh()->locations);

            $stale = $service->draft($user, 'test', 'Stale removal', null, [$remove]);
            $location->update(['x' => 8]);
            try {
                $service->apply($user, $stale->id, 1);
                $this->fail('Stale removal must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('zmieniła', implode(' ', $exception->validator->errors()->all()));
            }
            $this->assertSame(8, (int) $location->fresh()->x);
            $location->update(['x' => 9]);
            $guarded = $service->draft($user, 'test', 'Guarded removal revert', null, [$remove]);
            $service->apply($user, $guarded->id, 1);
            $other->update(['x' => 4]);
            try {
                $service->revert($user, $guarded->id);
                $this->fail('Revert must preserve later edits.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('później edytowana', implode(' ', $exception->validator->errors()->all()));
            }
            $this->assertNull($location->fresh());
            $this->assertSame(4, (int) $other->fresh()->x);
            $removeLast = ['type' => 'remove_npc_location', 'npc_id' => $npc->id, 'data' => ['location_id' => $other->id, 'expected_map_id' => $map->id, 'expected_x' => 4, 'expected_y' => 3]];
            $last = $service->draft($user, 'test', 'Remove last occurrence', null, [$removeLast]);
            $service->apply($user, $last->id, 1);
            $this->assertCount(0, $npc->fresh()->locations);
            $service->revert($user, $last->id);
            $this->assertSame(4, (int) $other->fresh()->x);
        } finally {
            $npc->locations()->delete();
            $npc->delete();
            $baseNpc->delete();
            $map->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_npc_location_move_supports_guarded_atomic_door_swap_and_revert(): void
    {
        app(McpWorldService::class)->use('test');
        $map = $this->createMap('NPC move MCP', 16, 16);
        $map->update(['col' => str_repeat('0', 256)]);
        $baseNpc = BaseNpc::query()->create(['name' => 'NPC move MCP', 'src' => 'test/mcp.gif', 'lvl' => 1, 'category' => 'NPC', 'profession' => 'w']);
        $npc = Npc::query()->create(['base_npc_id' => $baseNpc->id, 'enabled' => true]);
        $location = $npc->locations()->create(['map_id' => $map->id, 'x' => 11, 'y' => 8]);
        $other = $npc->locations()->create(['map_id' => $map->id, 'x' => 3, 'y' => 3]);
        $door = Door::query()->create(['map_id' => $map->id, 'x' => 11, 'y' => 9, 'go_map_id' => $map->id, 'go_x' => 2, 'go_y' => 9, 'min_lvl' => 3, 'max_lvl' => 20]);
        $return = Door::query()->create(['map_id' => $map->id, 'x' => 2, 'y' => 9, 'go_map_id' => $map->id, 'go_x' => 11, 'go_y' => 9]);
        try {
            $user = User::factory()->create();
            $service = app(AiChangeSetService::class);
            $move = ['type' => 'move_npc_location', 'npc_id' => $npc->id, 'data' => ['location_id' => $location->id, 'expected_map_id' => $map->id, 'expected_x' => 11, 'expected_y' => 8, 'map_id' => $map->id, 'x' => 11, 'y' => 9]];
            $this->assertFalse($service->validateOperations([$move])['valid']);
            $swap = [$move, ['type' => 'update_map_transition', 'transition_id' => $door->id, 'data' => ['source_y' => 8]], ['type' => 'update_map_transition', 'transition_id' => $return->id, 'data' => ['destination_y' => 8]]];
            $this->assertTrue($service->validateOperations(array_reverse($swap))['valid']);
            $draft = $service->draft($user, 'test', 'Atomic NPC and door swap', null, $swap);
            $this->assertSame(8, (int) $location->fresh()->y);
            $service->apply($user, $draft->id, 1);
            $this->assertSame(9, (int) $location->fresh()->y);
            $this->assertSame(8, (int) $door->fresh()->y);
            $this->assertSame(8, (int) $return->fresh()->go_y);
            $this->assertSame(3, (int) $door->fresh()->min_lvl);
            $this->assertSame(20, (int) $door->fresh()->max_lvl);
            $this->assertSame(3, (int) $other->fresh()->x);
            $this->assertSame(3, (int) $other->fresh()->y);
            $this->assertCount(2, $npc->fresh()->locations);
            $service->revert($user, $draft->id);
            $this->assertSame(8, (int) $location->fresh()->y);
            $this->assertSame(9, (int) $door->fresh()->y);
            $this->assertSame(9, (int) $return->fresh()->go_y);

            $move['data']['x'] = 5;
            $move['data']['y'] = 5;
            foreach ([['x' => -1], ['x' => 16], ['map_id' => 99999999], ['location_id' => $other->id], ['expected_y' => 7], ['x' => 3, 'y' => 3], ['x' => 11, 'y' => 9], ['unrecognized' => 1]] as $invalid) {
                $operation = $move;
                $operation['data'] = array_replace($move['data'], $invalid);
                $this->assertFalse($service->validateOperations([$operation])['valid'], json_encode($invalid));
            }
            $wrongOwner = $move;
            $wrongOwner['npc_id'] = 99999999;
            $this->assertFalse($service->validateOperations([$wrongOwner])['valid']);
            $this->assertFalse($service->validateOperations([$move, $move])['valid']);
            $map->update(['col' => substr_replace(str_repeat('0', 256), '1', 5 * 16 + 5, 1)]);
            $this->assertFalse($service->validateOperations([$move])['valid']);
            $map->update(['col' => str_repeat('0', 256)]);
            $stale = $service->draft($user, 'test', 'Stale move', null, [$move]);
            $location->update(['y' => 7]);
            try {
                $service->apply($user, $stale->id, 1);
                $this->fail('Stale position must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('zmieniła', implode(' ', $exception->validator->errors()->all()));
            }
            $this->assertSame(7, (int) $location->fresh()->y);
            $location->update(['y' => 8]);
            $occupied = $service->draft($user, 'test', 'Occupied after draft', null, [$move]);
            $other->update(['x' => 5, 'y' => 5]);
            try {
                $service->apply($user, $occupied->id, 1);
                $this->fail('New destination occupant must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('zajęte', implode(' ', $exception->validator->errors()->all()));
            }
            $this->assertSame(8, (int) $location->fresh()->y);
            $other->update(['x' => 3, 'y' => 3]);
            $guardedRevert = $service->draft($user, 'test', 'Guarded revert', null, [$move]);
            $service->apply($user, $guardedRevert->id, 1);
            $other->update(['x' => 4]);
            try {
                $service->revert($user, $guardedRevert->id);
                $this->fail('Revert must preserve later edits of other locations.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('później edytowana', implode(' ', $exception->validator->errors()->all()));
            }
            $this->assertSame(4, (int) $other->fresh()->x);
        } finally {
            $npc->locations()->delete();
            $npc->delete();
            $door->delete();
            $return->delete();
            $baseNpc->delete();
            $map->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_map_transitions_can_be_inspected_created_updated_deleted_and_reverted(): void
    {
        app(McpWorldService::class)->use('test');

        try {
            $user = \App\Models\User::factory()->create();
            $sourceMap = $this->createMap('Mapa źródłowa MCP', 30, 20);
            $destinationMap = $this->createMap('Mapa docelowa MCP', 40, 25);
            $requiredItem = BaseItem::query()->create([
                'name' => 'Klucz przejścia MCP',
                'src' => 'items/test/key.png',
                'stats' => '',
                'cl' => 0,
                'pr' => 0,
                'edited_manually' => true,
                'attributes' => [],
                'rarity' => 'common',
                'category' => 'quests',
                'price' => 0,
                'currency' => 'unset',
            ]);
            $service = app(AiChangeSetService::class);
            $createChangeSet = $service->draft($user, 'test', 'Dwukierunkowe przejście testowe', null, [[
                'type' => 'create_map_transition',
                'data' => [
                    'source_map_id' => $sourceMap->id,
                    'source_x' => 29,
                    'source_y' => 10,
                    'destination_map_id' => $destinationMap->id,
                    'destination_x' => 0,
                    'destination_y' => 10,
                    'min_level' => 10,
                    'max_level' => 50,
                    'required_base_item_id' => $requiredItem->id,
                ],
            ], [
                'type' => 'create_map_transition',
                'data' => [
                    'source_map_id' => $destinationMap->id,
                    'source_x' => 0,
                    'source_y' => 10,
                    'destination_map_id' => $sourceMap->id,
                    'destination_x' => 29,
                    'destination_y' => 10,
                ],
            ]]);

            $created = $service->apply($user, $createChangeSet->id, 1);
            [$outgoingId, $returnId] = $created->result['created']['map_transitions'];
            $hotel = Hotel::query()->create(['name' => 'Hotel testowy MCP']);
            $hotelRoom = HotelRoom::query()->create([
                'hotel_id' => $hotel->id,
                'base_item_id' => $requiredItem->id,
                'door_id' => $returnId,
                'price' => 100,
            ]);
            $inspected = app(GameContentSearchService::class)->mapTransitions('test', $sourceMap->id);

            $this->assertCount(1, $inspected['outgoing']);
            $this->assertCount(1, $inspected['incoming']);
            $this->assertTrue($inspected['outgoing'][0]['bidirectional']);
            $this->assertSame($returnId, $inspected['outgoing'][0]['paired_transition_id']);
            $this->assertSame($requiredItem->id, $inspected['outgoing'][0]['requirements']['required_base_item']['id']);
            $this->assertSame(10, $inspected['outgoing'][0]['requirements']['min_level']);
            $this->assertSame($hotelRoom->id, $inspected['incoming'][0]['hotel_room']['id']);

            $forbiddenDelete = $service->validateOperations([[
                'type' => 'delete_map_transition',
                'transition_id' => $returnId,
            ]]);
            $this->assertFalse($forbiddenDelete['valid']);
            $this->assertStringContainsString('pokoju hotelowego', implode(' ', $forbiddenDelete['errors']));
            $hotelRoom->delete();

            $patchChangeSet = $service->draft($user, 'test', 'Zmiana przejścia testowego', null, [[
                'type' => 'update_map_transition',
                'transition_id' => $outgoingId,
                'data' => [
                    'source_y' => 11,
                    'min_level' => 20,
                    'required_base_item_id' => null,
                ],
            ], [
                'type' => 'delete_map_transition',
                'transition_id' => $returnId,
            ]]);
            $service->apply($user, $patchChangeSet->id, 1);

            $changed = app(GameContentSearchService::class)->mapTransitions('test', $sourceMap->id);
            $this->assertSame(11, $changed['outgoing'][0]['source']['y']);
            $this->assertSame(20, $changed['outgoing'][0]['requirements']['min_level']);
            $this->assertNull($changed['outgoing'][0]['requirements']['required_base_item']);
            $this->assertFalse($changed['outgoing'][0]['bidirectional']);
            $this->assertSame([], $changed['incoming']);

            $service->revert($user, $patchChangeSet->id);
            $restored = app(GameContentSearchService::class)->mapTransitions('test', $sourceMap->id);
            $this->assertSame(10, $restored['outgoing'][0]['source']['y']);
            $this->assertTrue($restored['outgoing'][0]['bidirectional']);
            $this->assertSame($requiredItem->id, $restored['outgoing'][0]['requirements']['required_base_item']['id']);

            $service->revert($user, $createChangeSet->id);
            $this->assertFalse(Door::query()->whereIn('id', [$outgoingId, $returnId])->exists());
        } finally {
            app(McpWorldService::class)->use('test');
            HotelRoom::query()->whereIn('hotel_id', Hotel::query()->where('name', 'Hotel testowy MCP')->pluck('id'))->delete();
            Hotel::query()->where('name', 'Hotel testowy MCP')->delete();
            Door::query()->whereIn('map_id', GameMap::query()->whereIn('name', ['Mapa źródłowa MCP', 'Mapa docelowa MCP'])->pluck('id'))->delete();
            BaseItem::withTrashed()->where('name', 'Klucz przejścia MCP')->forceDelete();
            GameMap::query()->whereIn('name', ['Mapa źródłowa MCP', 'Mapa docelowa MCP'])->delete();
            DynamicModel::clearGlobalConnection();
        }
    }

    public function test_search_tool_exposes_dialog_dependency_types(): void
    {
        $types = app(SearchGameContentTool::class)->toArray()['inputSchema']['properties']['types']['items']['enum'];

        $this->assertContains('hotels', $types);
        $this->assertContains('dialog_counters', $types);
        $this->assertContains('seasonal_events', $types);
        $this->assertContains('mob_species', $types);
    }

    /** @param class-string $toolClass */
    #[DataProvider('toolNames')]
    public function test_tools_expose_stable_names(string $toolClass, string $expectedName): void
    {
        $tool = app($toolClass);
        $serialized = $tool->toArray();

        $this->assertSame($expectedName, $tool->name());
        $this->assertArrayHasKey('inputSchema', $serialized);
        $this->assertArrayHasKey('readOnlyHint', $serialized['annotations']);
        $this->assertArrayHasKey('destructiveHint', $serialized['annotations']);
        $this->assertArrayHasKey('openWorldHint', $serialized['annotations']);
    }

    public function test_write_tools_have_explicit_safety_annotations(): void
    {
        $draftAnnotations = app(DraftChangeSetTool::class)->toArray()['annotations'];
        $applyAnnotations = app(ApplyChangeSetTool::class)->toArray()['annotations'];

        $this->assertFalse($draftAnnotations['readOnlyHint']);
        $this->assertFalse($draftAnnotations['destructiveHint']);
        $this->assertFalse($draftAnnotations['openWorldHint']);
        $this->assertFalse($applyAnnotations['readOnlyHint']);
        $this->assertTrue($applyAnnotations['destructiveHint']);
        $this->assertFalse($applyAnnotations['openWorldHint']);
    }

    /** @return array<string, array{class-string, string}> */
    public static function toolNames(): array
    {
        return [
            'profile' => [ProfileTool::class, 'profile'],
            'search' => [SearchGameContentTool::class, 'search_game_content'],
            'visual references' => [BrowseVisualReferencesTool::class, 'browse_visual_references'],
            'map' => [InspectMapTool::class, 'inspect_map'],
            'map transitions' => [InspectMapTransitionsTool::class, 'inspect_map_transitions'],
            'map reachability' => [\App\Mcp\Tools\Virtigia\CheckMapReachabilityTool::class, 'check_map_reachability'],
            'mob placements' => [\App\Mcp\Tools\Virtigia\CheckMobPlacementsTool::class, 'check_mob_placements'],
            'mob group' => [\App\Mcp\Tools\Virtigia\CheckMobGroupTool::class, 'check_mob_group'],
            'base item' => [GetBaseItemTool::class, 'get_base_item'],
            'base npc loot' => [GetBaseNpcLootTool::class, 'get_base_npc_loot'],
            'shop inventory' => [GetShopInventoryTool::class, 'get_shop_inventory'],
            'writing context' => [GetWritingContextTool::class, 'get_writing_context'],
            'dialog capabilities' => [GetDialogCapabilitiesTool::class, 'get_dialog_capabilities'],
            'dialog graph' => [GetDialogGraphTool::class, 'get_dialog_graph'],
            'quest' => [GetQuestTool::class, 'get_quest'],
            'quest safety' => [\App\Mcp\Tools\Virtigia\GetQuestSafetyReportTool::class, 'get_quest_safety_report'],
            'draft quest repair' => [\App\Mcp\Tools\Virtigia\DraftQuestRepairPlanTool::class, 'draft_quest_repair_plan'],
            'get quest repair' => [\App\Mcp\Tools\Virtigia\GetQuestRepairPlanTool::class, 'get_quest_repair_plan'],
            'inspect retro npc' => [InspectRetroNpcTool::class, 'inspect_retro_npc'],
            'retro build options' => [GetRetroBuildOptionsTool::class, 'get_retro_build_options'],
            'retro combat simulation' => [SimulateRetroCombatTool::class, 'simulate_retro_combat'],
            'retro loot analysis' => [AnalyzeRetroLootTool::class, 'analyze_retro_loot'],
            'draft' => [DraftChangeSetTool::class, 'draft_change_set'],
            'apply' => [ApplyChangeSetTool::class, 'apply_change_set'],
            'list' => [ListChangeSetsTool::class, 'list_change_sets'],
            'outfit directories' => [ListOutfitDirectoriesTool::class, 'list_outfit_directories'],
            'revert' => [RevertChangeSetTool::class, 'revert_change_set'],
        ];
    }

    private function itemImageDataUri(): string
    {
        return $this->imageDataUri(32, 32);
    }

    private function imageDataUri(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);
        $contents = (string) ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,'.base64_encode($contents);
    }

    private function createMap(string $name, int $width, int $height): GameMap
    {
        return GameMap::query()->create([
            'name' => $name,
            'src' => 'maps/test.gif',
            'x' => $width,
            'y' => $height,
            'col' => '',
            'battleground' => '',
            'water' => '',
            'pvp' => 0,
        ]);
    }
}
