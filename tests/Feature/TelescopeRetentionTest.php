<?php

namespace Tests\Feature;

use App\Services\TelescopeEntryPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\IncomingExceptionEntry;
use Tests\TestCase;

class TelescopeRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_errors_are_recorded_and_large_entries_are_summarized(): void
    {
        $policy = new TelescopeEntryPolicy;
        foreach ([['request', ['response_status' => 200], false], ['request', ['response_status' => 422], false],
            ['request', ['response_status' => 500], true], ['job', ['status' => 'processed'], false],
            ['job', ['status' => 'failed'], true], ['log', ['level' => 'info'], false], ['log', ['level' => 'error'], true],
            ['query', ['slow' => true], false], ['schedule', [], false]] as [$type, $content, $expected]) {
            $entry = new IncomingEntry($content);
            $entry->type = $type;
            $this->assertSame($expected, $policy->accepts($entry));
        }
        config(['telescope.retention.max_entry_bytes' => 4096]);
        $exception = new IncomingExceptionEntry(new \RuntimeException('Important'), ['message' => 'Important', 'trace' => str_repeat('huge', 100000)]);
        $this->assertTrue($policy->accepts($exception));
        $this->assertTrue($exception->content['telescope_truncated']);
        $this->assertSame('Important', $exception->content['message']);
        $this->assertLessThanOrEqual(4096, strlen(json_encode($exception->content)));
        $job = new IncomingEntry(['status' => 'failed', 'name' => 'Audit task', 'exception' => ['message' => 'Failed audit', 'trace' => str_repeat('frame', 100000)]]);
        $job->type = 'job';
        $this->assertTrue($policy->accepts($job));
        $this->assertSame('Failed audit', $job->content['exception']['message']);
        $this->assertSame([], $job->content['exception']['trace']);
        $this->assertLessThanOrEqual(4096, strlen(json_encode($job->content)));
    }

    public function test_failed_job_is_recorded_without_a_previously_stored_pending_job(): void
    {
        \Laravel\Telescope\Telescope::flushEntries();
        \Laravel\Telescope\Telescope::startRecording();
        $job = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $job->shouldReceive('payload')->once()->andReturn(['displayName' => 'Audit task', 'maxTries' => 3, 'timeout' => 45]);
        $job->shouldReceive('getQueue')->once()->andReturn('quest-audits');
        try {
            app(\App\Services\TelescopeFailedJobWatcher::class)->recordFailedJob(new \Illuminate\Queue\Events\JobFailed('redis', $job, new \RuntimeException('Audit failed')));
            $entries = \Laravel\Telescope\Telescope::$entriesQueue;
            $this->assertCount(1, $entries);
            $this->assertSame('failed', $entries[0]->content['status']);
            $this->assertSame('Audit failed', $entries[0]->content['exception']['message']);
            $this->assertSame('quest-audits', $entries[0]->content['queue']);
        } finally {
            \Laravel\Telescope\Telescope::stopRecording();
            \Laravel\Telescope\Telescope::flushEntries();
        }
    }

    public function test_pruning_keeps_newest_errors_within_count_and_age_and_removes_tags(): void
    {
        config(['telescope.storage.database.connection' => config('database.default'), 'telescope.retention.max_entries' => 3]);
        for ($i = 0; $i < 12; $i++) {
            $uuid = (string) Str::uuid();
            DB::table('telescope_entries')->insert(['uuid' => $uuid, 'batch_id' => (string) Str::uuid(), 'type' => 'exception', 'content' => '{}',
                'created_at' => $i < 2 ? now()->subHours(5) : now()->subMinutes(12 - $i)]);
            DB::table('telescope_entries_tags')->insert(['entry_uuid' => $uuid, 'tag' => 'failure-'.$i]);
        }
        $this->artisan('telescope:prune-bounded')->assertSuccessful();
        $this->assertDatabaseCount('telescope_entries', 3);
        $this->assertDatabaseCount('telescope_entries_tags', 3);
        $this->assertSame(['failure-10', 'failure-11', 'failure-9'], DB::table('telescope_entries_tags')->orderBy('tag')->pluck('tag')->all());
        $this->travel(5)->hours();
        $this->artisan('telescope:prune-bounded')->assertSuccessful();
        $this->assertDatabaseCount('telescope_entries', 0);
        $this->assertDatabaseCount('telescope_entries_tags', 0);
    }

    public function test_retention_is_four_hours_and_pruning_runs_every_ten_minutes(): void
    {
        $this->assertSame(4, config('telescope.retention.hours'));
        $events = app(\Illuminate\Console\Scheduling\Schedule::class)->events();
        $prune = array_values(array_filter($events, fn ($event) => str_contains($event->command ?? '', 'telescope:prune-bounded')));
        $this->assertCount(1, $prune);
        $this->assertSame('*/10 * * * *', $prune[0]->expression);
        $this->assertTrue($prune[0]->withoutOverlapping);
        $this->assertSame(10, $prune[0]->expiresAt);
    }
}
