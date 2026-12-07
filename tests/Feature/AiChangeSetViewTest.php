<?php

namespace Tests\Feature;

use App\Models\AiChangeSet;
use App\Models\User;
use App\Services\Mcp\AiChangeSetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AiChangeSetViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_map_preview_uses_signed_assets_without_changing_snapshot_paths(): void
    {
        $assets = new class
        {
            public array $paths = [];

            public function map(string $path): string
            {
                $this->paths[] = $path;

                return 'https://assets.example/village.png?signed=1';
            }
        };
        \App\Facades\AssetUrl::swap($assets);
        $changeSet = AiChangeSet::factory()->create([
            'before_snapshot' => ['maps' => ['1' => ['id' => 1, 'src' => 'maps/village.png']]],
            'after_snapshot' => ['maps' => ['1' => ['id' => 1, 'src' => 'maps/village.png']]],
        ]);
        $review = app(\App\Services\Mcp\AiChangeSetService::class)->review($changeSet);
        $this->assertSame('https://assets.example/village.png?signed=1', $review['map_images']['maps/village.png']);
        $this->assertSame('maps/village.png', $review['before_snapshot']['maps']['1']['src']);
        $this->assertSame(['maps/village.png'], $assets->paths);
    }

    public function test_editor_can_review_commit_snapshots_and_redacted_operations(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $changeSet = AiChangeSet::factory()->for($owner)->create([
            'operations' => [['type' => 'update_map_image', 'data' => ['image_data_uri' => 'data:image/png;base64,PRIVATE']]],
            'before_snapshot' => ['maps' => ['5' => ['name' => 'Przed']]],
            'after_snapshot' => ['maps' => ['5' => ['name' => 'Po']]],
        ]);
        $this->actingAs($viewer)->withSession(['world' => 'retro'])->get(route('ai-change-sets.show', $changeSet))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('AiChangeSet/Show')
            ->where('changeSet.id', $changeSet->id)->where('changeSet.user.name', $owner->name)
            ->where('changeSet.before_snapshot.maps.5.name', 'Przed')->where('changeSet.after_snapshot.maps.5.name', 'Po')
            ->where('changeSet.operations.0.data.image_data_uri', '[image data omitted; 29 bytes]'));
    }

    public function test_commit_access_is_scoped_to_world_and_editor_role(): void
    {
        $changeSet = AiChangeSet::factory()->create(['world' => 'classic']);
        $this->actingAs(User::factory()->create())->withSession(['world' => 'retro'])
            ->get(route('ai-change-sets.show', $changeSet))->assertNotFound();
        $this->post(route('ai-change-sets.revert', $changeSet))->assertNotFound();
        $this->actingAs(User::factory()->create(['roles' => []]))->withSession(['world' => 'classic'])
            ->get(route('ai-change-sets.show', $changeSet))->assertRedirect(route('locked'));
    }

    public function test_index_keeps_world_scope_and_rollback_permissions(): void
    {
        $user = User::factory()->create();
        $changeSet = AiChangeSet::factory()->for($user)->create(['status' => 'applied']);
        AiChangeSet::factory()->create(['world' => 'classic']);
        $this->actingAs($user)->withSession(['world' => 'retro'])->get(route('ai-change-sets.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('changeSets', 1)
            ->where('changeSets.0.id', $changeSet->id)->where('changeSets.0.can_revert', true));
    }

    public function test_large_commits_are_sorted_without_loading_payloads_into_the_database_sort(): void
    {
        $user = User::factory()->create();
        $older = AiChangeSet::factory()->for($user)->create(['created_at' => now()->subDay()]);
        $largeOperations = [['type' => 'create_dialog', 'data' => ['content' => str_repeat('Duży dialog. ', 20000)]]];
        $newest = AiChangeSet::factory()->for($user)->create([
            'created_at' => now(),
            'operations' => $largeOperations,
            'before_snapshot' => ['large' => str_repeat('x', 500000)],
        ]);
        $tied = AiChangeSet::factory()->for($user)->create(['created_at' => $newest->created_at, 'operations' => $largeOperations]);
        AiChangeSet::factory()->create(['world' => 'classic', 'created_at' => now()->addDay()]);
        $expected = collect([$newest, $tied])->sortByDesc('id')->pluck('id')->all();

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $recent = app(AiChangeSetService::class)->recent('retro', null, 2);
            $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'ai_change_sets'))->values();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame($expected, $recent->pluck('id')->all());
        $this->assertSame($largeOperations, $recent->first()->operations);
        $this->assertNotContains($older->id, $recent->pluck('id'));
        $this->assertArrayNotHasKey('before_snapshot', $recent->first()->getAttributes());
        $this->assertCount(2, $queries);
        $this->assertStringContainsString('order by', strtolower($queries[0]));
        $this->assertStringNotContainsString('operations', $queries[0]);
        $this->assertStringNotContainsString('prompt', $queries[0]);
        $this->assertStringNotContainsString('*', $queries[0]);
        $this->assertStringContainsString('operations', $queries[1]);
        $this->assertStringNotContainsString('order by', strtolower($queries[1]));
    }

    public function test_mcp_listing_preserves_author_world_order_and_limits(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $old = AiChangeSet::factory()->for($owner)->create(['created_at' => now()->subDays(3)]);
        $new = AiChangeSet::factory()->for($owner)->create(['created_at' => now()->subDay()]);
        $classic = AiChangeSet::factory()->for($owner)->create(['world' => 'classic', 'created_at' => now()]);
        AiChangeSet::factory()->for($other)->create(['created_at' => now()->addDay()]);
        $service = app(AiChangeSetService::class);

        $this->assertSame([$new->id, $old->id], array_column($service->list($owner, 'retro', 50), 'id'));
        $this->assertSame([$classic->id], array_column($service->list($owner, null, 1), 'id'));
        $this->assertSame([], $service->list($owner, 'missing-world', 50));
        AiChangeSet::factory()->count(55)->for($owner)->create(['world' => 'test']);
        $this->assertCount(50, $service->list($owner, 'test', 100));
    }

    public function test_listing_has_indexes_for_world_and_author_chronology(): void
    {
        $indexes = collect(Schema::getIndexes('ai_change_sets'))->keyBy('name');
        $this->assertSame(['world', 'created_at', 'id'], $indexes['ai_change_sets_world_recent_index']['columns']);
        $this->assertSame(['user_id', 'created_at', 'id'], $indexes['ai_change_sets_user_recent_index']['columns']);
        $this->assertSame(['user_id', 'world', 'created_at', 'id'], $indexes['ai_change_sets_user_world_recent_index']['columns']);
    }
}
