<?php

namespace Tests\Feature;

use App\Enums\EditorAppearance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EditorAppearanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_account_uses_the_modern_view_by_default(): void
    {
        $user = User::factory()->create();

        $this->assertSame(EditorAppearance::MODERN, $user->refresh()->editor_appearance);
        $this->actingAs($user)
            ->get(route('profile'))
            ->assertOk()
            ->assertViewIs('modern');
    }

    public function test_guest_pages_keep_the_classic_view(): void
    {
        $this->get('/debug-stats/characters')->assertOk()->assertViewIs('app');
    }

    public function test_user_can_switch_to_classic_and_back_to_modern(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patch(route('profile.appearance.update'), ['appearance' => 'classic'])
            ->assertRedirect(route('profile'));

        $this->assertSame(EditorAppearance::CLASSIC, $user->refresh()->editor_appearance);
        $this->get(route('profile'))->assertOk()->assertViewIs('app');

        $this->patch(route('profile.appearance.update'), ['appearance' => 'modern'])
            ->assertRedirect(route('profile'));

        $this->get(route('profile'))->assertOk()->assertViewIs('modern');
    }

    public function test_switching_the_view_does_not_affect_other_accounts(): void
    {
        $other = User::factory()->create();

        $this->actingAs(User::factory()->create())
            ->patch(route('profile.appearance.update'), ['appearance' => 'classic']);

        $this->assertSame(EditorAppearance::MODERN, $other->refresh()->editor_appearance);
    }

    public function test_unknown_view_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patch(route('profile.appearance.update'), ['appearance' => 'inny'])
            ->assertSessionHasErrors('appearance');

        $this->assertSame(EditorAppearance::MODERN, $user->refresh()->editor_appearance);
    }
}
