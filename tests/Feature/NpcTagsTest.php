<?php

namespace Tests\Feature;

use App\Enums\NpcTag;
use App\Models\DynamicModel;
use App\Models\Npc;
use App\Models\User;
use App\Models\WorldTemplate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NpcTagsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        WorldTemplate::query()->where('slug', 'retro')->update(['connection_name' => config('database.default')]);
        DynamicModel::setGlobalConnection(config('database.default'));
        Schema::create('npcs', function (Blueprint $table): void {
            $table->id();
            $table->boolean('manually_group_detached')->default(false);
            $table->boolean('enabled')->default(true);
            $table->boolean('auto_start_dialog')->default(false);
            $table->integer('auto_start_dialog_range')->default(1);
            $table->timestamps();
        });
        (require database_path('migrations/remote/2026_11_30_151327_create_npc_tags_table.php'))->up();
        $this->actingAs(User::query()->create([
            'login' => 'tag-editor', 'name' => 'Tag Editor', 'email' => 'tags@example.com',
            'roles' => ['admin'], 'permissions' => ['world.write'], 'src' => 'retro/avatar.png',
        ]))->withSession(['world' => 'retro']);
    }

    protected function tearDown(): void
    {
        DynamicModel::clearGlobalConnection();
        parent::tearDown();
    }

    public function test_editor_can_save_replace_and_clear_multiple_tags_for_one_npc(): void
    {
        $npc = Npc::query()->create();
        $other = Npc::query()->create();
        $other->tags()->create(['tag' => NpcTag::MAIL]);
        $this->patch(route('npcs.tags.update', $npc->id), ['tags' => ['SHOP', 'TELEPORT']])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEqualsCanonicalizing([NpcTag::SHOP, NpcTag::TELEPORT], $npc->tags()->get()->pluck('tag')->all());
        $this->patch(route('npcs.tags.update', $npc->id), ['tags' => ['HEAL']])->assertSessionHasNoErrors();
        $this->assertSame([NpcTag::HEAL], $npc->tags()->get()->pluck('tag')->all());
        $this->patch(route('npcs.tags.update', $npc->id), ['tags' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $npc->tags()->count());
        $this->assertSame([NpcTag::MAIL], $other->tags()->get()->pluck('tag')->all());
    }

    public function test_invalid_and_duplicate_tags_are_rejected_without_losing_existing_tags(): void
    {
        $npc = Npc::query()->create();
        $npc->tags()->create(['tag' => NpcTag::SHOP]);
        foreach ([['QUEST'], ['SHOP', 'SHOP'], 'SHOP', null] as $tags) {
            $this->patchJson(route('npcs.tags.update', $npc->id), ['tags' => $tags])->assertUnprocessable();
            $this->assertSame([NpcTag::SHOP], $npc->tags()->get()->pluck('tag')->all());
        }
        $this->patchJson(route('npcs.tags.update', $npc->id), [])->assertUnprocessable();
    }

    public function test_tags_are_removed_with_npc_and_guest_cannot_change_them(): void
    {
        $npc = Npc::query()->create();
        $npc->tags()->create(['tag' => NpcTag::SHOP]);
        auth()->logout();
        $this->patchJson(route('npcs.tags.update', $npc->id), ['tags' => []])->assertUnauthorized();
        $this->assertSame(1, $npc->tags()->count());
        $npc->delete();
        $this->assertDatabaseCount('npc_tags', 0);
    }
}
