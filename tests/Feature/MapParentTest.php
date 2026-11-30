<?php

namespace Tests\Feature;

use App\Models\Door;
use App\Models\DynamicModel;
use App\Models\Map;
use App\Models\User;
use App\Models\WorldTemplate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MapParentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        WorldTemplate::query()->where('slug', 'retro')->update(['connection_name' => config('database.default')]);
        DynamicModel::setGlobalConnection(config('database.default'));
        Schema::create('maps', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('src')->default('');
            $table->integer('x')->default(10);
            $table->integer('y')->default(10);
            $table->text('battleground')->nullable();
            $table->text('battleground2')->nullable();
            $table->foreignId('respawn_point_id')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/remote/2026_10_24_133923_add_is_city_to_maps_table.php'))->up();
        (require database_path('migrations/remote/2026_11_30_130321_add_parent_map_id_to_maps_table.php'))->up();
        (require database_path('migrations/remote/2026_05_07_220000_create_world_minimap_tables.php'))->up();
        Schema::create('doors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('map_id');
            $table->foreignId('go_map_id');
            $table->integer('x');
            $table->integer('y');
            $table->timestamps();
        });
        Schema::create('respawn_points', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('map_id')->nullable();
            $table->integer('x');
            $table->integer('y');
            $table->integer('max_steps');
            $table->timestamps();
        });
        $this->actingAs(User::query()->create([
            'login' => 'city-editor', 'name' => 'City Editor', 'email' => 'city@example.com',
            'roles' => ['admin'], 'permissions' => ['world.write'], 'src' => 'retro/avatar.png',
        ]))->withSession(['world' => 'retro']);
    }

    protected function tearDown(): void
    {
        DynamicModel::clearGlobalConnection();
        parent::tearDown();
    }

    private function map(string $name): Map
    {
        return Map::query()->create(['name' => $name, 'x' => 10, 'y' => 10]);
    }

    private function root(string $name): Map
    {
        $map = $this->map($name);
        \App\Models\WorldMinimapNode::query()->create(['map_id' => $map->id, 'x' => 0, 'y' => 0]);

        return $map;
    }

    private function door(Map $from, Map $to, int $x = 4, int $y = 4): void
    {
        Door::query()->create(['map_id' => $from->id, 'go_map_id' => $to->id, 'x' => $x, 'y' => $y]);
    }

    public function test_graph_resolves_five_levels_directly_to_surface_and_skips_edges_roots_and_cycles(): void
    {
        $root = $this->root('Miasto');
        $otherRoot = $this->root('Las');
        $previous = $root;
        $floors = [];
        for ($level = 1; $level <= 6; $level++) {
            $floor = $this->map("Poziom $level");
            $this->door($previous, $floor);
            $this->door($floor, $previous);
            $floors[] = $floor;
            $previous = $floor;
        }
        foreach ([[0, 4], [4, 0], [9, 4], [4, 9]] as [$x, $y]) {
            $this->door($root, $this->map("Sąsiad $x $y"), $x, $y);
        }
        $this->door($root, $otherRoot);
        $assignments = app(\App\Services\MapParentService::class)->assignments(config('database.default'));
        $this->assertSame(array_fill_keys(array_map(fn ($map) => $map->id, array_slice($floors, 0, 5)), $root->id), $assignments);
        config(['map_parents.max_depth' => 2]);
        $this->assertCount(2, app(\App\Services\MapParentService::class)->assignments(config('database.default')));
    }

    public function test_existing_manual_parent_is_inherited_by_deeper_unassigned_locations(): void
    {
        $root = $this->root('Miasto');
        $manualRoot = $this->root('Las');
        $cave = $this->map('Jaskinia');
        $floor = $this->map('Piętro');
        $cave->update(['parent_map_id' => $manualRoot->id]);
        $this->door($root, $cave);
        $this->door($cave, $floor);
        $this->assertSame([$floor->id => $manualRoot->id], app(\App\Services\MapParentService::class)->assignments(config('database.default')));
    }

    public function test_multiple_entrances_choose_nearest_root_and_ties_are_deterministic(): void
    {
        $first = $this->root('Pierwszy');
        $second = $this->root('Drugi');
        $via = $this->map('Przedsionek');
        $cave = $this->map('Jaskinia');
        $shared = $this->map('Wspólna');
        $this->door($first, $via);
        $this->door($via, $cave);
        $this->door($second, $cave);
        $this->door($second, $shared);
        $this->door($first, $shared);
        $assignments = app(\App\Services\MapParentService::class)->assignments(config('database.default'));
        $this->assertSame($second->id, $assignments[$cave->id]);
        $this->assertSame($first->id, $assignments[$shared->id]);
    }

    public function test_deleting_surface_map_clears_its_children_parent(): void
    {
        $root = $this->root('Miasto');
        $cave = $this->map('Jaskinia');
        $cave->update(['parent_map_id' => $root->id]);
        $root->delete();
        $this->assertNull($cave->fresh()->parent_map_id);
    }

    public function test_batch_only_fills_nulls_and_does_not_overwrite_a_manual_change_after_dispatch(): void
    {
        $root = $this->root('Miasto');
        $other = $this->root('Las');
        $cave = $this->map('Jaskinia');
        $manual = $this->map('Dom');
        $this->door($root, $cave);
        $this->door($root, $manual);
        $assignments = app(\App\Services\MapParentService::class)->assignments(config('database.default'));
        $manual->update(['parent_map_id' => $other->id]);
        $job = new \App\Jobs\AssignMapParentsChunk('retro', $assignments);
        $job->handle(app(\App\Services\WorldTemplateConnectionResolver::class));
        $this->assertSame($root->id, $cave->fresh()->parent_map_id);
        $this->assertSame($other->id, $manual->fresh()->parent_map_id);
        $this->assertNull($root->fresh()->parent_map_id);
        $job->handle(app(\App\Services\WorldTemplateConnectionResolver::class));
        $this->assertSame($root->id, $cave->fresh()->parent_map_id);
    }

    public function test_dispatcher_uses_configured_batch_size_and_excludes_filled_maps(): void
    {
        $root = $this->root('Miasto');
        for ($i = 0; $i < 3; $i++) {
            $this->door($root, $this->map("Dom $i"));
        }
        config(['map_parents.chunk_size' => 2]);
        \Illuminate\Support\Facades\Bus::fake();
        (new \App\Jobs\AssignMissingMapParentsForWorld('retro'))->handle(app(\App\Services\MapParentService::class), app(\App\Services\WorldTemplateConnectionResolver::class));
        \Illuminate\Support\Facades\Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 2 && count($batch->jobs[0]->assignments) === 2 && count($batch->jobs[1]->assignments) === 1);
    }

    public function test_editor_can_change_and_clear_parent_but_cannot_use_an_interior_or_make_a_cycle(): void
    {
        $root = $this->root('Miasto');
        $cave = $this->map('Jaskinia');
        $this->patch(route('maps.update.parent', $cave->id), ['parent_map_id' => $root->id])->assertSessionHasNoErrors();
        $this->assertSame($root->id, $cave->fresh()->parent_map_id);
        $this->patch(route('maps.update.parent', $root->id), ['parent_map_id' => $root->id])->assertSessionHasErrors('parent_map_id');
        $this->patch(route('maps.update.parent', $root->id), ['parent_map_id' => $cave->id])->assertSessionHasErrors('parent_map_id');
        $this->patch(route('maps.update.parent', $cave->id), ['parent_map_id' => 987654])->assertSessionHasErrors('parent_map_id');
        $this->patch(route('maps.update.parent', $cave->id), ['parent_map_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($cave->fresh()->parent_map_id);
        auth()->logout();
        $this->patchJson(route('maps.update.parent', $cave->id), ['parent_map_id' => $root->id])->assertUnauthorized();
    }

    public function test_index_serializes_parent_and_filters_by_parent_or_missing_parent(): void
    {
        $root = $this->root('Miasto');
        $cave = $this->map('Jaskinia');
        $cave->update(['parent_map_id' => $root->id]);
        $this->get(route('maps.index', ['parent_map_id' => $root->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('maps.data', 1)->where('maps.data.0.parent_map.id', $root->id)->where('maps.data.0.parent_map.name', 'Miasto')
            ->where('filters.parent_map_id', $root->id)->where('parentMapOptions.0.label', 'Miasto ['.$root->id.']'));
        $this->get(route('maps.index', ['parent_map_id' => -1]))->assertOk()->assertInertia(fn (Assert $page) => $page->has('maps.data', 1)->where('maps.data.0.id', $root->id));
    }
}
