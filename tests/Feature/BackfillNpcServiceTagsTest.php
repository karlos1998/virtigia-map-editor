<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BackfillNpcServiceTagsTest extends TestCase
{
    use RefreshDatabase;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = DB::connection();
        $schema = $this->connection->getSchemaBuilder();
        $schema->create('dialogs', fn (Blueprint $table) => $table->id());
        $schema->create('npcs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dialog_id')->nullable()->constrained('dialogs');
        });
        $schema->create('dialog_nodes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_dialog_id')->constrained('dialogs');
            $table->string('type');
            $table->unsignedBigInteger('shop_id')->nullable();
            $table->unsignedBigInteger('hotel_id')->nullable();
        });
        $schema->create('dialog_node_options', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('node_id');
            $table->string('additional_action')->nullable();
            $table->json('rules')->nullable();
        });
        $schema->create('dialog_edges', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('source_dialog_id');
            $table->unsignedBigInteger('source_node_id')->nullable();
            $table->unsignedBigInteger('source_option_id')->nullable();
            $table->unsignedBigInteger('target_node_id');
            $table->json('rules')->nullable();
        });
        (require database_path('migrations/remote/2026_11_30_151327_create_npc_tags_table.php'))->up();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/remote/2026_11_30_195331_backfill_npc_service_tags_from_dialogs.php');
    }

    private function dialog(): int
    {
        return $this->connection->table('dialogs')->insertGetId([]);
    }

    private function npc(?int $dialog): int
    {
        return $this->connection->table('npcs')->insertGetId(['dialog_id' => $dialog]);
    }

    private function node(int $dialog, string $type = 'special', array $data = []): int
    {
        return $this->connection->table('dialog_nodes')->insertGetId(['source_dialog_id' => $dialog, 'type' => $type, ...$data]);
    }

    private function option(int $node, ?string $action = null): int
    {
        return $this->connection->table('dialog_node_options')->insertGetId([
            'node_id' => $node, 'additional_action' => $action,
            'rules' => json_encode(['level' => ['value' => 999], 'items' => ['value' => [123]]]),
        ]);
    }

    private function edge(int $dialog, ?int $source, int $target, ?int $option = null): void
    {
        $this->connection->table('dialog_edges')->insert([
            'source_dialog_id' => $dialog, 'source_node_id' => $source, 'source_option_id' => $option, 'target_node_id' => $target,
        ]);
    }

    private function tags(int $npc): array
    {
        return $this->connection->table('npc_tags')->where('npc_id', $npc)->orderBy('tag')->pluck('tag')->all();
    }

    public function test_infers_all_services_for_shared_dialogs_ignoring_player_rules_and_preserving_manual_tags(): void
    {
        $dialog = $this->dialog();
        $first = $this->npc($dialog);
        $second = $this->npc($dialog);
        $start = $this->node($dialog, 'start');
        $greeting = $this->node($dialog);
        $this->edge($dialog, $start, $greeting);
        foreach (['HEAL', 'SHOW_MAIL', 'SHOW_DEPOSIT', 'SHOW_CLAN_DEPOSIT', 'SHOW_AUCTIONS'] as $action) {
            $this->option($greeting, $action);
        }
        foreach (['shop' => ['shop_id' => 6], 'hotel' => ['hotel_id' => 2], 'teleportation' => []] as $type => $data) {
            $this->edge($dialog, null, $this->node($dialog, $type, $data), $this->option($greeting));
        }
        $this->connection->table('npc_tags')->insert(['npc_id' => $first, 'tag' => 'SHOP']);
        $untouched = $this->npc(null);
        $this->connection->table('npc_tags')->insert(['npc_id' => $untouched, 'tag' => 'MAIL']);
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $expected = ['AUCTION', 'CLAN_DEPOSIT', 'DEPOSIT', 'HEAL', 'INN', 'MAIL', 'SHOP', 'TELEPORT'];
        $this->assertSame($expected, $this->tags($first));
        $this->assertSame($expected, $this->tags($second));
        $this->assertSame(['MAIL'], $this->tags($untouched));
        $migration->down();
        $this->assertSame($expected, $this->tags($first));
    }

    public function test_skips_orphan_nodes_cross_dialog_edges_and_dialogs_without_start_and_handles_cycles(): void
    {
        $dialog = $this->dialog();
        $npc = $this->npc($dialog);
        $this->connection->table('npc_tags')->insert(['npc_id' => $npc, 'tag' => 'INN']);
        $start = $this->node($dialog, 'start');
        $greeting = $this->node($dialog);
        $shop = $this->node($dialog, 'shop', ['shop_id' => 6]);
        $this->edge($dialog, $start, $greeting);
        $this->edge($dialog, null, $shop, $this->option($greeting));
        $this->edge($dialog, null, $greeting, $this->option($greeting));
        $orphan = $this->node($dialog);
        $this->edge($dialog, null, $this->node($dialog, 'teleportation'), $this->option($orphan));
        $this->option($orphan, 'SHOW_MAIL');
        $otherDialog = $this->dialog();
        $otherNpc = $this->npc($otherDialog);
        $foreign = $this->node($otherDialog, 'teleportation');
        $this->edge($dialog, null, $foreign, $this->option($greeting));
        $this->option($foreign, 'HEAL');
        $this->migration()->up();
        $this->assertSame(['INN', 'SHOP'], $this->tags($npc));
        $this->assertSame([], $this->tags($otherNpc));
    }

    public function test_follows_randomizers_minigames_legacy_start_edges_and_profession_options(): void
    {
        $dialog = $this->dialog();
        $npc = $this->npc($dialog);
        $this->node($dialog, 'start');
        $random = $this->node($dialog, 'randomizer');
        $game = $this->node($dialog, 'minigame');
        $profession = $this->node($dialog, 'profession');
        $shop = $this->node($dialog, 'shop', ['shop_id' => 6]);
        $this->edge($dialog, null, $random);
        $this->edge($dialog, $random, $game);
        $this->edge($dialog, $game, $profession);
        $this->edge($dialog, null, $shop, $this->option($profession));
        $this->migration()->up();
        $this->assertSame(['SHOP'], $this->tags($npc));
    }

    public function test_processes_multiple_dialog_and_npc_batches(): void
    {
        $dialog = $this->dialog();
        $start = $this->node($dialog, 'start');
        $this->edge($dialog, $start, $this->node($dialog, 'shop', ['shop_id' => 6]));
        $this->connection->table('npcs')->insert(array_fill(0, 251, ['dialog_id' => $dialog]));
        for ($i = 0; $i < 101; $i++) {
            $nextDialog = $this->dialog();
            $this->npc($nextDialog);
            $this->edge($nextDialog, $this->node($nextDialog, 'start'), $this->node($nextDialog, 'teleportation'));
        }
        $this->migration()->up();
        $this->assertSame(251, $this->connection->table('npc_tags')->where('tag', 'SHOP')->count());
        $this->assertSame(101, $this->connection->table('npc_tags')->where('tag', 'TELEPORT')->count());
    }
}
