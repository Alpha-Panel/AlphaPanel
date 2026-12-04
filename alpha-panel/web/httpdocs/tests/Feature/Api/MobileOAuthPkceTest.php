<?php

namespace Tests\Feature\Api;

use App\Models\OAuthAuthorizationCode;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileOAuthPkceTest extends TestCase
{
    use DatabaseTransactions;

    private const APP_REDIRECT = 'alphapanel://oauth/callback';

    protected function setUp(): void
    {
        parent::setUp();

        config(['panel.oauth.redirect_uris' => [self::APP_REDIRECT, 'https://center.example.com/callback']]);
    }

    private function challengeFor(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function codeFor(User $user, ?string $challenge, string $redirect = self::APP_REDIRECT): string
    {
        $code = Str::random(64);

        OAuthAuthorizationCode::create([
            'code' => $code,
            'user_id' => $user->id,
            'redirect_uri' => $redirect,
            'code_challenge' => $challenge,
            'code_challenge_method' => $challenge ? 'S256' : null,
            'expires_at' => now()->addSeconds(90),
        ]);

        return $code;
    }

    public function test_authorize_requires_challenge_for_app_scheme(): void
    {
        $this->get('/oauth/authorize?'.http_build_query(['redirect_uri' => self::APP_REDIRECT, 'state' => 'x']))
            ->assertStatus(400);
    }

    public function test_authorize_rejects_plain_method(): void
    {
        $this->get('/oauth/authorize?'.http_build_query([
            'redirect_uri' => self::APP_REDIRECT,
            'state' => 'x',
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'plain',
        ]))->assertStatus(400);
    }

    public function test_logged_in_user_is_never_silently_authorized_for_app(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
            'redirect_uri' => self::APP_REDIRECT,
            'state' => 'st',
            'code_challenge' => $this->challengeFor(str_repeat('v', 64)),
            'code_challenge_method' => 'S256',
        ]))->assertOk()->assertViewIs('oauth.consent');

        $this->assertSame(0, OAuthAuthorizationCode::where('user_id', $user->id)->count());
    }

    public function test_approve_requires_authentication(): void
    {
        $this->post('/oauth/authorize/approve', [
            'redirect_uri' => self::APP_REDIRECT,
            'state' => 'st',
            'code_challenge' => $this->challengeFor(str_repeat('v', 64)),
            'code_challenge_method' => 'S256',
        ])->assertRedirect(route('login'));
    }

    public function test_approved_consent_issues_code_bound_to_challenge(): void
    {
        $user = User::factory()->create();
        $challenge = $this->challengeFor(str_repeat('v', 64));

        $response = $this->actingAs($user)->post('/oauth/authorize/approve', [
            'redirect_uri' => self::APP_REDIRECT,
            'state' => 'st',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        $response->assertRedirect();
        $this->assertStringStartsWith(self::APP_REDIRECT.'?code=', $response->headers->get('Location'));
        $this->assertSame($challenge, OAuthAuthorizationCode::where('user_id', $user->id)->latest('id')->value('code_challenge'));
    }

    public function test_token_exchange_with_valid_verifier(): void
    {
        $user = User::factory()->create();
        $verifier = Str::random(64);
        $code = $this->codeFor($user, $this->challengeFor($verifier));

        $this->postJson('/api/v1/auth/token', [
            'code' => $code,
            'redirect_uri' => self::APP_REDIRECT,
            'code_verifier' => $verifier,
            'device_name' => 'Pixel 9',
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token', 'expires_at']);

        $this->assertSame('Pixel 9', $user->tokens()->latest('id')->value('name'));
    }

    public function test_token_exchange_rejects_wrong_or_missing_verifier(): void
    {
        $user = User::factory()->create();
        $code = $this->codeFor($user, $this->challengeFor(Str::random(64)));

        $this->postJson('/api/v1/auth/token', ['code' => $code, 'redirect_uri' => self::APP_REDIRECT, 'code_verifier' => Str::random(64)])
            ->assertStatus(401);
        $this->postJson('/api/v1/auth/token', ['code' => $code, 'redirect_uri' => self::APP_REDIRECT])
            ->assertStatus(401);
    }

    public function test_code_cannot_be_redeemed_twice(): void
    {
        $user = User::factory()->create();
        $verifier = Str::random(64);
        $code = $this->codeFor($user, $this->challengeFor($verifier));
        $payload = ['code' => $code, 'redirect_uri' => self::APP_REDIRECT, 'code_verifier' => $verifier];

        $this->postJson('/api/v1/auth/token', $payload)->assertOk();
        $this->postJson('/api/v1/auth/token', $payload)->assertStatus(401);
    }

    public function test_confidential_client_without_challenge_still_works(): void
    {
        $user = User::factory()->create();
        $code = $this->codeFor($user, null, 'https://center.example.com/callback');

        $this->postJson('/api/v1/auth/token', ['code' => $code, 'redirect_uri' => 'https://center.example.com/callback'])
            ->assertOk();
    }

    public function test_me_returns_identity(): void
    {
        $user = User::factory()->admin()->create();
        $token = $user->createToken('app', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.is_admin', true)
            ->assertJsonStructure(['data' => ['roles', 'permissions', 'token_abilities', 'panel_version']]);
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/v1/me')->assertStatus(401);
    }
}
