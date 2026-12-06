<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WorldTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class LoginIntendedRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_back_to_the_requested_page_after_oauth_login(): void
    {
        $this->get('/dashboard?tab=activity')->assertRedirect(route('login'));

        $this->mockOAuthUser(['map_editor_access' => true]);

        $this->get('/login/callback')->assertRedirect(url('/dashboard?tab=activity'));
        $this->assertAuthenticated();
    }

    public function test_login_without_intended_url_redirects_to_dashboard(): void
    {
        $this->mockOAuthUser(['map_editor_access' => true]);

        $this->get('/login/callback')->assertRedirect(route('dashboard'));
    }

    public function test_login_restores_the_last_world_selected_by_the_user(): void
    {
        $this->createWorld('retro');
        $this->createWorld('classic');
        config(['world_templates.default' => 'retro']);

        $this->mockOAuthUser(['map_editor_access' => true]);
        $this->get('/login/callback');
        $this->post('/switch-world', ['world' => 'classic'])->assertRedirect();

        $this->assertSame('classic', User::query()->find(987654)->last_world);

        $this->flushSession();
        auth()->logout();

        $this->get('/login/callback');

        $this->assertSame('classic', session('world'));
    }

    public function test_login_falls_back_to_default_world_when_last_world_is_no_longer_visible(): void
    {
        $this->createWorld('retro');
        $this->createWorld('classic', isVisible: false);
        config(['world_templates.default' => 'retro']);

        $this->mockOAuthUser(['map_editor_access' => true]);
        $this->get('/login/callback');
        User::query()->find(987654)->update(['last_world' => 'classic']);

        $this->flushSession();
        auth()->logout();

        $this->get('/login/callback');

        $this->assertSame('retro', session('world'));
    }

    private function createWorld(string $slug, bool $isVisible = true): WorldTemplate
    {
        return WorldTemplate::query()->updateOrCreate(['slug' => $slug], [
            'name' => $slug, 'connection_name' => $slug,
            'remote_database_server' => 'main1', 'database_name' => $slug,
            'is_active' => true, 'is_visible' => $isVisible, 'is_production' => false,
        ]);
    }

    private function mockOAuthUser(array $payload): void
    {
        $payload = array_merge([
            'name' => 'Intended Redirect Tester',
            'login' => 'intended-redirect',
            'src' => 'avatar.png',
            'roles' => [],
            'permissions' => [],
            'email' => 'intended-redirect@example.com',
        ], $payload);

        $oauthUser = (new SocialiteUser)->setRaw($payload)->map([
            'id' => 987654,
            'name' => $payload['name'],
            'email' => $payload['email'],
        ]);

        $provider = Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('user')->andReturn($oauthUser);

        Socialite::shouldReceive('driver')->with('laravelpassport')->andReturn($provider);
    }
}
