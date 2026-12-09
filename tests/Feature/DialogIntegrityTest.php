<?php

namespace Tests\Feature;

use App\Jobs\RefreshDialogIntegrityJob;
use App\Models\Dialog;
use App\Models\DynamicModel;
use App\Models\Quest;
use App\Models\User;
use App\Models\WorldTemplate;
use App\Services\DialogIntegrityService;
use App\Services\WorldTemplateConnectionResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DialogIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DynamicModel::setGlobalConnection(config('database.default'));
        WorldTemplate::query()->where('slug', 'retro')->update(['connection_name' => config('database.default')]);
        Schema::create('dialogs', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('dialog_nodes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('source_dialog_id');
            $table->string('type');
            $table->text('content')->nullable();
            $table->json('additional_actions')->nullable();
        });
        Schema::create('dialog_node_options', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('node_id');
            $table->string('label')->nullable();
            $table->json('rules')->nullable();
            $table->json('additional_actions')->nullable();
        });
        Schema::create('dialog_edges', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('source_dialog_id');
            $table->unsignedBigInteger('source_node_id')->nullable();
            $table->unsignedBigInteger('source_option_id')->nullable();
            $table->unsignedBigInteger('target_node_id');
            $table->json('rules')->nullable();
        });
        Schema::create('quests', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('quest_steps', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('quest_id');
        });
        Schema::create('base_items', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        (require database_path('migrations/remote/2026_12_09_155035_create_dialog_integrity_reports_table.php'))->up();
        DB::table('quests')->insert([['id' => 11, 'name' => 'Portal'], ['id' => 12, 'name' => 'Inny quest']]);
        DB::table('quest_steps')->insert([['id' => 52, 'quest_id' => 11], ['id' => 53, 'quest_id' => 11]]);
        DB::table('dialogs')->insert([['id' => 252, 'name' => 'Nitrus'], ['id' => 999, 'name' => 'Bez wymian']]);
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/dialog-252-integrity.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixture['nodes'] as $node) {
            DB::table('dialog_nodes')->insert(['id' => $node['id'], 'source_dialog_id' => 252, 'type' => $node['type'], 'content' => $node['content'] ?? null, 'additional_actions' => json_encode($node['additional_actions'])]);
            foreach ($node['options'] as $option) {
                DB::table('dialog_node_options')->insert(['id' => $option['id'], 'node_id' => $node['id'], 'label' => $option['label'], 'rules' => json_encode($option['rules']), 'additional_actions' => json_encode($option['additional_actions'])]);
            }
        }
        foreach ($fixture['edges'] as $edge) {
            DB::table('dialog_edges')->insert(['id' => $edge['id'], 'source_dialog_id' => 252, 'source_node_id' => $edge['source_node_id'], 'source_option_id' => $edge['source_option_id'], 'target_node_id' => $edge['target_node_id'], 'rules' => json_encode($edge['rules'])]);
        }
        DB::table('dialog_nodes')->insert(['id' => 9999, 'source_dialog_id' => 999, 'type' => 'start']);
        DB::table('base_items')->insert(['id' => 24164, 'name' => 'Żądło wywerny']);
    }

    protected function tearDown(): void
    {
        DynamicModel::clearGlobalConnection();
        Schema::dropIfExists('dialog_integrity_reports');
        foreach (['dialog_edges', 'dialog_node_options', 'dialog_nodes', 'dialogs', 'quest_steps', 'quests', 'base_items'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_reports_are_derived_incrementally_with_item_names_and_quest_associations_and_removed_after_repair(): void
    {
        $service = app(DialogIntegrityService::class);
        $this->assertSame(2, $service->refresh(DB::connection()));
        $this->assertSame(0, $service->refresh(DB::connection()));
        $report = $service->inspect(DB::connection(), questId: 11);
        $this->assertSame([11], $report['reports'][0]['issues'][0]['quest_ids']);
        $this->assertSame('Żądło wywerny', $report['item_names'][24164]);
        $this->assertSame(1, $service->summary(DB::connection(), true)[11]['count']);
        DB::table('dialog_nodes')->where('id', 2068)->update(['additional_actions' => json_encode(['setQuestStep' => ['value' => 54]])]);
        $this->assertSame(1, $service->refresh(DB::connection()));
        $this->assertSame(0, $service->summary(DB::connection(), true)[11]['count']);
        $this->assertSame(5, DB::table('dialog_nodes')->where('source_dialog_id', 252)->count());
    }

    public function test_lists_can_filter_warnings_pending_and_incomplete_without_confusing_unchecked_with_clean(): void
    {
        $service = app(DialogIntegrityService::class);
        $query = Dialog::query();
        $service->filter($query, false, 'pending');
        $this->assertEqualsCanonicalizing([252, 999], $query->pluck('id')->all());
        $service->refresh(DB::connection());
        $query = Dialog::query();
        $service->filter($query, false, 'issues');
        $this->assertSame([252], $query->pluck('id')->all());
        $query = Quest::query();
        $service->filter($query, true, 'issues');
        $this->assertSame([11], $query->pluck('id')->all());
        $query = Quest::query();
        $service->filter($query, true, 'pending');
        $this->assertSame([12], $query->pluck('id')->all());
        DB::table('dialog_integrity_reports')->where('dialog_id', 252)->update(['complete' => false]);
        $query = Dialog::query();
        $service->filter($query, false, 'incomplete');
        $this->assertSame([252], $query->pluck('id')->all());
    }

    public function test_deleted_dialogs_and_absent_schema_do_not_leave_false_healthy_reports(): void
    {
        $service = app(DialogIntegrityService::class);
        $service->refresh(DB::connection());
        DB::table('dialogs')->where('id', 999)->delete();
        $service->refresh(DB::connection());
        $this->assertDatabaseCount('dialog_integrity_reports', 1);
        Schema::drop('dialog_integrity_reports');
        $this->assertFalse($service->inspect(DB::connection())['available']);
        $this->assertSame(0, $service->refresh(DB::connection()));
    }

    public function test_refresh_is_authorized_and_enqueues_the_selected_world_without_touching_game_content(): void
    {
        Queue::fake();
        $this->post(route('dialog-integrity.refresh'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['roles' => ['admin'], 'permissions' => ['world.write']]))->withSession(['world' => 'retro']);
        $this->from(route('dialogs.index'))->post(route('dialog-integrity.refresh'))->assertRedirect(route('dialogs.index'));
        Queue::assertPushed(RefreshDialogIntegrityJob::class, fn ($job) => $job->world === 'retro');
        $this->assertDatabaseCount('dialog_integrity_reports', 0);
        $this->from(route('dialogs.show', 252))->post(route('dialogs.integrity.refresh', 252))->assertRedirect(route('dialogs.show', 252));
        $this->assertDatabaseCount('dialog_integrity_reports', 1);
    }

    public function test_shared_dialog_does_not_assign_a_scoped_warning_to_an_unrelated_quest(): void
    {
        DB::table('dialog_node_options')->where('id', 3356)->update(['rules' => json_encode(['questStep' => ['value' => ['q-12']]])]);
        $service = app(DialogIntegrityService::class);
        $service->refresh(DB::connection());
        $this->assertSame(1, $service->summary(DB::connection(), true)[11]['count']);
        $this->assertSame(0, $service->summary(DB::connection(), true)[12]['count']);
        $query = Quest::query();
        $service->filter($query, true, 'issues');
        $this->assertSame([11], $query->pluck('id')->all());
        $this->assertSame([], $service->inspect(DB::connection(), questId: 12)['reports'][0]['issues']);
    }

    public function test_background_job_uses_the_world_resolver_instead_of_global_model_state(): void
    {
        $resolver = $this->createMock(WorldTemplateConnectionResolver::class);
        $resolver->expects($this->once())->method('connectionNameFor')->with('retro')->willReturn(config('database.default'));
        (new RefreshDialogIntegrityJob('retro'))->handle(app(DialogIntegrityService::class), $resolver);
        $this->assertDatabaseCount('dialog_integrity_reports', 2);
    }

    public function test_refresh_command_generates_reports_for_the_selected_world(): void
    {
        $resolver = $this->partialMock(WorldTemplateConnectionResolver::class);
        $resolver->shouldReceive('connectionNameFor')->with('retro')->once()->andReturn(config('database.default'));
        $this->artisan('dialog-integrity:refresh', ['world' => 'retro'])
            ->expectsOutputToContain('zmienionych raportów: 2')->assertSuccessful();
        $this->assertDatabaseCount('dialog_integrity_reports', 2);
    }
}
