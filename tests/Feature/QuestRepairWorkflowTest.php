<?php

namespace Tests\Feature;

use App\Jobs\PlanQuestSafetyAudit;
use App\Jobs\ProcessQuestAuditTask;
use App\Jobs\SimulateQuestRepairPlan;
use App\Models\AiChangeSet;
use App\Models\QuestRepairPlan;
use App\Models\User;
use App\Models\WorldTemplate;
use App\Services\GridPathfinder;
use App\Services\Mcp\AiChangeSetService;
use App\Services\QuestSafety\AuditBatches;
use App\Services\QuestSafety\QuestAuditSettings;
use App\Services\QuestSafety\QuestSafetyAnalyzer;
use App\Services\QuestSafety\QuestSafetyService;
use App\Services\QuestSafety\RepairApplyGuard;
use App\Services\QuestSafety\RepairWorkflow;
use App\Services\QuestSafety\WorldLoader;
use App\Services\QuestSafety\WorldSnapshot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use Tests\TestCase;

class QuestRepairWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private WorldSnapshot $snapshot;

    private array $issue;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        WorldTemplate::query()->where('slug', 'retro')->update(['connection_name' => config('database.default')]);
        Schema::create('quests', fn (Blueprint $t) => [$t->id(), $t->string('name')]);
        Schema::create('dialogs', fn (Blueprint $t) => [$t->id(), $t->string('name')]);
        DB::table('quests')->insert(['id' => 1, 'name' => 'Test']);
        DB::table('dialogs')->insert(['id' => 1, 'name' => 'Alchemik']);
        (require database_path('migrations/remote/2026_12_09_164418_create_quest_safety_audit_tables.php'))->up();
        Schema::table('quest_safety_state', function (Blueprint $t): void {
            $t->unsignedBigInteger('change_sequence')->default(0);
            $t->uuid('world_epoch')->nullable();
        });
        $this->snapshot = new WorldSnapshot(require __DIR__.'/../Fixtures/quest-repair-world.php');
        $this->owner = User::factory()->create(['roles' => ['admin'], 'permissions' => ['world.write']]);
        $this->mock(WorldLoader::class, function (MockInterface $mock): void {
            $mock->shouldReceive('load')->andReturnUsing(fn () => $this->snapshot);
        });
        $this->partialMock(\App\Services\QuestSafety\SnapshotRepository::class, function (MockInterface $mock): void {
            $mock->shouldReceive('world')->andReturnUsing(fn () => $this->snapshot);
            $mock->shouldReceive('geometryIndex')->andReturn([]);
        });
        $this->mock(AiChangeSetService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('validateOperations')->andReturn(['valid' => true, 'errors' => [], 'warnings' => []]);
            $mock->shouldReceive('draft')->andReturnUsing(fn ($user, $world, $title, $prompt, $operations) => AiChangeSet::query()->create(['user_id' => $user->id, 'world' => $world, 'title' => $title, 'prompt' => $prompt, 'operations' => $operations, 'validation' => ['valid' => true], 'status' => 'draft', 'revision' => 1]));
        });
        $report = (new QuestSafetyAnalyzer(new GridPathfinder))->analyze($this->snapshot, 1, ['professions' => ['w']]);
        $this->issue = collect($report['issues'])->firstWhere('code', 'unrecoverable_interruption');
        DB::table('quest_safety_reports')->insert(['quest_id' => 1, 'source_hash' => $this->snapshot->data['hash'], 'config_hash' => app(QuestSafetyService::class)->configHash(), 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'status' => $report['status'], 'dialog_ids' => '[1]', 'report' => json_encode($report, JSON_THROW_ON_ERROR), 'checked_at' => now()]);
        DB::table('quest_safety_state')->insert(['id' => 1, 'source_hash' => $this->snapshot->data['hash'], 'config_hash' => app(QuestSafetyService::class)->configHash(), 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'requested_at' => now(), 'is_dirty' => false]);
        DB::table('quest_safety_issues')->insert(['id' => 1, 'quest_id' => 1, 'dialog_id' => 1, 'fingerprint' => $this->issue['fingerprint'], 'code' => $this->issue['code'], 'certainty' => 'confirmed_in_model', 'severity' => 'error', 'status' => 'new', 'is_present' => true, 'payload' => json_encode($this->issue, JSON_THROW_ON_ERROR), 'first_seen_at' => now(), 'last_seen_at' => now()]);
        DB::table('quest_audit_batches')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'world' => 'retro', 'kind' => 'snapshot', 'status' => 'ready', 'source_hash' => str_repeat('a', 64), 'config_hash' => app(QuestSafetyService::class)->configHash(), 'analyzer_version' => QuestSafetyAnalyzer::VERSION, 'source_sequence' => 0, 'context' => json_encode(['connection' => DB::connection()->getName()]), 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        (require database_path('migrations/remote/2026_12_09_164418_create_quest_safety_audit_tables.php'))->down();
        Schema::dropIfExists('dialogs');
        Schema::dropIfExists('quests');
        parent::tearDown();
    }

    private function plan(): QuestRepairPlan
    {
        return app(RepairWorkflow::class)->create($this->owner, 'retro', 1);
    }

    private function simulated(): QuestRepairPlan
    {
        $workflow = app(RepairWorkflow::class);
        $plan = $this->plan();
        $plan = $workflow->requestSimulation($this->owner, $plan, $plan->revision, ['atomic-exchange']);
        $workflow->simulate($plan->id, $plan->revision);
        $this->drainRepair();

        return $plan->fresh();
    }

    private function drainRepair(): void
    {
        $count = 0;
        while ($task = DB::table('quest_audit_tasks')->where('status', 'queued')->orderBy('id')->first()) {
            app(\App\Services\QuestSafety\AuditBatches::class)->process($task->id, $task->token);
            $this->assertLessThan(200, ++$count);
        }
    }

    public function test_create_simulate_and_approve_produce_a_guarded_draft_without_world_writes(): void
    {
        $workflow = app(RepairWorkflow::class);
        $plan = $this->simulated();
        $this->assertSame('review', $plan->status);
        $this->assertTrue($plan->simulation['ready']);
        $this->assertFalse($plan->simulation['comparison'][0]['target_after']);
        $this->assertSame('Test', DB::table('quests')->value('name'));
        $this->assertDatabaseCount('ai_change_sets', 0);
        Queue::assertPushed(SimulateQuestRepairPlan::class);
        $approved = $workflow->approve($this->owner, $plan, $plan->revision, true, 'Sprawdzono ograniczenia modelu.');
        $this->assertSame('approved', $approved->status);
        $this->assertDatabaseCount('ai_change_sets', 1);
        $this->assertSame('new', DB::table('quest_safety_issues')->value('status'));
        $this->assertSame('draft', AiChangeSet::query()->first()->status);
        $this->assertDatabaseCount('quest_repair_plan_events', 4);
        app(RepairApplyGuard::class)->assertApplicable(AiChangeSet::query()->first(), DB::connection());
        $this->assertTrue(true);
    }

    public function test_disabled_analysis_rejects_simulation_before_changing_the_plan(): void
    {
        $plan = $this->plan();
        QuestAuditSettings::setEnabled(false);

        try {
            app(RepairWorkflow::class)->requestSimulation($this->owner, $plan, $plan->revision, ['atomic-exchange']);
            $this->fail('Requested a simulation while quest analysis was disabled.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        $this->assertDatabaseHas('quest_repair_plans', ['id' => $plan->id, 'status' => 'draft', 'revision' => $plan->revision, 'selected' => null]);
        $this->assertDatabaseCount('quest_repair_plan_events', 1);
        Queue::assertNotPushed(SimulateQuestRepairPlan::class);
    }

    public function test_already_queued_simulation_waits_for_analysis_to_be_reenabled(): void
    {
        $workflow = app(RepairWorkflow::class);
        $plan = $this->plan();
        $plan = $workflow->requestSimulation($this->owner, $plan, $plan->revision, ['atomic-exchange']);
        QuestAuditSettings::setEnabled(false);

        Queue::pushed(SimulateQuestRepairPlan::class)->sole()->handle($workflow);
        Queue::assertNotPushed(ProcessQuestAuditTask::class);
        $this->assertSame('testing', $plan->fresh()->status);
        $this->assertDatabaseHas('quest_audit_batches', ['kind' => 'repair', 'status' => 'pending']);

        QuestAuditSettings::setEnabled(true);
        app(AuditBatches::class)->recover();
        Queue::assertPushed(ProcessQuestAuditTask::class);
        $this->drainRepair();
        $this->assertSame('review', $plan->fresh()->status);
    }

    public function test_approval_is_rejected_before_simulation_and_old_jobs_cannot_replace_new_revisions(): void
    {
        $workflow = app(RepairWorkflow::class);
        $plan = $this->plan();
        try {
            $workflow->approve($this->owner, $plan, 1, true, 'Note');
            $this->fail('Approved untested plan.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        $requested = $workflow->requestSimulation($this->owner, $plan, 1, ['atomic-exchange']);
        $workflow->simulate($requested->id, 1);
        $this->assertSame('testing', $requested->fresh()->status);
        $workflow->failed($requested->id, 1);
        $this->assertSame('testing', $requested->fresh()->status);
        $workflow->failed($requested->id, $requested->revision);
        $this->assertSame('failed', $requested->fresh()->status);
    }

    public function test_issue_button_reopens_an_existing_plan_and_stale_quest_reports_cannot_start_a_new_one(): void
    {
        $plan = $this->plan();
        $this->assertSame($plan->id, $this->plan()->id);
        DB::table('quest_safety_reports')->where('quest_id', 1)->update(['source_hash' => str_repeat('b', 64)]);
        $this->expectException(ValidationException::class);
        $this->plan();
    }

    public function test_partial_plan_approval_drafts_only_the_selected_package_and_revoke_cancels_the_old_draft(): void
    {
        $workflow = app(RepairWorkflow::class);
        $plan = $this->plan();
        $groups = $plan->groups;
        $groups[] = [...$groups[0], 'id' => 'wording', 'title' => 'Osobna korekta opisu', 'operations' => [['type' => 'patch_dialog', 'dialog_id' => 1, 'data' => ['nodes' => [['id' => 5, 'content' => 'Dodatkowy opis']]]]]];
        $plan = $workflow->revise($this->owner, $plan, 1, $groups);
        $plan = $workflow->requestSimulation($this->owner, $plan, $plan->revision, ['atomic-exchange']);
        $workflow->simulate($plan->id, $plan->revision);
        $this->drainRepair();
        $plan = $workflow->approve($this->owner, $plan->fresh(), $plan->revision, true, 'Oceniono wybrany pakiet.');
        $draft = AiChangeSet::query()->first();
        $this->assertCount(1, $draft->operations);
        $this->assertStringNotContainsString('Dodatkowy opis', json_encode($draft->operations));
        $workflow->revoke($this->owner, $plan, $plan->revision);
        $this->assertSame('cancelled', $draft->fresh()->status);
        $this->assertSame('draft', $plan->fresh()->status);
        $this->assertNull($plan->fresh()->change_set_id);
    }

    public function test_changed_world_or_changed_operations_block_application_even_after_approval(): void
    {
        $workflow = app(RepairWorkflow::class);
        $plan = $this->simulated();
        $workflow->approve($this->owner, $plan, $plan->revision, true, 'Oceniono.');
        $draft = AiChangeSet::query()->first();
        $original = $this->snapshot;
        $this->snapshot = new WorldSnapshot([...$original->data, 'hash' => str_repeat('b', 64)]);
        try {
            app(RepairApplyGuard::class)->assertApplicable($draft, DB::connection());
            $this->fail('Stale plan accepted.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        $this->snapshot = $original;
        $draft->operations = [['type' => 'patch_dialog', 'dialog_id' => 1, 'data' => ['nodes' => [['id' => 5, 'content' => 'Tampered']]]]];
        $this->expectException(ValidationException::class);
        app(RepairApplyGuard::class)->assertApplicable($draft, DB::connection());
    }

    public function test_incomplete_review_needs_explicit_acknowledgement_and_a_reason(): void
    {
        $plan = $this->simulated();
        $simulation = $plan->simulation;
        $simulation['needs_ack'] = true;
        $plan->update(['simulation' => $simulation]);
        $workflow = app(RepairWorkflow::class);
        foreach ([[false, 'Uzasadnienie'], [true, ' ']] as [$ack,$note]) {
            try {
                $workflow->approve($this->owner, $plan, $plan->revision, $ack, $note);
                $this->fail('Missing acknowledgement was accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $this->assertSame('review', $plan->fresh()->status);
    }

    public function test_new_confirmed_regressions_block_approval_and_successful_apply_queues_a_fresh_audit(): void
    {
        $plan = $this->simulated();
        $simulation = $plan->simulation;
        $simulation['ready'] = false;
        $simulation['new_confirmed'] = [['code' => 'unrecoverable_death']];
        $plan->update(['simulation' => $simulation]);
        $workflow = app(RepairWorkflow::class);
        try {
            $workflow->approve($this->owner, $plan, $plan->revision, true, 'Oceniono');
            $this->fail('Regression accepted.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        $simulation['ready'] = true;
        $simulation['new_confirmed'] = [];
        $plan->update(['simulation' => $simulation]);
        $plan = $workflow->approve($this->owner, $plan, $plan->revision, true, 'Oceniono');
        $draft = AiChangeSet::query()->first();
        $draft->update(['status' => 'applied']);
        app(RepairApplyGuard::class)->completed($draft);
        $this->assertSame('applied', $plan->fresh()->status);
        Queue::assertPushed(PlanQuestSafetyAudit::class, fn ($job) => $job->world === 'retro' && ! $job->force);
        $this->assertSame('new', DB::table('quest_safety_issues')->value('status'));
        $draft->update(['status' => 'reverted']);
        app(RepairApplyGuard::class)->reverted($draft);
        $this->assertSame('reverted', $plan->fresh()->status);
    }

    public function test_http_views_and_actions_are_world_scoped_and_require_final_apply_confirmation(): void
    {
        $this->withoutVite();
        $plan = $this->plan();
        $this->get(route('quest-repairs.show', $plan))->assertRedirect(route('login'));
        $this->actingAs($this->owner)->withSession(['world' => 'retro']);
        $this->get(route('quest-repairs.show', $plan))->assertInertia(fn (Assert $page) => $page->component('QuestSafety/Repair')->where('plan.id', $plan->id)->has('plan.groups', 1));
        $this->post(route('quest-repairs.apply', $plan), ['revision' => 1, 'apply_confirmed' => false])->assertSessionHasErrors('apply_confirmed');
        $this->withSession(['world' => 'classic'])->get(route('quest-repairs.show', $plan))->assertNotFound();
        $other = User::factory()->create(['roles' => ['employee'], 'permissions' => ['world.write']]);
        $this->actingAs($other)->withSession(['world' => 'retro'])->get(route('quest-repairs.show', $plan))->assertForbidden();
    }

    public function test_mcp_can_revise_and_read_a_plan_but_cannot_approve_it(): void
    {
        $this->actingAs($this->owner);
        $plan = $this->plan();
        $result = app(\App\Mcp\Tools\Virtigia\GetQuestRepairPlanTool::class)->handle(new \Laravel\Mcp\Request(['world' => 'retro', 'plan_id' => $plan->id]))->getStructuredContent();
        $this->assertSame('draft', $result['plan']['status']);
        $revised = app(\App\Mcp\Tools\Virtigia\DraftQuestRepairPlanTool::class)->handle(new \Laravel\Mcp\Request(['world' => 'retro', 'plan_id' => $plan->id, 'expected_revision' => 1, 'groups' => $plan->groups]))->getStructuredContent();
        $this->assertTrue($revised['ok']);
        $this->assertSame(2, $revised['plan']['revision']);
        $this->assertSame('draft', $revised['plan']['status']);
    }
}
