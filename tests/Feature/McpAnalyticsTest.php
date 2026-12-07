<?php

namespace Tests\Feature;

use App\Models\AiChangeSet;
use App\Models\McpToolCall;
use App\Models\User;
use App\Services\Mcp\McpAnalyticsService;
use App\Services\Mcp\TrackedCallTool;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Transport\JsonRpcRequest;
use RuntimeException;
use Tests\TestCase;

class McpAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_http_tool_calls_are_recorded_but_discovery_requests_are_not(): void
    {
        $user = User::factory()->create();
        $this->mock(\App\Services\Mcp\VirtigiaMcpAuthService::class)->shouldReceive('authenticate')->andReturn($user);
        $this->mock(\App\Services\Mcp\McpWorldService::class)->shouldReceive('availableWorlds')->andReturn([]);
        $this->withHeaders(['Authorization' => 'Bearer test-token', 'Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp/virtigia', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'profile', 'arguments' => (object) []]])
            ->assertOk()->assertJsonPath('result.structuredContent.name', $user->name);
        $row = McpToolCall::query()->sole();
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame('profile', $row->tool);
        $this->assertTrue($row->succeeded);
        $this->assertNull($row->world);

        $this->postJson('/mcp/virtigia', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->assertOk();
        $this->assertSame(1, McpToolCall::query()->count());
    }

    public function test_it_aggregates_world_period_players_tools_and_previous_period(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->callRow($user, ['operation_count' => 3, 'input_fields' => 30]);
        $this->callRow($user, ['succeeded' => false, 'tool' => 'apply_change_set']);
        $this->callRow($other, ['world' => null, 'tool' => 'profile']);
        $this->callRow($user, ['world' => 'classic']);
        $this->callRow($user, ['created_at' => now()->subDays(8)]);
        $this->callRow($user, ['created_at' => now()->addDay()]);
        AiChangeSet::factory()->for($user)->create();
        AiChangeSet::factory()->for($other)->create(['world' => 'classic']);

        $this->actingAs($user)->withSession(['world' => 'retro'])->get(route('mcp-analytics.index', ['days' => 7]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('McpAnalytics/Index')
            ->where('analytics.summary.calls', 3)->where('analytics.summary.users', 2)
            ->where('analytics.summary.errors', 1)->where('analytics.summary.operations', 3)
            ->where('analytics.previous.calls', 1)->has('analytics.daily', 7)
            ->where('analytics.daily.6.calls', 3)->where('analytics.daily.0.calls', 0)
            ->where('analytics.change_sets.draft', 1)->has('analytics.recent_calls', 3));

        $data = app(McpAnalyticsService::class)->analytics(7, 'retro', $user->id, 'draft_change_set');
        $this->assertSame(1, $data['summary']['calls']);
        $this->assertSame(3, $data['summary']['operations']);
        $this->assertSame('medium', $data['complexity'][0]['level']);
        $this->assertSame(1, $data['previous']['calls']);
        $this->assertCount(1, $data['users']);
        $overview = app(McpAnalyticsService::class)->analytics(7, 'retro', details: false);
        $this->assertSame(3, $overview['summary']['calls']);
        $this->assertArrayNotHasKey('recent_calls', $overview);
        $this->assertArrayNotHasKey('users', $overview);
    }

    public function test_empty_statistics_and_filters_are_safe(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['world' => 'retro'])->get(route('mcp-analytics.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('analytics.summary.calls', 0)
            ->where('analytics.summary.avg_ms', 0)->where('analytics.recorded_since', null)->has('analytics.daily', 30));
        $this->get(route('mcp-analytics.index', ['days' => 999, 'user_id' => 'invalid']))->assertSessionHasErrors(['days', 'user_id']);
    }

    public function test_statistics_require_editor_access(): void
    {
        $this->get(route('mcp-analytics.index'))->assertRedirect();
        $this->actingAs(User::factory()->create(['roles' => []]))->withSession(['world' => 'retro'])
            ->get(route('mcp-analytics.index'))->assertRedirect(route('locked'));
    }

    public function test_actual_tool_dispatch_records_metrics_and_structured_failures_without_arguments(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $changeSet = AiChangeSet::factory()->for($user)->create(['world' => 'classic']);
        $tool = new class($changeSet->id) extends Tool
        {
            protected string $name = 'draft_change_set';

            public function __construct(private string $changeSetId) {}

            public function handle(): ResponseFactory
            {
                return Response::structured(['ok' => true, 'change_set' => ['id' => $this->changeSetId]]);
            }
        };
        $this->assertInstanceOf(TrackedCallTool::class, app(CallTool::class));
        app(CallTool::class)->handle(new JsonRpcRequest(1, 'tools/call', ['name' => 'draft_change_set', 'arguments' => ['prompt' => 'PRIVATE PROMPT', 'map_id' => 123, 'operations' => [['type' => 'create_quest'], ['type' => 'create_dialog']]]]), $this->context($tool));
        $row = McpToolCall::query()->firstOrFail();
        $this->assertTrue($row->succeeded);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame('classic', $row->world);
        $this->assertSame($changeSet->id, $row->change_set_id);
        $this->assertSame(2, $row->operation_count);
        $this->assertSame(['map_id' => [123]], $row->targets);
        $this->assertGreaterThan(0, $row->argument_bytes);
        $this->assertStringNotContainsString('PRIVATE PROMPT', $row->toJson());

        $failed = new class extends Tool
        {
            protected string $name = 'apply_change_set';

            public function handle(): ResponseFactory
            {
                return Response::structured(['ok' => false, 'errors' => ['conflict']]);
            }
        };
        app(CallTool::class)->handle(new JsonRpcRequest(2, 'tools/call', ['name' => 'apply_change_set', 'arguments' => ['change_set_id' => $changeSet->id]]), $this->context($failed));
        $this->assertFalse(McpToolCall::query()->latest('id')->firstOrFail()->succeeded);
    }

    public function test_protocol_errors_and_exceptions_are_recorded_and_propagated(): void
    {
        $this->actingAs(User::factory()->create());
        $tool = new class extends Tool
        {
            protected string $name = 'inspect_map';

            public function handle(): Response
            {
                throw new RuntimeException('tool failure');
            }
        };
        try {
            app(CallTool::class)->handle(new JsonRpcRequest(1, 'tools/call', ['name' => 'inspect_map']), $this->context($tool));
            $this->fail('Expected failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('tool failure', $exception->getMessage());
        }
        $this->assertFalse(McpToolCall::query()->firstOrFail()->succeeded);
        $this->assertSame('retro', McpToolCall::query()->firstOrFail()->world);
    }

    public function test_streaming_tool_is_counted_once_after_consumption(): void
    {
        $this->actingAs(User::factory()->create());
        $tool = new class extends Tool
        {
            protected string $name = 'profile';

            public function handle(): Generator
            {
                yield Response::text('one');
                yield Response::error('failed');
            }
        };
        $stream = app(CallTool::class)->handle(new JsonRpcRequest(1, 'tools/call', ['name' => 'profile']), $this->context($tool));
        iterator_to_array($stream);
        $this->assertSame(1, McpToolCall::query()->count());
        $row = McpToolCall::query()->firstOrFail();
        $this->assertFalse($row->succeeded);
        $this->assertNull($row->world);
    }

    public function test_lifecycle_calls_measure_the_operations_in_the_returned_commit(): void
    {
        $this->actingAs(User::factory()->create());
        $tool = new class extends Tool
        {
            protected string $name = 'apply_change_set';

            public function handle(): ResponseFactory
            {
                return Response::structured(['ok' => true, 'change_set' => ['operations' => [['type' => 'create_quest'], ['type' => 'create_dialog']]]]);
            }
        };
        app(CallTool::class)->handle(new JsonRpcRequest(1, 'tools/call', ['name' => 'apply_change_set']), $this->context($tool));
        $this->assertSame(2, McpToolCall::query()->sole()->operation_count);
    }

    private function context(Tool $tool): ServerContext
    {
        return new ServerContext([], [], 'test', '1', '', 50, 50, [$tool], [], []);
    }

    private function callRow(User $user, array $attributes = []): McpToolCall
    {
        return McpToolCall::factory()->for($user)->create($attributes);
    }
}
