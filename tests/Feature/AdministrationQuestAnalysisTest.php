<?php

namespace Tests\Feature;

use App\Jobs\PlanQuestSafetyAudit;
use App\Models\User;
use App\Services\QuestSafety\QuestAuditSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdministrationQuestAnalysisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->withoutVite();
    }

    public function test_administrator_can_disable_and_reenable_analysis_for_all_worlds(): void
    {
        $this->actingAs(User::factory()->create(['roles' => [['name' => 'administrator']]]));
        $index = route('administration.quest-analysis.index');
        $update = route('administration.quest-analysis.update');

        $this->get($index)->assertInertia(fn (Assert $page) => $page
            ->component('Administration/QuestAnalysis')->where('enabled', true));
        $this->patch($update, ['enabled' => false])->assertRedirect($index);
        $this->get($index)->assertInertia(fn (Assert $page) => $page->where('enabled', false));

        $this->patch($update, ['enabled' => 'yes'])->assertSessionHasErrors('enabled');
        $this->patch($update, [])->assertSessionHasErrors('enabled');
        $this->assertFalse(QuestAuditSettings::enabled());

        $this->patch($update, ['enabled' => true])->assertRedirect($index);
        $this->assertTrue(QuestAuditSettings::enabled());
    }

    public function test_mapmakers_cannot_view_or_change_analysis_settings(): void
    {
        $this->actingAs(User::factory()->create(['roles' => ['game_master'], 'permissions' => ['world.write']]));

        $this->get(route('administration.quest-analysis.index'))->assertForbidden();
        $this->patch(route('administration.quest-analysis.update'), ['enabled' => false])->assertForbidden();
        $this->assertTrue(QuestAuditSettings::enabled());
    }

    public function test_disabled_analysis_skips_deployment_and_forced_scans_without_failing_deployment(): void
    {
        Queue::fake();
        QuestAuditSettings::setEnabled(false);

        $this->artisan('quests:audit')->expectsOutput(QuestAuditSettings::DISABLED_MESSAGE)->assertSuccessful();
        $this->artisan('quests:audit retro --force --quest=1')->assertSuccessful();
        Queue::assertNothingPushed();

        QuestAuditSettings::setEnabled(true);
        $this->artisan('quests:audit retro')->assertSuccessful();
        Queue::assertPushed(PlanQuestSafetyAudit::class, 1);
    }

    public function test_scheduled_audits_and_recovery_observe_the_current_switch(): void
    {
        $events = collect(app(Schedule::class)->events())->whereIn('description', [
            PlanQuestSafetyAudit::class, 'quest-audits:recover', 'quest-audits:prune',
        ]);
        $this->assertTrue($events->contains('description', PlanQuestSafetyAudit::class));
        $this->assertTrue($events->contains('description', 'quest-audits:recover'));

        foreach ([false, true] as $enabled) {
            QuestAuditSettings::setEnabled($enabled);
            foreach ($events as $event) {
                $this->assertSame($enabled, $event->filtersPass($this->app), $event->description);
            }
        }
    }
}
