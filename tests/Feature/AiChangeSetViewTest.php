<?php

namespace Tests\Feature;

use App\Models\AiChangeSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
