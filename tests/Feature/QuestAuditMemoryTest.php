<?php

namespace Tests\Feature;

use App\Services\GridPathfinder;
use App\Services\QuestSafety\AuditBatches;
use App\Services\QuestSafety\ProfileReports;
use App\Services\QuestSafety\QuestSafetyAnalyzer;
use App\Services\QuestSafety\SnapshotRepository;
use App\Services\QuestSafety\WorldSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QuestAuditMemoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkpoint_roundtrip_preserves_sparse_keys_and_uses_small_independent_parts(): void
    {
        Queue::fake();
        $run = app(AuditBatches::class)->startAudit('retro');
        $states = [];
        for ($i = 0; $i < 501; $i++) {
            $states[$i * 3] = ['step' => $i, 'trace' => str_repeat('text', 20)];
        }
        $data = ['states' => $states, 'head' => 129, 'empty' => [], 'null' => null];
        $store = app(SnapshotRepository::class);
        $store->write($run->id, 'checkpoint:test', $data);
        $this->assertSame($data, $store->read($run->id, 'checkpoint:test'));
        $parts = DB::table('quest_audit_parts')->where('batch_id', $run->id)->orderBy('ordinal')->get();
        $this->assertGreaterThan(3, $parts->count());
        foreach ($parts->skip(1) as $part) {
            $piece = json_decode(gzdecode(base64_decode($part->payload)), true, flags: JSON_THROW_ON_ERROR);
            if ($piece['array'] ?? false) {
                $this->assertLessThanOrEqual(200, count($piece['value']));
            }
        }
        $store->write($run->id, 'checkpoint:test', ['head' => 3]);
        $this->assertSame(['head' => 3], $store->read($run->id, 'checkpoint:test'));
    }

    public function test_checkpoint_with_missing_final_part_is_rejected(): void
    {
        Queue::fake();
        $run = app(AuditBatches::class)->startAudit('retro');
        $store = app(SnapshotRepository::class);
        $store->write($run->id, 'checkpoint:test', ['head' => 3]);
        DB::table('quest_audit_parts')->where('batch_id', $run->id)->where('part_key', 'checkpoint:test')
            ->orderByDesc('ordinal')->limit(1)->delete();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $store->read($run->id, 'checkpoint:test');
    }

    public function test_old_checkpoint_format_can_still_be_read(): void
    {
        Queue::fake();
        $run = app(AuditBatches::class)->startAudit('retro');
        $data = ['states' => [4 => ['node' => 23]], 'head' => 6];
        $payload = base64_encode(gzencode(json_encode($data, JSON_THROW_ON_ERROR)));
        DB::table('quest_audit_parts')->insert(['batch_id' => $run->id, 'part_key' => 'legacy', 'ordinal' => 0,
            'payload' => $payload, 'hash' => hash('sha256', $payload), 'bytes' => strlen($payload), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame($data, app(SnapshotRepository::class)->read($run->id, 'legacy'));
    }

    public static function profileScenarios(): array
    {
        return [['all'], ['warrior_only'], ['none']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('profileScenarios')]
    public function test_partitioned_profiles_preserve_findings_and_total_state_counts(string $scenario): void
    {
        $data = require __DIR__.'/../Fixtures/quest-repair-world.php';
        if ($scenario === 'warrior_only') {
            $data['nodes'][5]['type'] = 'profession';
            $data['nodes'][5]['options'][0]['label'] = 'w';
        } elseif ($scenario === 'none') {
            $data['edges'] = array_values(array_filter($data['edges'], fn (array $edge): bool => $edge['id'] !== 6));
        }
        $world = new WorldSnapshot($data);
        $analyzer = new QuestSafetyAnalyzer(new GridPathfinder);
        $whole = $analyzer->analyze($world, 1, ['max_seconds' => 20]);
        $profiles = $analyzer->analyze($world, 1, ['profiles_only' => true]);
        $merger = new ProfileReports;
        $summary = null;
        foreach ($profiles['professions'] as $profession) {
            foreach ($profiles['levels'] as $level) {
                $summary = $merger->append($summary, $analyzer->analyze($world, 1, ['professions' => [$profession], 'levels' => [$level]]));
                gc_collect_cycles();
            }
        }
        $split = $merger->finish($summary);
        $normalize = function (array $issues): array {
            $result = [];
            foreach ($issues as $issue) {
                $professions = $issue['professions'];
                sort($professions);
                $result[$issue['fingerprint']] = [$issue['code'], $issue['certainty'], $professions];
            }
            ksort($result);

            return $result;
        };
        $this->assertSame($whole['status'], $split['status']);
        $this->assertSame($normalize($whole['issues']), $normalize($split['issues']));
        $this->assertSame($whole['metrics']['states'], $split['metrics']['states']);
        // Professions only split the search when a dialog branches on them.
        $this->assertSame($scenario === 'warrior_only' ? 6 : 1, $split['metrics']['profiles']);
    }
}
