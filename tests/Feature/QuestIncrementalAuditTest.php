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

    public function test_horizon_has_ten_audit_processes_and_timeout_chain_is_safe(): void
    {
        $supervisor = config('horizon.defaults.quest-audits-supervisor');
        $this->assertSame(10, $supervisor['maxProcesses']);
        $this->assertSame(10, $supervisor['minProcesses']);
        $this->assertFalse($supervisor['balance']);
        $this->assertSame(['quest-audits'], $supervisor['queue']);
        $this->assertLessThan($supervisor['timeout'], (new \App\Jobs\ProcessQuestAuditTask(1, 'token'))->timeout);
        $this->assertLessThan(75, $supervisor['timeout']);
        $this->assertGreaterThan(75, config('queue.connections.quest-audits.retry_after'));
    }

    public function test_deployment_does_not_force_all_quests_on_every_push(): void
    {
        $workflow = file_get_contents(base_path('.github/workflows/deploy-production.yml'));
        $this->assertStringContainsString('quests:audit --no-interaction', $workflow);
        $this->assertStringNotContainsString('quests:audit --force', $workflow);
    }
}
