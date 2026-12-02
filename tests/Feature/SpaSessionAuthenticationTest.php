<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpaSessionAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private array $spaHeaders = [
        'Origin' => 'http://localhost:3000',
        'Referer' => 'http://localhost:3000/',
        'Accept' => 'application/json',
    ];

    public function test_spa_can_login_read_its_user_and_logout(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->withHeaders($this->spaHeaders)
            ->postJson('/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
            ->assertNoContent();

        $this->withHeaders($this->spaHeaders)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonMissingPath('data.password');

        $this->withHeaders($this->spaHeaders)
            ->postJson('/logout')
            ->assertOk();

        $this->app['auth']->forgetGuards();

        $this->withHeaders($this->spaHeaders)
            ->getJson('/api/v1/me')
            ->assertUnauthorized();
    }

    public function test_login_rejects_invalid_credentials_without_disclosing_account_state(): void
    {
        User::factory()->create(['email' => 'existing@example.test', 'password' => 'correct-horse-battery']);

        $this->withHeaders($this->spaHeaders)
            ->postJson('/login', ['email' => 'existing@example.test', 'password' => 'wrong-password'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Credenciales inválidas.');

        $this->withHeaders($this->spaHeaders)
            ->postJson('/login', ['email' => 'missing@example.test', 'password' => 'wrong-password'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Credenciales inválidas.');
    }

    public function test_csrf_cookie_endpoint_allows_only_configured_credentialed_spa_origins(): void
    {
        $allowed = $this->withHeader('Origin', 'http://localhost:3000')->get('/sanctum/csrf-cookie');
        $allowed->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $denied = $this->withHeader('Origin', 'https://untrusted.example')->get('/sanctum/csrf-cookie');
        $denied->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
