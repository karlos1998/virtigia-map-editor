<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeQuestSafety;
use App\Jobs\PlanQuestSafetyAudit;
use App\Models\User;
use App\Models\WorldTemplate;
use App\Services\QuestSafety\QuestAuditSettings;
use App\Services\QuestSafety\QuestSafetyAnalyzer;
use App\Services\QuestSafety\QuestSafetyService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class QuestSafetyPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        WorldTemplate::query()->where('slug', 'retro')->update(['connection_name' => config('database.default')]);
        Schema::create('quests', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
        });
        Schema::create('quest_steps', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('quest_id');
            $t->string('name');
        });
        Schema::create('dialogs', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
        });
        Schema::create('maps', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->integer('x');
            $t->integer('y');
            $t->text('col');
        });
        DB::table('quests')->insert(['id' => 1, 'name' => 'Test']);
        DB::table('quest_steps')->insert(['id' => 10, 'quest_id' => 1, 'name' => 'Start']);
        DB::table('dialogs')->insert(['id' => 12, 'name' => 'Strażnik']);
        DB::table('maps')->insert(['id' => 1, 'name' => 'Mapa', 'x' => 2, 'y' => 2, 'col' => '0000']);
        (require database_path('migrations/remote/2026_12_09_164418_create_quest_safety_audit_tables.php'))->up();
        (require database_path('migrations/remote/2026_12_09_192656_add_quest_safety_change_sequence.php'))->up();
        $this->state();
    }

    protected function tearDown(): void
    {
        (require database_path('migrations/remote/2026_12_09_192656_add_quest_safety_change_sequence.php'))->down();
        (require database_path('migrations/remote/2026_12_09_164418_create_quest_safety_audit_tables.php'))->down();
        foreach (['maps', 'dialogs', 'quest_steps', 'quests'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function state(string $hash = 'a'): void
    {
        DB::table('quest_safety_state')->updateOrInsert(['id' => 1], ['source_hash' => str_repeat($hash, 64), 'config_hash' => str_repeat('c', 64), 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'requested_at' => now()]);
    }

    private function report(bool $withIssue = true, bool $complete = true): array
    {
        return ['version' => QuestSafetyAnalyzer::VERSION, 'status' => $complete ? 'analyzed' : 'incomplete', 'complete' => $complete, 'uncertainty' => [], 'metrics' => [],
            'issues' => $withIssue ? [['fingerprint' => str_repeat('f', 64), 'code' => 'unrecoverable_death', 'severity' => 'error', 'certainty' => 'confirmed_in_model', 'quest_id' => 1, 'dialog_id' => 12, 'node_id' => 100, 'title' => 'Test', 'message' => 'Test', 'trace' => [], 'routes' => [], 'assumptions' => []]] : []];
    }

    private function persist(array $report): bool
    {
        return app(QuestSafetyService::class)->persist(DB::connection(), 1, str_repeat('a', 64), str_repeat('c', 64), [12], $report);
    }

    public function test_reports_deduplicate_preserve_triage_and_keep_a_history(): void
    {
        $service = app(QuestSafetyService::class);
        $this->assertTrue($this->persist($this->report()));
        $this->assertTrue($this->persist($this->report()));
        $this->assertDatabaseCount('quest_safety_issues', 1);
        $this->assertDatabaseCount('quest_safety_issue_events', 1);
        $id = DB::table('quest_safety_issues')->value('id');
        $service->triage(DB::connection(), $id, 'intentional', 'Tak zaprojektowano', 123);
        $this->persist($this->report());
        $this->assertSame('intentional', DB::table('quest_safety_issues')->value('status'));
        $inspection = $service->inspect(DB::connection(), dialogId: 12);
        $this->assertCount(1, $inspection['reports']);
        $this->assertCount(2, $inspection['issues'][0]['history']);
        $this->assertSame(0, $service->summary(DB::connection())[1]['count']);
        $service->triage(DB::connection(), $id, 'confirmed', null, 123);
        $this->assertSame(1, $service->summary(DB::connection())[1]['count']);
        $this->assertSame(1, $service->summary(DB::connection(), false)[12]['count']);
    }

    public function test_partial_analysis_cannot_resolve_a_previously_detected_problem_but_complete_analysis_can(): void
    {
        $this->persist($this->report());
        $this->persist($this->report(false, false));
        $this->assertSame('new', DB::table('quest_safety_issues')->value('status'));
        $this->assertTrue((bool) DB::table('quest_safety_issues')->value('is_present'));
        $this->persist($this->report(false));
        $this->assertSame('resolved', DB::table('quest_safety_issues')->value('status'));
        $this->assertFalse((bool) DB::table('quest_safety_issues')->value('is_present'));
        $this->persist($this->report());
        $this->assertSame('new', DB::table('quest_safety_issues')->value('status'));
        $this->assertDatabaseCount('quest_safety_issue_events', 3);
    }

    public function test_a_stale_worker_cannot_overwrite_a_newer_world_snapshot(): void
    {
        $this->persist($this->report());
        $this->state('b');
        $this->assertFalse($this->persist($this->report(false)));
        $this->assertSame('new', DB::table('quest_safety_issues')->value('status'));
        $this->assertFalse(app(QuestSafetyService::class)->inspect(DB::connection(), questId: 1)['reports'][0]['fresh']);
    }

    public function test_invalidation_rolls_back_with_the_edit_and_does_not_skip_the_next_edit(): void
    {
        $invalidator = app(\App\Services\QuestSafety\WorldAuditInvalidator::class);
        DB::beginTransaction();
        $invalidator->invalidate(DB::connection());
        $this->assertTrue((bool) DB::table('quest_safety_state')->value('is_dirty'));
        DB::rollBack();
        $this->assertFalse((bool) DB::table('quest_safety_state')->value('is_dirty'));
        $invalidator->invalidate(DB::connection());
        $this->assertTrue((bool) DB::table('quest_safety_state')->value('is_dirty'));
        $this->assertFalse($this->persist($this->report()));
    }

    public function test_normal_editor_model_save_invalidates_existing_audits(): void
    {
        $quest = (new \App\Models\Quest)->setConnection(config('database.default'))->findOrFail(1);
        $quest->timestamps = false;
        $quest->name = 'Changed quest';
        $quest->save();
        $this->assertTrue((bool) DB::table('quest_safety_state')->value('is_dirty'));
    }

    public function test_failed_worker_preserves_known_issues_and_explicitly_marks_the_report_failed(): void
    {
        $this->persist($this->report());
        app(QuestSafetyService::class)->failed('retro', 1, str_repeat('a', 64), str_repeat('c', 64));
        $this->assertSame('failed', DB::table('quest_safety_reports')->value('status'));
        $this->assertSame('new', DB::table('quest_safety_issues')->value('status'));
        $this->assertTrue((bool) DB::table('quest_safety_issues')->value('is_present'));
    }

    public function test_map_collision_edits_invalidate_snapshots_without_relying_on_timestamps_or_counts(): void
    {
        $loader = app(\App\Services\QuestSafety\SnapshotRepository::class);
        $meta = $loader->initialize(DB::connection());
        $before = $loader->page(DB::connection(), $meta['tables']['maps'], [])['json'];
        DB::table('maps')->where('id', 1)->update(['col' => '0010']);
        $after = $loader->page(DB::connection(), $meta['tables']['maps'], [])['json'];
        $this->assertNotSame(hash('sha256', $before), hash('sha256', $after));
        $this->assertContains('npcs', $meta['missing']);
    }

    public function test_planner_enqueues_world_scoped_jobs_and_skips_unchanged_worlds(): void
    {
        Queue::fake();
        $service = app(QuestSafetyService::class);
        $this->assertSame(1, $service->plan('retro'));
        Queue::assertPushed(\App\Jobs\ProcessQuestAuditTask::class);
        $drain = function (): void {
            $count = 0;
            while ($task = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first()) {
                app(\App\Services\QuestSafety\AuditBatches::class)->process($task->id, $task->token);
                $this->assertLessThan(200, ++$count);
            }
        };
        $drain();
        $this->assertSame(1, DB::table('quest_audit_tasks')->where('kind', 'analyze')->count());
        $batches = DB::table('quest_audit_batches')->count();
        $this->assertSame(0, $service->plan('retro'));
        $this->assertSame($batches, DB::table('quest_audit_batches')->count());
        DB::table('maps')->where('id', 1)->update(['col' => '0100']);
        $this->assertSame(1, $service->plan('retro'));
        $drain();
        $this->assertSame(1, DB::table('quest_audit_tasks')->where('kind', 'analyze')->count());
    }

    public function test_requests_are_authorized_validated_and_use_the_session_world(): void
    {
        Queue::fake();
        $this->withoutVite();
        $this->post(route('quest-safety.scan'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['roles' => ['admin'], 'permissions' => ['world.write']]))->withSession(['world' => 'retro']);
        $this->post(route('quest-safety.scan'), ['world' => 'classic'])->assertRedirect();
        Queue::assertPushed(PlanQuestSafetyAudit::class, fn ($job) => $job->world === 'retro');
        $this->persist($this->report());
        $id = DB::table('quest_safety_issues')->value('id');
        $this->patch(route('quest-safety.issues.update', $id), ['status' => 'anything'])->assertSessionHasErrors('status');
        $this->patch(route('quest-safety.issues.update', $id), ['status' => 'confirmed', 'note' => 'Odtworzone'])->assertRedirect();
        $this->get(route('quest-safety.index', ['quest_id' => 1, 'status' => 'confirmed']))->assertInertia(fn (Assert $page) => $page->component('QuestSafety/Index')->has('issues.data', 1));
    }

    public function test_disabling_analysis_skips_world_queries_and_preserves_reports_until_reenabled(): void
    {
        Queue::fake();
        $this->persist($this->report());
        $service = app(QuestSafetyService::class);
        $connection = DB::connection();
        QuestAuditSettings::setEnabled(false);

        $connection->enableQueryLog();
        (new PlanQuestSafetyAudit('retro', null, true))->handle($service);
        (new AnalyzeQuestSafety('retro', 1, str_repeat('a', 64), str_repeat('c', 64)))->handle($service);
        $this->assertSame([], $service->summary($connection));
        $this->assertSame([], $service->summary($connection, false));
        $this->assertFalse($service->questBadge($connection, 1)['available']);
        $this->assertTrue($service->inspect($connection, questId: 1)['disabled']);
        $this->assertSame([], $service->inspect($connection, dialogId: 12)['reports']);
        $connection->disableQueryLog();
        $this->assertSame([], $connection->getQueryLog());
        Queue::assertNothingPushed();

        DB::table('maps')->where('id', 1)->update(['col' => '0100']);
        QuestAuditSettings::setEnabled(true);
        $badge = $service->questBadge($connection, 1);
        $this->assertSame(1, $badge['open_issues']);
        $this->assertFalse($badge['fresh']);
    }

    public function test_disabled_analysis_hides_existing_results_and_rejects_scans_resume_and_polling(): void
    {
        Queue::fake();
        $this->withoutVite();
        $this->persist($this->report());
        $this->actingAs(User::factory()->create(['roles' => ['game_master']]))->withSession(['world' => 'retro']);
        QuestAuditSettings::setEnabled(false);

        $this->get(route('quest-safety.index'))->assertInertia(fn (Assert $page) => $page
            ->component('QuestSafety/Index')->where('questAnalysisEnabled', false)
            ->where('issues', null)->missing('batches'));
        $batch = fake()->uuid();
        $this->getJson(route('quest-audit-batches.progress', $batch))
            ->assertConflict()->assertJsonPath('message', QuestAuditSettings::DISABLED_MESSAGE);
        foreach ([route('quest-safety.scan'), route('quests.safety.scan', 1), route('quest-audit-batches.resume', $batch)] as $url) {
            $this->post($url)->assertSessionHasErrors(['analysis' => QuestAuditSettings::DISABLED_MESSAGE]);
        }
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('quest_audit_batches', 0);

        QuestAuditSettings::setEnabled(true);
        $this->get(route('quest-safety.index'))->assertInertia(fn (Assert $page) => $page
            ->where('questAnalysisEnabled', true)->has('issues.data', 1));
    }

    public function test_quest_badge_counts_open_issues_without_loading_report_payloads(): void
    {
        $service = app(QuestSafetyService::class);
        $this->assertSame(['available' => true, 'open_issues' => 0, 'status' => null, 'fresh' => false], $service->questBadge(DB::connection(), 1));

        $this->persist($this->report());
        $this->assertSame(['available' => true, 'open_issues' => 1, 'status' => 'analyzed', 'fresh' => true], $service->questBadge(DB::connection(), 1));

        DB::table('quest_safety_issues')->update(['status' => 'ignored']);
        $this->assertSame(0, $service->questBadge(DB::connection(), 1)['open_issues']);
    }

    public function test_mcp_safety_reader_requires_exactly_one_scope_and_keeps_world_scoping(): void
    {
        $this->persist($this->report());
        $tool = app(\App\Mcp\Tools\Virtigia\GetQuestSafetyReportTool::class);
        $response = $tool->handle(new \Laravel\Mcp\Request(['world' => 'retro', 'quest_id' => 1]));
        $content = $response->getStructuredContent();
        $this->assertSame('retro', $content['world']);
        $this->assertSame(1, $content['reports'][0]['quest_id']);
        $this->assertSame('unrecoverable_death', $content['issues'][0]['code']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $tool->handle(new \Laravel\Mcp\Request(['world' => 'retro', 'quest_id' => 1, 'dialog_id' => 12]));
    }
}
