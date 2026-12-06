<?php

namespace Tests\Feature;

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
