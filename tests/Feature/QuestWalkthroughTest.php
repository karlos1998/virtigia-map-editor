<?php

namespace Tests\Feature;

use App\Jobs\RefreshQuestWalkthroughsJob;
use App\Models\DynamicModel;
use App\Models\User;
use App\Models\WorldTemplate;
use App\Services\QuestWalkthrough\QuestWalkthroughDataLoader;
use App\Services\QuestWalkthrough\QuestWalkthroughService;
use App\Services\QuestWalkthrough\QuestWalkthroughTipService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class QuestWalkthroughTest extends TestCase
{
    use RefreshDatabase;

    private string $connection;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');
        $this->connection = config('database.default');
        WorldTemplate::query()->where('slug', 'retro')->update(['connection_name' => $this->connection]);
        DynamicModel::setGlobalConnection($this->connection);

        $this->createTemplateTables();
        (require database_path('migrations/remote/2026_11_10_120000_create_quest_walkthroughs_table.php'))->up();
        $this->seedQuest();

        $this->actingAs(User::factory()->create([
            'roles' => ['admin'],
            'permissions' => ['world.write'],
        ]))->withSession(['world' => 'retro']);
    }

    protected function tearDown(): void
    {
        DynamicModel::clearGlobalConnection();

        parent::tearDown();
    }

    public function test_world_refresh_generates_once_and_skips_when_nothing_changed(): void
    {
        $service = app(QuestWalkthroughService::class);

        $first = $service->refreshWorld($this->connection);
        $this->assertFalse($first['skipped']);
        $this->assertSame(1, $first['changed']);

        $row = DB::table('quest_walkthroughs')->where('quest_id', 1)->first();
        $walkthrough = json_decode($row->walkthrough, true);
        $this->assertSame('complete', $row->status);
        $this->assertSame(['Słucham?', 'Pomogę.'], array_column(array_filter($walkthrough['sections'][0]['timeline'], fn ($e) => $e['type'] === 'choose'), 'label'));
        $this->assertSame(['Karczma'], array_column($walkthrough['sections'][0]['npcs'][0]['locations'], 'map_name'));

        $this->assertSame(['skipped' => true, 'reason' => 'unchanged'], $service->refreshWorld($this->connection));

        // Editing a dialog option changes the source signature and the stored walkthrough.
        DB::table('dialog_node_options')->where('id', 2)->update(['label' => 'Chętnie pomogę.', 'updated_at' => now()->addMinute()]);
        $third = $service->refreshWorld($this->connection);
        $this->assertFalse($third['skipped']);
        $this->assertSame(1, $third['changed']);
        $this->assertStringContainsString('Chętnie pomogę.', DB::table('quest_walkthroughs')->value('walkthrough'));
    }

    public function test_duration_configuration_changes_invalidate_stored_estimates(): void
    {
        $service = app(QuestWalkthroughService::class);
        $service->refreshWorld($this->connection);
        $before = json_decode(DB::table('quest_walkthroughs')->value('walkthrough'), true);
        config(['quest_walkthrough.duration.dialog_turn_seconds' => 10]);

        $refresh = $service->refreshWorld($this->connection);
        $after = json_decode(DB::table('quest_walkthroughs')->value('walkthrough'), true);

        $this->assertFalse($refresh['skipped']);
        $this->assertSame(1, $refresh['changed']);
        $this->assertSame($before['summary']['estimated_duration']['dialog_seconds'] * 2, $after['summary']['estimated_duration']['dialog_seconds']);
        $this->assertSame(10.0, (float) $after['summary']['estimated_duration']['assumptions']['dialog_turn_seconds']);
    }

    public function test_page_shows_the_stored_walkthrough_and_can_regenerate_it(): void
    {
        DB::table('base_items')->insert([
            'id' => 17,
            'name' => 'Nagroda karczmarza',
            'src' => 'reward.gif',
        ]);
        DB::table('dialog_nodes')->where('id', 4)->update([
            'additional_actions' => json_encode([
                'setQuestStep' => ['value' => 10],
                'addItems' => ['value' => [17], 'value2' => [1]],
            ]),
        ]);
        $isRewardUrl = fn (string $src): bool => filter_var($src, FILTER_VALIDATE_URL) !== false
            && str_ends_with(parse_url($src, PHP_URL_PATH), '/reward.gif');

        $this->get(route('quests.walkthrough', 1))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Quest/Walkthrough')
                ->where('quest.id', 1)
                ->where('meta.available', true)
                ->where('meta.live_preview', true)
                ->where('walkthrough.status', 'complete')
                ->where('walkthrough.references.items.17.src', $isRewardUrl));

        $this->assertSame(0, DB::table('quest_walkthroughs')->count());

        $this->post(route('quests.walkthrough.regenerate', 1))
            ->assertRedirect(route('quests.walkthrough', 1));

        $this->get(route('quests.walkthrough', 1))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('meta.live_preview', false)
                ->where('walkthrough.summary.required_level', 20)
                ->where('walkthrough.references.items.17.src', $isRewardUrl)
                ->has('walkthrough.sections', 1));
    }

    public function test_walkthrough_is_public_by_default_and_can_be_hidden_from_the_wiki(): void
    {
        $this->get(route('quests.walkthrough', 1))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('meta.visibility_available', false));

        (require database_path('migrations/remote/2026_11_10_200754_add_walkthrough_is_public_to_quests_table.php'))->up();

        $this->get(route('quests.walkthrough', 1))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('meta.visibility_available', true)
                ->where('meta.is_public', true));

        $this->patch(route('quests.walkthrough.visibility', 1), ['is_public' => false])
            ->assertRedirect(route('quests.walkthrough', 1));
        $this->assertSame(0, (int) DB::table('quests')->where('id', 1)->value('walkthrough_is_public'));

        $this->get(route('quests.walkthrough', 1))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('meta.is_public', false));

        // Regenerating the walkthrough keeps the manual choice.
        $this->post(route('quests.walkthrough.regenerate', 1));
        $this->assertSame(0, (int) DB::table('quests')->where('id', 1)->value('walkthrough_is_public'));

        $this->patch(route('quests.walkthrough.visibility', 1), ['is_public' => 'nie'])->assertSessionHasErrors('is_public');
    }

    public function test_job_is_unique_per_world(): void
    {
        $this->assertSame('retro', (new RefreshQuestWalkthroughsJob('retro'))->uniqueId());
    }

    public function test_walkthrough_tips_are_batched_and_keep_complete_item_attributes(): void
    {
        DB::table('base_items')->insert(['id' => 17, 'name' => 'Zegar', 'src' => 'clock.gif', 'attributes' => json_encode(['strength' => 50]), 'price' => 100]);
        $walkthrough = ['references' => ['items' => (object) [17 => ['sources' => []], 999 => ['sources' => []]]], 'sections' => array_fill(0, 25, ['npcs' => [['base_npc_id' => 3]]])];
        DB::enableQueryLog();
        DB::flushQueryLog();
        $tips = app(QuestWalkthroughTipService::class)->forWalkthrough($this->connection, $walkthrough);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $queries);
        $this->assertSame(50, $tips['items']->{17}['attributes']['strength']);
        $this->assertObjectNotHasProperty('999', $tips['items']);
        $this->assertSame('Karczmarz', $tips['npcs']->{3}['name']);
        $this->assertCount(1, (array) $tips['npcs']);
    }

    public function test_loot_is_loaded_from_the_source_table_and_invalidates_the_walkthrough_signature(): void
    {
        $loader = app(QuestWalkthroughDataLoader::class);
        DB::table('base_npcs')->where('id', 3)->update(['guaranteed_loot' => true]);
        $before = $loader->sourceSignature($this->connection);
        DB::table('base_npc_loots')->insert(['base_npc_id' => 3, 'base_item_id' => 900, 'destroy_on_level_gap' => false]);

        $this->assertNotSame($before, $loader->sourceSignature($this->connection));
        $this->assertSame([['item_id' => 900, 'guaranteed' => true]], $loader->load($this->connection)->lootByBaseNpc[3]);

        DB::table('base_npc_loots')->insert(['base_npc_id' => 3, 'base_item_id' => 901, 'destroy_on_level_gap' => false]);
        $this->assertFalse($loader->load($this->connection)->lootByBaseNpc[3][0]['guaranteed']);
        DB::table('base_npc_loots')->where('base_item_id', 901)->delete();
        DB::table('base_npc_loots')->update(['destroy_on_level_gap' => true]);
        $this->assertFalse($loader->load($this->connection)->lootByBaseNpc[3][0]['guaranteed']);
        DB::table('base_npc_loots')->update(['destroy_on_level_gap' => false]);
        DB::table('base_npcs')->where('id', 3)->update(['guaranteed_loot' => false]);
        $this->assertFalse($loader->load($this->connection)->lootByBaseNpc[3][0]['guaranteed']);
    }

    public function test_dialog_debug_returns_the_saved_graph_without_editor_transforms(): void
    {
        DB::table('dialog_edges')->where('id', 3)->update(['rules' => json_encode(['level' => ['value' => 20]])]);
        DB::table('dialog_nodes')->where('id', 3)->update(['additional_actions' => '{}']);
        DB::table('dialog_node_options')->where('id', 3)->update(['rules' => '[]']);

        $response = $this->getJson(route('dialogs.debug', 5))
            ->assertOk()
            ->assertJsonPath('id', 5)
            ->assertJsonPath('name', 'Karczmarz')
            ->assertJsonCount(4, 'nodes')
            ->assertJsonCount(3, 'edges')
            ->assertJsonFragment(['additional_action' => 'ADD_LEVELS'])
            ->assertJsonFragment(['source_option_id' => 2, 'target_node_id' => 4]);

        $graph = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
        $nodes = collect($graph->nodes)->keyBy('id');
        $this->assertInstanceOf(\stdClass::class, $nodes[3]->additional_actions);
        $options = collect($nodes[3]->options)->keyBy('id');
        $this->assertSame(20, $options[2]->rules->level->value);
        $this->assertSame([], $options[3]->rules);
        $this->assertSame(10, $nodes[4]->additional_actions->setQuestStep->value);
        $this->assertSame(20, collect($graph->edges)->keyBy('id')[3]->rules->level->value);
    }

    public function test_minigame_nodes_expose_the_canonical_handles_to_the_editor(): void
    {
        $this->postJson(route('dialogs.nodes.store', 5), [
            'type' => 'minigame',
            'position' => ['x' => 80, 'y' => 120],
        ])->assertOk()
            ->assertJsonPath('node.data.outcome_handles.success', 'source-success')
            ->assertJsonPath('node.data.outcome_handles.failure', 'source-fail');
    }

    public function test_profession_nodes_created_and_imported_in_the_editor_store_codes(): void
    {
        $codes = ['w', 'p', 'm', 'b', 't', 'h'];
        $node = ['type' => 'profession', 'position' => ['x' => 80, 'y' => 120]];
        $created = $this->postJson(route('dialogs.nodes.store', 5), $node)
            ->assertOk()->json('node');
        $this->assertSame($codes, array_column($created['data']['options'], 'label'));

        $options = array_map(fn (string $code): array => ['label' => $code], $codes);
        $this->postJson(route('dialogs.nodes.import-json', 5), ['node' => $node, 'options' => $options])
            ->assertOk()->assertJsonPath('node.data.options.5.label', 'h');

        $options[5]['label'] = 'h - Łowca';
        $this->postJson(route('dialogs.nodes.import-json', 5), ['node' => $node, 'options' => $options])
            ->assertUnprocessable()->assertJsonValidationErrors('options.5.label');
        $options[5]['label'] = 't';
        $this->postJson(route('dialogs.nodes.import-json', 5), ['node' => $node, 'options' => $options])
            ->assertUnprocessable()->assertJsonValidationErrors('options.5.label');

        $route = ['dialog' => 5, 'dialogNode' => $created['id'], 'dialogNodeOption' => $created['data']['options'][0]['id']];
        $this->patchJson(route('dialogs.nodes.options.update', $route), ['label' => 'p'])
            ->assertUnprocessable()->assertJsonValidationErrors('label');
        $this->patchJson(route('dialogs.nodes.options.update', [...$route, 'dialogNode' => 3]), ['label' => 'Łowca'])
            ->assertNotFound();
        $this->postJson(route('dialogs.nodes.options.store', $route))->assertUnprocessable();
        $this->deleteJson(route('dialogs.nodes.options.destroy', $route))->assertUnprocessable();
    }

    public function test_profession_migration_preserves_edges_and_option_metadata(): void
    {
        DB::table('dialog_nodes')->where('id', 3)->update(['type' => 'profession']);
        DB::table('dialog_node_options')->where('id', 2)->update(['label' => '  W - Wojownik ']);
        DB::table('dialog_node_options')->where('id', 3)->update(['label' => 'Tancerz Ostrzy']);
        DB::table('dialog_node_options')->insert([
            ['id' => 41, 'node_id' => 3, 'label' => 'Łowca', 'order' => 2],
            ['id' => 42, 'node_id' => 3, 'label' => 'Tropiciel', 'order' => 3],
            ['id' => 43, 'node_id' => 3, 'label' => 'p', 'order' => 4],
            ['id' => 44, 'node_id' => 3, 'label' => 'm - Mag', 'order' => 5],
        ]);
        DB::table('dialog_node_options')->where('id', 1)->update(['label' => 'Wojownik']);
        $original = (array) DB::table('dialog_node_options')->find(2);
        $edges = DB::table('dialog_edges')->orderBy('id')->get()->toJson();

        $migration = require database_path('migrations/remote/2026_12_04_120000_normalize_dialog_profession_option_codes.php');
        $migration->up();
        $migration->up();

        $this->assertSame(['w', 'b', 'h', 't', 'p', 'm'], DB::table('dialog_node_options')->where('node_id', 3)->orderBy('order')->pluck('label')->all());
        $this->assertSame([...$original, 'label' => 'w'], (array) DB::table('dialog_node_options')->find(2));
        $this->assertSame('Wojownik', DB::table('dialog_node_options')->find(1)->label);
        $this->assertSame($edges, DB::table('dialog_edges')->orderBy('id')->get()->toJson());
    }

    public function test_profession_migration_rolls_back_if_two_options_resolve_to_one_code(): void
    {
        DB::table('dialog_nodes')->where('id', 3)->update(['type' => 'profession']);
        DB::table('dialog_node_options')->where('id', 2)->update(['label' => 'Tancerz Ostrzy']);
        DB::table('dialog_node_options')->where('id', 3)->update(['label' => 'b - Tancerz Ostrzy']);
        $migration = require database_path('migrations/remote/2026_12_04_120000_normalize_dialog_profession_option_codes.php');

        try {
            $migration->up();
            $this->fail('Migracja powinna zgłosić konflikt opcji.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('opcje #2 i #3 mają ten sam kod b', $exception->getMessage());
        }

        $this->assertSame('Tancerz Ostrzy', DB::table('dialog_node_options')->find(2)->label);
    }

    private function seedQuest(): void
    {
        $now = now();
        DB::table('quests')->insert(['id' => 1, 'name' => 'Pomoc karczmarzowi', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('quest_steps')->insert([
            ['id' => 10, 'quest_id' => 1, 'name' => 'Pomóż karczmarzowi', 'description' => null, 'visible_in_quest_list' => true, 'auto_advance_next_day' => false, 'auto_advance_to_step_id' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('dialogs')->insert(['id' => 5, 'name' => 'Karczmarz', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('dialog_nodes')->insert([
            ['id' => 1, 'type' => 'start', 'content' => null, 'source_dialog_id' => 5, 'additional_actions' => null, 'action_data' => null, 'shop_id' => null, 'hotel_id' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'type' => 'special', 'content' => 'Witaj!', 'source_dialog_id' => 5, 'additional_actions' => null, 'action_data' => null, 'shop_id' => null, 'hotel_id' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'type' => 'special', 'content' => 'Mam zadanie.', 'source_dialog_id' => 5, 'additional_actions' => null, 'action_data' => null, 'shop_id' => null, 'hotel_id' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'type' => 'special', 'content' => 'Dzięki!', 'source_dialog_id' => 5, 'additional_actions' => json_encode(['setQuestStep' => ['value' => 10]]), 'action_data' => null, 'shop_id' => null, 'hotel_id' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('dialog_node_options')->insert([
            ['id' => 1, 'node_id' => 2, 'label' => 'Słucham?', 'order' => 0, 'rules' => null, 'additional_action' => null, 'additional_actions' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'node_id' => 3, 'label' => 'Pomogę.', 'order' => 0, 'rules' => json_encode(['level' => ['value' => 20]]), 'additional_action' => null, 'additional_actions' => null, 'created_at' => $now, 'updated_at' => $now],
            // A legacy enum value that the Eloquent cast would reject must not break generation.
            ['id' => 3, 'node_id' => 3, 'label' => 'Daj mi poziomy.', 'order' => 1, 'rules' => null, 'additional_action' => 'ADD_LEVELS', 'additional_actions' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('dialog_edges')->insert([
            ['id' => 1, 'source_dialog_id' => 5, 'source_node_id' => 1, 'source_option_id' => null, 'source_handle' => null, 'target_node_id' => 2, 'rules' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'source_dialog_id' => 5, 'source_node_id' => 2, 'source_option_id' => 1, 'source_handle' => null, 'target_node_id' => 3, 'rules' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'source_dialog_id' => 5, 'source_node_id' => 3, 'source_option_id' => 2, 'source_handle' => null, 'target_node_id' => 4, 'rules' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('maps')->insert([
            ['id' => 7, 'name' => 'Karczma', 'is_internal' => false, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 8, 'name' => 'Siedziba MG', 'is_internal' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('base_npcs')->insert(['id' => 3, 'name' => 'Karczmarz', 'lvl' => 10, 'src' => 'npc.gif', 'rank' => null, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('npcs')->insert(['id' => 9, 'dialog_id' => 5, 'base_npc_id' => 3, 'auto_start_dialog' => false, 'enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('npc_locations')->insert([
            ['id' => 1, 'npc_id' => 9, 'map_id' => 8, 'x' => 31, 'y' => 11, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'npc_id' => 9, 'map_id' => 7, 'x' => 6, 'y' => 18, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function createTemplateTables(): void
    {
        $timestamped = function (string $table, callable $columns): void {
            if (Schema::hasTable($table)) {
                Schema::drop($table);
            }
            Schema::create($table, function (Blueprint $blueprint) use ($columns): void {
                $blueprint->id();
                $columns($blueprint);
                $blueprint->timestamps();
            });
        };

        $timestamped('quests', fn (Blueprint $t) => $t->string('name'));
        $timestamped('quest_steps', function (Blueprint $t): void {
            $t->foreignId('quest_id');
            $t->string('name');
            $t->text('description')->nullable();
            $t->boolean('visible_in_quest_list')->default(true);
            $t->boolean('auto_advance_next_day')->default(false);
            $t->unsignedBigInteger('auto_advance_to_step_id')->nullable();
        });
        $timestamped('quest_step_auto_progresses', function (Blueprint $t): void {
            $t->foreignId('quest_step_id');
            $t->string('type');
            $t->unsignedInteger('time_seconds')->nullable();
        });
        $timestamped('quest_step_auto_progress_mobs', function (Blueprint $t): void {
            $t->foreignId('quest_step_auto_progress_id');
            $t->unsignedBigInteger('base_npc_id')->nullable();
            $t->unsignedBigInteger('mob_species_id')->nullable();
            $t->unsignedInteger('quantity');
        });
        $timestamped('dialogs', fn (Blueprint $t) => $t->string('name')->nullable());
        $timestamped('dialog_nodes', function (Blueprint $t): void {
            $t->string('type');
            $t->json('position')->nullable();
            $t->text('content')->nullable();
            $t->unsignedBigInteger('source_dialog_id');
            $t->json('action_data')->nullable();
            $t->json('additional_actions')->nullable();
            $t->unsignedBigInteger('shop_id')->nullable();
            $t->unsignedBigInteger('hotel_id')->nullable();
        });
        $timestamped('dialog_node_options', function (Blueprint $t): void {
            $t->unsignedBigInteger('node_id');
            $t->string('label')->nullable();
            $t->integer('order')->nullable();
            $t->json('rules')->nullable();
            $t->string('additional_action')->nullable();
            $t->json('additional_actions')->nullable();
            $t->integer('cooldown')->nullable();
        });
        $timestamped('dialog_edges', function (Blueprint $t): void {
            $t->unsignedBigInteger('source_dialog_id');
            $t->unsignedBigInteger('source_node_id')->nullable();
            $t->string('source_handle')->nullable();
            $t->unsignedBigInteger('source_option_id')->nullable();
            $t->unsignedBigInteger('target_node_id')->nullable();
            $t->json('rules')->nullable();
        });
        $timestamped('dialog_counters', fn (Blueprint $t) => $t->string('name'));
        $timestamped('npcs', function (Blueprint $t): void {
            $t->unsignedBigInteger('dialog_id')->nullable();
            $t->unsignedBigInteger('base_npc_id')->nullable();
            $t->boolean('auto_start_dialog')->default(false);
            $t->boolean('enabled')->default(true);
        });
        $timestamped('npc_locations', function (Blueprint $t): void {
            $t->unsignedBigInteger('npc_id');
            $t->unsignedBigInteger('map_id');
            $t->integer('x');
            $t->integer('y');
        });
        $timestamped('maps', function (Blueprint $t): void {
            $t->string('name');
            $t->boolean('is_internal')->default(false);
        });
        $timestamped('base_npcs', function (Blueprint $t): void {
            $t->string('name');
            $t->integer('lvl')->nullable();
            $t->string('src')->nullable();
            $t->string('rank')->nullable();
            $t->boolean('guaranteed_loot')->default(false);
        });
        $timestamped('base_npc_loots', function (Blueprint $t): void {
            $t->unsignedBigInteger('base_npc_id');
            $t->unsignedBigInteger('base_item_id');
            $t->boolean('destroy_on_level_gap')->default(true);
        });
        $timestamped('mob_species', fn (Blueprint $t) => $t->string('name'));
        $timestamped('base_items', function (Blueprint $t): void {
            $t->string('name');
            $t->string('src')->nullable();
            $t->json('attributes')->nullable();
            $t->integer('price')->default(0);
            $t->string('currency')->nullable();
            $t->softDeletes();
        });
    }
}
