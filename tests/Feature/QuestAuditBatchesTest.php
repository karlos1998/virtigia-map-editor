<?php

namespace Tests\Feature;

use App\Jobs\ProcessQuestAuditTask;
use App\Models\User;
use App\Models\WorldTemplate;
use App\Services\QuestSafety\AuditBatches;
use App\Services\QuestSafety\QuestAuditSettings;
use App\Services\QuestSafety\WorldLoader;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class QuestAuditBatchesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        config(['quest_safety.snapshot_page_rows.default' => 2, 'quest_safety.slice_states' => 2, 'quest_audit.job_budget_seconds' => 0]);
        WorldTemplate::query()->where('slug', 'retro')->update(['connection_name' => config('database.default')]);
        $world = require __DIR__.'/../Fixtures/quest-repair-world.php';
        $rows = array_fill_keys(WorldLoader::TABLES, []);
        $rows['quests'] = array_values($world['quests']);
        $rows['quest_steps'] = array_values($world['steps']);
        $rows['dialogs'] = [['id' => 1, 'name' => 'Alchemik']];
        foreach ($world['nodes'] as $node) {
            foreach ($node['options'] as $option) {
                $rows['dialog_node_options'][] = [...$option, 'node_id' => $node['id'], 'cooldown' => null];
            }
            unset($node['options']);
            $node['source_dialog_id'] = $node['dialog_id'];
            unset($node['dialog_id']);
            $rows['dialog_nodes'][] = [...$node, 'position' => ['x' => 0, 'y' => 0], 'shop_id' => null, 'hotel_id' => null];
        }
        foreach ($world['edges'] as $edge) {
            $rows['dialog_edges'][] = [...$edge, 'source_dialog_id' => 1];
        }
        foreach ($world['npcs'] as $npc) {
            $rows['base_npcs'][] = ['id' => $npc['base_npc_id'], ...$npc['base']];
            foreach ($npc['locations'] as $location) {
                $rows['npc_locations'][] = [...$location, 'npc_id' => $npc['id']];
            }
            unset($npc['locations'],$npc['base']);
            $rows['npcs'][] = [...$npc, 'enabled' => true];
        }
        foreach ($world['maps'] as $map) {
            $rows['maps'][] = ['id' => $map['id'], 'name' => $map['name'], 'x' => $map['width'], 'y' => $map['height'], 'col' => $map['collision'], 'respawn_point_id' => $map['respawn_point_id'], 'is_internal' => false, 'is_teleport_locked' => false];
        }
        foreach ([5, 50] as $id) {
            $rows['maps'][] = ['id' => $id, 'name' => 'Dodatkowa mapa', 'x' => 2, 'y' => 2, 'col' => '0000', 'respawn_point_id' => 1, 'is_internal' => false, 'is_teleport_locked' => false];
        }
        foreach ($world['items'] as $item) {
            $rows['base_items'][] = [...$item, 'deleted_at' => null];
        }
        foreach ($world['respawns'] as $id => $respawn) {
            $rows['respawn_points'][] = ['id' => $id, ...$respawn];
        }
        $rows['base_npc_mob_species'] = [['base_npc_id' => 1, 'mob_species_id' => 1], ['base_npc_id' => 1, 'mob_species_id' => 2], ['base_npc_id' => 1, 'mob_species_id' => 3]];
        foreach ($rows as $table => $records) {
            $keys = [];
            foreach ($records as $record) {
                $keys = [...$keys, ...array_keys($record)];
            }
            $keys = array_values(array_unique($keys));
            Schema::create($table, function (Blueprint $t) use ($keys, $table): void {
                if ($table !== 'base_npc_mob_species') {
                    $t->id();
                }
                foreach ($keys as $key) {
                    if ($key === 'id') {
                        continue;
                    }
                    $sample = str_ends_with($key, '_id') ? 0 : null;
                    foreach (['x', 'y'] as $integer) {
                        if ($integer === $key) {
                            $sample = 0;
                        }
                    }
                    if ($sample === 0) {
                        $t->unsignedBigInteger($key)->nullable();
                    } else {
                        $t->text($key)->nullable();
                    }
                }
                $t->timestamps();
            });
            foreach ($records as $record) {
                foreach ($record as &$value) {
                    if (is_array($value)) {
                        $value = json_encode($value, JSON_THROW_ON_ERROR);
                    } elseif (is_bool($value)) {
                        $value = $value ? 1 : 0;
                    }
                }
                unset($value);
                DB::table($table)->insert($record);
            }
        }
        (require database_path('migrations/remote/2026_12_09_164418_create_quest_safety_audit_tables.php'))->up();
        (require database_path('migrations/remote/2026_12_09_192656_add_quest_safety_change_sequence.php'))->up();
    }

    protected function tearDown(): void
    {
        (require database_path('migrations/remote/2026_12_09_192656_add_quest_safety_change_sequence.php'))->down();
        (require database_path('migrations/remote/2026_12_09_164418_create_quest_safety_audit_tables.php'))->down();
        foreach (array_reverse(WorldLoader::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    /** @return array<string, int> processed jobs per task kind */
    private function drain(int $limit = 1500): array
    {
        $service = app(AuditBatches::class);
        $processed = [];
        for ($i = 0; $i < $limit; $i++) {
            $next = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first();
            if ($next === null) {
                $service->recover();
                $next = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first();
                if ($next === null) {
                    break;
                }
            }
            $processed[$next->kind] = ($processed[$next->kind] ?? 0) + 1;
            $service->process($next->id, $next->token);
        }
        $this->assertLessThan($limit, $i, 'Pipeline did not settle.');

        return $processed;
    }

    public function test_job_budget_keeps_analysis_in_memory_with_fewer_jobs_and_the_same_report(): void
    {
        $service = app(AuditBatches::class);
        $service->startAudit('retro', null, true);
        $sliced = $this->drain();
        $slicedReport = json_decode(DB::table('quest_safety_reports')->value('report'), true, flags: JSON_THROW_ON_ERROR);
        DB::table('quest_safety_reports')->delete();
        DB::table('quest_safety_issues')->delete();

        config(['quest_audit.job_budget_seconds' => 60]);
        $service->startAudit('retro', null, true);
        $budgeted = $this->drain();
        $budgetedReport = json_decode(DB::table('quest_safety_reports')->value('report'), true, flags: JSON_THROW_ON_ERROR);

        $sliceJobs = ($sliced['analyze'] ?? 0) + ($sliced['analyze_profile'] ?? 0);
        $budgetJobs = ($budgeted['analyze'] ?? 0) + ($budgeted['analyze_profile'] ?? 0);
        $this->assertGreaterThan(0, $budgetJobs);
        $this->assertLessThan($sliceJobs, $budgetJobs, json_encode([$sliced, $budgeted]));
        $this->assertSame($slicedReport['status'], $budgetedReport['status']);
        $this->assertSame($slicedReport['metrics'], $budgetedReport['metrics']);
        $this->assertEqualsCanonicalizing(array_column($slicedReport['issues'], 'fingerprint'), array_column($budgetedReport['issues'], 'fingerprint'));
    }

    public function test_progress_counts_all_tasks_but_ships_only_a_bounded_list_with_failures_first(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $this->drain();
        $before = $service->progress($run->id)['total'];
        $now = now();
        DB::table('quest_audit_tasks')->insert(array_map(fn (int $i) => ['batch_id' => $run->id, 'task_key' => "extra:$i", 'kind' => 'analyze_profile', 'status' => $i === 79 ? 'failed' : 'completed', 'context' => '{}', 'error' => $i === 79 ? 'boom' : null, 'created_at' => $now, 'updated_at' => $now], range(0, 79)));

        $progress = $service->progress($run->id);

        $this->assertSame($before + 80, $progress['total']);
        $this->assertSame(1, $progress['failed']);
        $this->assertSame($before + 79, $progress['done']);
        $this->assertCount(50, $progress['tasks']);
        $this->assertSame('extra:79', $progress['tasks'][0]['task_key']);
        $this->assertArrayNotHasKey('context', $progress['tasks'][0]);
        $this->assertSame($before + 30, $progress['tasks_hidden']);
    }

    public function test_finished_and_stale_batches_release_their_working_parts(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $this->drain();
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $this->assertSame(0, DB::table('quest_audit_parts')->where('batch_id', $run->id)->count());

        DB::table('maps')->where('id', 50)->update(['col' => '0100']);
        $next = $service->startAudit('retro', null, true);
        $capturing = null;
        for ($i = 0; $i < 30; $i++) {
            $capturing = DB::table('quest_audit_batches')->where('kind', 'snapshot')->where('status', 'capturing')->value('id');
            if ($capturing !== null && DB::table('quest_audit_parts')->where('batch_id', $capturing)->exists()) {
                break;
            }
            $task = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first();
            $service->process($task->id, $task->token);
        }
        $this->assertNotNull($capturing);
        $this->assertGreaterThan(0, DB::table('quest_audit_parts')->where('batch_id', $capturing)->count());

        DB::table('maps')->where('id', 50)->update(['col' => '0010']);
        $service->recover();
        $this->assertSame('stale', DB::table('quest_audit_batches')->where('id', $capturing)->value('status'));
        $this->assertSame(0, DB::table('quest_audit_parts')->where('batch_id', $capturing)->count());
        $this->assertSame('stale', $service->progress($next->id)['status']);
    }

    public function test_prune_drops_superseded_snapshots_after_an_hour_but_keeps_latest_and_history_readable(): void
    {
        $service = app(AuditBatches::class);
        $first = $service->startAudit('retro', null, true);
        $this->drain();
        $this->travel(1)->minutes();
        DB::table('maps')->where('id', 50)->update(['col' => '0100']);
        $second = $service->startAudit('retro', null, true);
        $this->drain();
        $snapshots = DB::table('quest_audit_batches')->where('kind', 'snapshot')->where('status', 'ready')->orderBy('created_at')->pluck('id');
        $this->assertCount(2, $snapshots);

        $this->assertSame([$second->id], array_column($service->latest('retro'), 'id'));

        $service->prune();
        $this->assertSame([$second->id], DB::table('quest_audit_batches')->where('kind', 'audit')->pluck('id')->all(), 'A superseded audit is dropped at once.');
        $this->assertSame(2, DB::table('quest_audit_batches')->where('kind', 'snapshot')->count());

        $this->travel(2)->hours();
        $service->prune();
        $this->assertSame([$snapshots[1]], DB::table('quest_audit_batches')->where('kind', 'snapshot')->pluck('id')->all());
        $this->assertSame(0, DB::table('quest_audit_parts')->where('batch_id', $snapshots[0])->count());
        $this->assertGreaterThan(0, DB::table('quest_audit_parts')->where('batch_id', $snapshots[1])->count());
        $this->assertSame('ready', $service->latest('retro')[0]['snapshot']['status']);

        $this->travel(2)->days();
        $service->prune();
        $this->assertSame([$second->id], DB::table('quest_audit_batches')->where('kind', 'audit')->pluck('id')->all(), 'The current audit stays readable.');
        $this->assertSame([$snapshots[1]], DB::table('quest_audit_batches')->where('kind', 'snapshot')->pluck('id')->all());
    }

    public function test_an_invalidated_audit_never_hides_the_current_one(): void
    {
        $service = app(AuditBatches::class);
        $current = $service->startAudit('retro', null, true);
        $this->drain();
        $this->travel(1)->minutes();
        $newer = $service->startAudit('retro', null, true);
        DB::table('quest_audit_batches')->where('id', $newer->id)->update(['status' => 'stale']);

        $this->assertSame([$current->id], array_column($service->latest('retro'), 'id'));
        $service->prune();
        $this->assertSame([$current->id], DB::table('quest_audit_batches')->where('kind', 'audit')->pluck('id')->all());
    }

    public function test_paged_snapshot_verification_lazy_geometry_and_resumable_audit_complete_with_exact_progress(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $this->drain();
        $progress = $service->progress($run->id);
        $this->assertSame('completed', $progress['status'], json_encode($progress));
        $this->assertSame($progress['total'], $progress['done']);
        $snapshot = DB::table('quest_audit_batches')->where('kind', 'snapshot')->first();
        $this->assertSame('ready', $snapshot->status);
        $this->assertSame(2, DB::table('quest_audit_parts')->where('batch_id', $snapshot->id)->where('part_key', 'table:maps')->count());
        $this->assertSame(2, DB::table('quest_audit_parts')->where('batch_id', $snapshot->id)->where('part_key', 'table:base_npc_mob_species')->count());
        $world = app(WorldLoader::class)->load(DB::connection());
        $this->assertNull($world->data['maps'][1]['collision']);
        $this->assertSame('000000000', $world->map(1)['collision']);
        $this->assertSame('0000', $world->map(50)['collision']);
        $this->assertDatabaseCount('quest_safety_reports', 1);
        $this->assertSame(0, DB::table('quest_audit_parts')->where('part_key', 'like', 'checkpoint:%')->count());
        $this->assertNotContains('failed', DB::table('quest_audit_tasks')->pluck('status')->all());
    }

    public function test_profile_jobs_use_only_the_saved_scope_and_parent_waits_for_all_results(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        for ($i = 0; $i < 300; $i++) {
            $next = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first();
            $this->assertNotNull($next);
            $service->process($next->id, $next->token);
            if (DB::table('quest_audit_tasks')->where('kind', 'analyze_profile')->exists()) {
                break;
            }
        }
        $parent = DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('kind', 'analyze')->first();
        $this->assertSame('blocked', $parent->status);
        $this->assertSame(1, DB::table('quest_audit_tasks')->where('kind', 'analyze_profile')->count());
        $this->assertDatabaseCount('quest_safety_reports', 0);
        $loader = \Mockery::mock(WorldLoader::class);
        $loader->shouldNotReceive('compact');
        $loader->shouldNotReceive('normalize');
        $this->app->instance(\App\Services\QuestSafety\SnapshotRepository::class, new \App\Services\QuestSafety\SnapshotRepository($loader));
        $this->app->forgetInstance(AuditBatches::class);
        $this->drain();
        $this->assertSame('completed', app(AuditBatches::class)->progress($run->id)['status']);
        $this->assertDatabaseCount('quest_safety_reports', 1);
        $this->assertSame(1, DB::table('quest_audit_tasks')->where('kind', 'analyze_profile')->where('status', 'completed')->count());
    }

    public function test_quest_without_steps_publishes_its_problem_instead_of_waiting_for_nonexistent_profiles(): void
    {
        DB::table('quest_steps')->delete();
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $this->drain();
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $this->assertDatabaseCount('quest_safety_reports', 1);
        $this->assertSame(0, DB::table('quest_audit_tasks')->where('kind', 'analyze_profile')->count());
    }

    public function test_raw_sql_edit_invalidates_a_partially_captured_snapshot_and_a_new_run_can_recover(): void
    {
        config(['quest_audit.max_in_flight' => count(WorldLoader::TABLES)]);
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $prepare = DB::table('quest_audit_tasks')->where('task_key', 'prepare')->first();
        $service->process($prepare->id, $prepare->token);
        $snapshot = DB::table('quest_audit_batches')->where('kind', 'snapshot')->first();
        $page = DB::table('quest_audit_tasks')->where('batch_id', $snapshot->id)->where('task_key', 'read:maps')->first();
        $service->process($page->id, $page->token);
        DB::table('maps')->where('id', 50)->update(['col' => '0010']);
        $this->assertGreaterThan(0, (int) DB::table('quest_safety_state')->value('change_sequence'));
        $this->drain();
        $service->advance($run->id);
        $this->assertSame('stale', DB::table('quest_audit_batches')->where('id', $snapshot->id)->value('status'));
        $this->assertDatabaseCount('quest_safety_reports', 0);
        $next = $service->startAudit('retro', null, true);
        $this->drain();
        $this->assertSame('completed', $service->progress($next->id)['status']);
        $this->assertSame('0010', app(WorldLoader::class)->load(DB::connection())->map(50)['collision']);
    }

    public function test_expired_worker_and_lost_dispatch_resume_without_repeating_committed_pages_or_accepting_old_tokens(): void
    {
        config(['quest_audit.max_in_flight' => count(WorldLoader::TABLES)]);
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $prepare = DB::table('quest_audit_tasks')->where('task_key', 'prepare')->first();
        $service->process($prepare->id, $prepare->token);
        $task = DB::table('quest_audit_tasks')->where('task_key', 'read:maps')->first();
        $service->process($task->id, $task->token);
        $queued = DB::table('quest_audit_tasks')->find($task->id);
        $oldToken = $queued->token;
        DB::table('quest_audit_tasks')->where('id', $task->id)->update(['status' => 'running', 'lease_until' => now()->subSecond(), 'attempts' => 1]);
        $service->recover();
        $resumed = DB::table('quest_audit_tasks')->find($task->id);
        $this->assertNotSame($oldToken, $resumed->token);
        $parts = DB::table('quest_audit_parts')->where('part_key', 'table:maps')->count();
        $service->process($task->id, $oldToken);
        $this->assertSame($parts, DB::table('quest_audit_parts')->where('part_key', 'table:maps')->count());
        DB::table('quest_audit_tasks')->where('id', $task->id)->update(['dispatched_at' => now()->subMinutes(6)]);
        $service->recover();
        $this->drain();
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $this->assertSame(2, DB::table('quest_audit_parts')->where('part_key', 'table:maps')->count());
    }

    public function test_snapshot_hash_changes_for_same_count_and_timestamp_edits_and_duplicates_reuse_active_batch(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $this->assertSame($run->id, $service->startAudit('retro', null, true)->id);
        $this->drain();
        $before = DB::table('quest_safety_state')->value('source_hash');
        DB::table('maps')->where('id', 50)->update(['col' => '0100']);
        $service->startAudit('retro', null, true);
        $this->drain();
        $this->assertNotSame($before, DB::table('quest_safety_state')->value('source_hash'));
    }

    public function test_quest_and_dialog_lists_receive_the_switch_even_on_partial_table_reloads(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['roles' => ['game_master']]))->withSession(['world' => 'retro']);
        foreach (['quests' => 'Quest/Index', 'dialogs' => 'Dialog/Index'] as $table => $component) {
            QuestAuditSettings::setEnabled(true);
            $this->get(route($table.'.index'))->assertInertia(fn (Assert $page) => $page
                ->component($component)->where('questAnalysisEnabled', true));

            QuestAuditSettings::setEnabled(false);
            $this->get(route($table.'.index'), [
                'X-Inertia-Partial-Component' => $component, 'X-Inertia-Partial-Data' => $table,
            ])->assertInertia(fn (Assert $page) => $page
                ->component($component)->where('questAnalysisEnabled', false)->missing('safetySummary'));
        }
    }

    public function test_disabling_analysis_pauses_queued_work_until_recovery_with_a_new_token(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $job = Queue::pushed(ProcessQuestAuditTask::class)->sole();
        QuestAuditSettings::setEnabled(false);

        $service->process($job->taskId, fake()->uuid());
        $this->assertDatabaseHas('quest_audit_tasks', ['id' => $job->taskId, 'status' => 'queued', 'token' => $job->token]);
        $job->handle($service);
        $this->assertDatabaseHas('quest_audit_tasks', ['id' => $job->taskId, 'status' => 'pending', 'token' => null, 'attempts' => 0]);

        DB::enableQueryLog();
        $service->recover();
        $service->dispatch();
        $service->resume($run->id, true);
        $service->advance($run->id);
        DB::disableQueryLog();
        $this->assertSame([], DB::getQueryLog());
        Queue::assertPushed(ProcessQuestAuditTask::class, 1);
        $this->assertDatabaseCount('quest_audit_batches', 1);
        $this->assertDatabaseCount('quest_safety_reports', 0);

        QuestAuditSettings::setEnabled(true);
        $service->recover();
        Queue::assertPushed(ProcessQuestAuditTask::class, fn (ProcessQuestAuditTask $next): bool => $next->taskId === $job->taskId && $next->token !== $job->token);
        $this->drain();
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $this->assertDatabaseCount('quest_safety_reports', 1);
    }

    public function test_failed_work_can_be_retried_manually_and_worker_timeout_is_below_lease_and_redis_retry(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $task = DB::table('quest_audit_tasks')->first();
        $service->fail($task->id, $task->token, 'Błąd do naprawy', false);
        $this->assertSame('failed', $service->progress($run->id)['status']);
        $service->resume($run->id, true);
        $this->drain();
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $job = new \App\Jobs\ProcessQuestAuditTask(1, 'token');
        $this->assertLessThan(75, $job->timeout);
        $this->assertGreaterThan(75, config('queue.connections.quest-audits.retry_after'));
    }

    public function test_failed_batch_stops_running_its_remaining_tasks_until_resumed_manually(): void
    {
        $service = app(AuditBatches::class);
        $audit = $service->startAudit('retro', null, true);
        // The snapshot capture is the stage that fans out into parallel tasks.
        $prepare = DB::table('quest_audit_tasks')->where('task_key', 'prepare')->first();
        $service->process($prepare->id, $prepare->token);
        $run = DB::table('quest_audit_batches')->where('kind', 'snapshot')->value('id');
        $queued = fn () => DB::table('quest_audit_tasks')->where('batch_id', $run)->where('status', 'queued');
        $this->assertGreaterThanOrEqual(2, $queued()->count());
        $broken = $queued()->orderBy('id')->first();
        $service->fail($broken->id, $broken->token, 'Allowed memory size exhausted', false);
        $this->assertSame('failed', $service->progress($run)['status']);
        $delivered = $queued()->get();
        $this->assertNotEmpty($delivered);
        foreach ($delivered as $task) {
            $service->process($task->id, $task->token);
        }
        $service->recover();
        $this->assertSame(0, DB::table('quest_audit_tasks')->where('batch_id', $run)->whereIn('status', ['queued', 'running'])->count(), 'A failed batch keeps no worker busy.');
        $this->assertSame(0, DB::table('quest_audit_tasks')->whereIn('id', $delivered->pluck('id'))->where('status', 'completed')->count());
        $service->resume($run, true);
        $this->drain();
        $this->assertSame('ready', $service->progress($run)['status']);
        $this->assertSame('completed', $service->progress($audit->id)['status']);
    }

    public function test_dispatcher_keeps_only_a_small_window_queued_so_backlog_never_outlives_the_requeue_timeout(): void
    {
        config(['quest_audit.max_in_flight' => 2]);
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $peak = 0;
        for ($i = 0; $i < 1500; $i++) {
            $peak = max($peak, DB::table('quest_audit_tasks')->whereIn('status', ['queued', 'running'])->count());
            $next = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first();
            if ($next === null) {
                $service->recover();
                $next = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first();
                if ($next === null) {
                    break;
                }
            }
            $service->process($next->id, $next->token);
        }
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $this->assertSame(2, $peak);
    }

    public function test_real_repair_draft_uses_separate_before_after_tasks_and_applies_through_guarded_mcp_path(): void
    {
        $service = app(AuditBatches::class);
        $service->startAudit('retro', null, true);
        $this->drain();
        $issue = DB::table('quest_safety_issues')->where('code', 'unrecoverable_interruption')->first();
        $this->assertNotNull($issue, json_encode(DB::table('quest_safety_reports')->get()));
        $user = \App\Models\User::factory()->create(['roles' => ['admin'], 'permissions' => ['world.write']]);
        $workflow = app(\App\Services\QuestSafety\RepairWorkflow::class);
        $plan = $workflow->create($user, 'retro', $issue->id);
        $plan = $workflow->requestSimulation($user, $plan, $plan->revision, ['atomic-exchange']);
        $workflow->simulate($plan->id, $plan->revision);
        $repair = DB::table('quest_audit_batches')->where('kind', 'repair')->first();
        $this->drain();
        $plan->refresh();
        $this->assertSame('review', $plan->status, json_encode($service->progress($repair->id)));
        $this->assertTrue($plan->simulation['ready']);
        $keys = DB::table('quest_audit_tasks')->where('batch_id', $repair->id)->pluck('task_key')->all();
        $this->assertContains('before:1', $keys);
        $this->assertContains('after:1', $keys);
        $this->assertSame([], $plan->simulation['unchecked_quest_ids']);
        $plan = $workflow->approve($user, $plan, $plan->revision, true, 'Sprawdzono wariant.');
        $workflow->apply($user, $plan, $plan->revision);
        $this->assertSame('applied', $plan->fresh()->status);
        $source = json_decode(DB::table('dialog_node_options')->where('id', 4)->value('rules'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($source['items']['consume']);
        $this->assertTrue((bool) DB::table('quest_safety_state')->value('is_dirty'));
    }

    public function test_repair_includes_all_shared_quests_beyond_the_previous_four_quest_limit(): void
    {
        foreach (range(2, 6) as $quest) {
            DB::table('quests')->insert(['id' => $quest, 'name' => 'Współdzielony '.$quest]);
            DB::table('quest_steps')->insert(['id' => 100 + $quest, 'quest_id' => $quest, 'visible_in_quest_list' => 0]);
            DB::table('dialog_nodes')->insert(['id' => 100 + $quest, 'source_dialog_id' => 1, 'type' => 'special', 'content' => 'Zakończenie', 'action_data' => '[]', 'additional_actions' => json_encode(['setQuestStep' => ['value' => 100 + $quest]], JSON_THROW_ON_ERROR), 'position' => '{"x":0,"y":0}']);
        }
        $service = app(AuditBatches::class);
        $service->startAudit('retro', 1, true);
        $this->drain();
        $issue = DB::table('quest_safety_issues')->where('code', 'unrecoverable_interruption')->first();
        $user = \App\Models\User::factory()->create(['roles' => ['admin'], 'permissions' => ['world.write']]);
        $workflow = app(\App\Services\QuestSafety\RepairWorkflow::class);
        $plan = $workflow->create($user, 'retro', $issue->id);
        $plan = $workflow->requestSimulation($user, $plan, $plan->revision, ['atomic-exchange']);
        $workflow->simulate($plan->id, $plan->revision);
        $this->drain();
        $run = DB::table('quest_audit_batches')->where('kind', 'repair')->first();
        $this->assertSame(12, DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('kind', 'analyze')->count());
        $this->assertSame(6, DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('kind', 'repair_compare')->where('status', 'completed')->count());
        $this->assertCount(6, $plan->fresh()->simulation['comparison']);
        $this->assertSame([], $plan->fresh()->simulation['unchecked_quest_ids']);
    }

    public function test_replaced_world_epoch_invalidates_snapshot_even_when_sequence_is_unchanged(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $task = DB::table('quest_audit_tasks')->where('batch_id', $run->id)->first();
        $service->process($task->id, $task->token);
        DB::table('quest_safety_state')->update(['world_epoch' => (string) \Illuminate\Support\Str::uuid()]);
        $this->drain();
        $this->assertSame('stale', $service->progress($run->id)['status']);
        $this->assertDatabaseCount('quest_safety_reports', 0);
    }

    public function test_expired_worker_cannot_publish_report_even_if_its_calculation_finishes(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $this->partialMock(\App\Services\QuestSafety\QuestSafetyService::class, function (\Mockery\MockInterface $mock): void {
            $mock->shouldReceive('withMaps')->once()->andReturnUsing(function ($world, array $report): array {
                DB::table('quest_audit_tasks')->where('kind', 'analyze')->where('status', 'running')->update(['lease_until' => now()->subSecond()]);

                return $report;
            });
            $mock->shouldNotReceive('persist');
        });
        while ($task = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first()) {
            $service->process($task->id, $task->token);
        }
        $this->assertDatabaseCount('quest_safety_reports', 0);
        $this->assertSame('running', DB::table('quest_audit_tasks')->where('kind', 'analyze')->value('status'));
        app()->forgetInstance(\App\Services\QuestSafety\QuestSafetyService::class);
        $service->recover();
        $this->drain();
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $this->assertDatabaseCount('quest_safety_reports', 1);
    }

    public function test_progress_and_resume_are_authenticated_and_scoped_to_selected_world(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro', null, true);
        $this->get(route('quest-audit-batches.progress', $run->id))->assertRedirect(route('login'));
        $this->actingAs(\App\Models\User::factory()->create(['roles' => ['admin'], 'permissions' => ['world.write']]))->withSession(['world' => 'retro']);
        $this->get(route('quest-audit-batches.progress', $run->id))->assertOk()->assertJsonPath('done', 0)->assertJsonPath('total', 1);
        $task = DB::table('quest_audit_tasks')->first();
        $service->fail($task->id, $task->token, 'Błąd testowy', false);
        $this->post(route('quest-audit-batches.resume', $run->id))->assertRedirect();
        $this->assertSame('queued', DB::table('quest_audit_tasks')->find($task->id)->status);
        $this->withSession(['world' => 'classic'])->get(route('quest-audit-batches.progress', $run->id))->assertNotFound();
        $this->post(route('quest-audit-batches.resume', $run->id))->assertNotFound();
    }

    public function test_corrupted_checkpoint_is_rejected_without_using_partial_data(): void
    {
        $run = app(AuditBatches::class)->startAudit('retro', null, true);
        $snapshots = app(\App\Services\QuestSafety\SnapshotRepository::class);
        $snapshots->write($run->id, 'checkpoint:test', ['queue' => [1, 2, 3]]);
        DB::table('quest_audit_parts')->where('part_key', 'checkpoint:test')->update(['payload' => 'corrupted']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $snapshots->read($run->id, 'checkpoint:test');
    }

    public function test_oversized_checkpoint_does_not_replace_the_last_good_checkpoint(): void
    {
        $run = app(AuditBatches::class)->startAudit('retro', null, true);
        $snapshots = app(\App\Services\QuestSafety\SnapshotRepository::class);
        $snapshots->write($run->id, 'checkpoint:test', ['head' => 3]);
        config(['quest_safety.checkpoint_unpacked_bytes' => 50]);
        try {
            $snapshots->write($run->id, 'checkpoint:test', ['large' => str_repeat('x', 100)]);
            $this->fail('Oversized checkpoint was accepted.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame(['head' => 3], $snapshots->read($run->id, 'checkpoint:test'));
        }
    }

    public function test_ready_snapshot_is_republished_after_interrupted_remote_metadata_commit(): void
    {
        $service = app(AuditBatches::class);
        $service->startAudit('retro', null, true);
        $this->drain();
        $hash = DB::table('quest_safety_state')->value('source_hash');
        DB::table('quest_safety_state')->update(['source_hash' => str_repeat('0', 64), 'is_dirty' => true]);
        $run = $service->startAudit('retro', null, true);
        $this->drain();
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $this->assertSame(1, DB::table('quest_audit_batches')->where('kind', 'snapshot')->count());
        $this->assertSame($hash, DB::table('quest_safety_state')->value('source_hash'));
        $this->assertFalse((bool) DB::table('quest_safety_state')->value('is_dirty'));
    }

    private function addIndependentQuest(): void
    {
        DB::table('quests')->insert(['id' => 2, 'name' => 'Niezależne zadanie']);
        foreach (DB::table('quest_steps')->where('quest_id', 1)->get() as $row) {
            DB::table('quest_steps')->insert([...(array) $row, 'id' => $row->id + 100, 'quest_id' => 2]);
        }
        DB::table('dialogs')->insert(['id' => 2, 'name' => 'Drugi NPC']);
        foreach (DB::table('dialog_nodes')->where('source_dialog_id', 1)->get() as $row) {
            $values = (array) $row;
            foreach (['action_data', 'additional_actions'] as $field) {
                $values[$field] = str_replace(['"value":10', '"value":20', '[100]'], ['"value":110', '"value":120', '[200]'], $values[$field] ?? 'null');
            }
            DB::table('dialog_nodes')->insert([...$values, 'id' => $row->id + 1000, 'source_dialog_id' => 2]);
        }
        foreach (DB::table('dialog_node_options')->where('node_id', '<', 1000)->get() as $row) {
            DB::table('dialog_node_options')->insert([...(array) $row, 'id' => $row->id + 1000, 'node_id' => $row->node_id + 1000, 'rules' => str_replace(['q-1', 's-10', 's-20', '[100]'], ['q-2', 's-110', 's-120', '[200]'], $row->rules ?? 'null')]);
        }
        foreach (DB::table('dialog_edges')->where('source_dialog_id', 1)->get() as $row) {
            DB::table('dialog_edges')->insert([...(array) $row, 'id' => $row->id + 1000, 'source_dialog_id' => 2, 'source_node_id' => $row->source_node_id === null ? null : $row->source_node_id + 1000, 'target_node_id' => $row->target_node_id + 1000, 'source_option_id' => $row->source_option_id === null ? null : $row->source_option_id + 1000, 'rules' => str_replace(['q-1', 's-10', 's-20'], ['q-2', 's-110', 's-120'], $row->rules ?? 'null')]);
        }
        DB::table('base_npcs')->insert([...(array) DB::table('base_npcs')->first(), 'id' => 2, 'name' => 'Drugi']);
        DB::table('npcs')->insert([...(array) DB::table('npcs')->first(), 'id' => 2, 'base_npc_id' => 2, 'dialog_id' => 2]);
        DB::table('npc_locations')->insert(['id' => 2, 'npc_id' => 2, 'map_id' => 5, 'x' => 1, 'y' => 1]);
        DB::table('respawn_points')->insert(['id' => 2, 'map_id' => 5, 'x' => 0, 'y' => 1]);
        DB::table('maps')->where('id', 5)->update(['respawn_point_id' => 2]);
        DB::table('base_items')->insert([...(array) DB::table('base_items')->first(), 'id' => 200, 'name' => 'Drugi składnik']);
    }

    public function test_incremental_planner_only_analyzes_affected_quests_and_rebases_unchanged_reports(): void
    {
        $this->addIndependentQuest();
        $service = app(AuditBatches::class);
        $service->startAudit('retro');
        $this->drain();
        $this->assertDatabaseCount('quest_safety_reports', 2);
        $cases = [
            ['maps', 50, ['col' => '0100'], []],
            ['dialog_node_options', 4, ['label' => 'Zmiana pierwszego dialogu'], [1]],
            ['maps', 5, ['col' => '0100'], [2]],
            ['base_npcs', 2, ['name' => 'Nowa nazwa drugiego NPC'], [2]],
            ['base_items', 200, ['category' => 'neutral'], [2]],
        ];
        foreach ($cases as [$table, $id, $values, $expected]) {
            DB::table($table)->where('id', $id)->update($values);
            $run = $service->startAudit('retro');
            $this->drain();
            $this->assertSame('completed', $service->progress($run->id)['status']);
            $actual = DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('kind', 'analyze')->get()->map(fn ($task) => json_decode($task->context, true)['quest_id'])->sort()->values()->all();
            $this->assertSame($expected, $actual, $table.':'.$id);
            $this->assertSame([DB::table('quest_safety_state')->value('source_hash')], DB::table('quest_safety_reports')->pluck('source_hash')->unique()->values()->all());
        }
        $run = $service->startAudit('retro');
        $this->drain();
        $this->assertSame(0, DB::table('quest_audit_tasks')->where('batch_id', $run->id)->where('kind', 'analyze')->count());
    }

    public function test_unrelated_edit_does_not_cancel_in_flight_analysis_and_next_scan_reuses_result(): void
    {
        $service = app(AuditBatches::class);
        $run = $service->startAudit('retro');
        for ($i = 0; $i < 300; $i++) {
            $next = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first();
            $this->assertNotNull($next);
            if ($next->kind === 'analyze') {
                break;
            }
            $service->process($next->id, $next->token);
        }
        DB::table('maps')->where('id', 50)->update(['col' => '0100']);
        $this->drain();
        $this->assertSame('completed', $service->progress($run->id)['status']);
        $this->assertDatabaseCount('quest_safety_reports', 1);
        $next = $service->startAudit('retro');
        $this->drain();
        $this->assertSame(0, DB::table('quest_audit_tasks')->where('batch_id', $next->id)->where('kind', 'analyze')->count());
    }

    public function test_late_old_report_and_duplicate_partial_result_cannot_overwrite_newer_or_complete_report(): void
    {
        $batches = app(AuditBatches::class);
        $batches->startAudit('retro');
        $this->drain();
        $old = DB::table('quest_safety_reports')->first();
        $oldReport = json_decode($old->report, true, flags: JSON_THROW_ON_ERROR);
        $provenanceKeys = array_flip(['dependency_hash', 'dependencies', 'source_sequence', 'world_epoch']);
        DB::table('maps')->where('id', 50)->update(['col' => '0100']);
        $batches->startAudit('retro');
        $this->drain();
        $current = DB::table('quest_safety_reports')->first();
        $service = app(\App\Services\QuestSafety\QuestSafetyService::class);
        $this->assertTrue($service->persist(DB::connection(), 1, $old->source_hash, $old->config_hash, [1], $oldReport, array_intersect_key($oldReport, $provenanceKeys)));
        $this->assertSame($current->source_hash, DB::table('quest_safety_reports')->value('source_hash'));
        $report = json_decode($current->report, true, flags: JSON_THROW_ON_ERROR);
        $provenance = array_intersect_key($report, $provenanceKeys);
        $service->persist(DB::connection(), 1, $current->source_hash, $current->config_hash, [1], [...$report, 'complete' => true], $provenance);
        $service->persist(DB::connection(), 1, $current->source_hash, $current->config_hash, [1], [...$report, 'complete' => false], $provenance);
        $this->assertTrue(json_decode(DB::table('quest_safety_reports')->value('report'), true)['complete']);
    }
}
