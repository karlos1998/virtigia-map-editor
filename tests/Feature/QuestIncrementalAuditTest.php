<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuestIncrementalAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_schedules_are_half_hourly_and_recovery_remains_minutely(): void
    {
        $events = app(\Illuminate\Console\Scheduling\Schedule::class)->events();
        $audits = array_filter($events, fn ($event) => str_contains($event->description ?? '', 'PlanQuestSafetyAudit') || str_contains($event->description ?? '', 'RefreshDialogIntegrityJob'));
        $this->assertNotEmpty($audits);
        foreach ($audits as $event) {
            $this->assertSame('*/30 * * * *', $event->expression);
        }
        $recovery = array_values(array_filter($events, fn ($event) => ($event->description ?? '') === 'quest-audits:recover'));
        $this->assertCount(1, $recovery);
        $this->assertSame('* * * * *', $recovery[0]->expression);
    }

    public function test_horizon_audit_processes_leave_room_for_game_engines_and_timeout_chain_is_safe(): void
    {
        $supervisor = config('horizon.defaults.quest-audits-supervisor');
        $this->assertSame(2, $supervisor['maxProcesses']);
        $this->assertSame(2, $supervisor['minProcesses']);
        $this->assertFalse($supervisor['balance']);
        $this->assertSame(['quest-audits'], $supervisor['queue']);
        $this->assertLessThan($supervisor['timeout'], (new \App\Jobs\ProcessQuestAuditTask(1, 'token'))->timeout);
        $this->assertLessThan(75, $supervisor['timeout']);
        $this->assertGreaterThan(75, config('queue.connections.quest-audits.retry_after'));
        $this->assertLessThan((new \App\Jobs\ProcessQuestAuditTask(1, 'token'))->timeout / 2, config('quest_audit.job_budget_seconds'));
    }

    public function test_audit_parts_are_pruned_hourly(): void
    {
        $prune = array_values(array_filter(app(\Illuminate\Console\Scheduling\Schedule::class)->events(), fn ($event) => ($event->description ?? '') === 'quest-audits:prune'));
        $this->assertCount(1, $prune);
        $this->assertSame('0 * * * *', $prune[0]->expression);
    }

    public function test_deployment_does_not_force_all_quests_on_every_push(): void
    {
        $workflow = file_get_contents(base_path('.github/workflows/deploy-production.yml'));
        $this->assertStringContainsString('quests:audit --no-interaction', $workflow);
        $this->assertStringNotContainsString('quests:audit --force', $workflow);
    }
}
