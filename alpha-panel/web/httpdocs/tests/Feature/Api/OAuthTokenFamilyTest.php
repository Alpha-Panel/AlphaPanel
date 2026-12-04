<?php

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\V1\HandshakeController;
use App\Models\OAuthAuthorizationCode;
use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class OAuthTokenFamilyTest extends TestCase
{
    use DatabaseTransactions;

    private const CENTER_REDIRECT = 'https://center.example.com/callback';

    protected function setUp(): void
    {
        parent::setUp();

        config(['panel.oauth.redirect_uris' => [self::CENTER_REDIRECT]]);
    }

    /** @param  list<string>|null  $scopes */
    private function exchange(User $user, ?array $scopes = null, string $device = 'dev'): array
    {
        $code = Str::random(64);
        OAuthAuthorizationCode::create([
            'code' => $code,
            'user_id' => $user->id,
            'redirect_uri' => self::CENTER_REDIRECT,
            'scopes' => $scopes,
            'expires_at' => now()->addSeconds(90),
        ]);

        return $this->postJson('/api/v1/auth/token', [
            'code' => $code,
            'redirect_uri' => self::CENTER_REDIRECT,
            'device_name' => $device,
        ])->assertOk()->json();
    }

    public function test_authorize_rejects_unknown_scope(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/oauth/authorize?'.http_build_query([
                'redirect_uri' => self::CENTER_REDIRECT,
                'state' => 's',
                'scope' => 'domains:read root:everything',
            ]))->assertStatus(400);
    }

    public function test_authorize_stores_requested_scopes_on_code(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
            'redirect_uri' => self::CENTER_REDIRECT,
            'state' => 's',
            'scope' => 'domains:read system:read',
        ]))->assertRedirect();

        $this->assertSame(['domains:read', 'system:read'], OAuthAuthorizationCode::where('user_id', $user->id)->latest('id')->first()->scopes);
    }

    public function test_scoped_token_is_limited_and_scope_survives_refresh(): void
    {
        $user = User::factory()->admin()->create();
        $tokens = $this->exchange($user, ['domains:read']);

        $this->assertSame(['domains:read'], $tokens['scopes']);
        $this->withToken($tokens['access_token'])->getJson('/api/v1/dashboard')->assertStatus(403);

        $refreshed = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $tokens['refresh_token']])->assertOk()->json();

        $this->assertSame(['domains:read'], $refreshed['scopes']);
        $this->assertSame(['domains:read'], PersonalAccessToken::findToken($refreshed['access_token'])->abilities);
    }

    public function test_reusing_a_rotated_refresh_token_revokes_the_family(): void
    {
        $user = User::factory()->create();
        $first = $this->exchange($user);
        $second = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $first['refresh_token']])->assertOk()->json();

        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $first['refresh_token']])->assertStatus(401);

        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $second['refresh_token']])->assertStatus(401);
        $this->assertNull(PersonalAccessToken::findToken($second['access_token']));
    }

    public function test_logout_revokes_only_the_calling_device(): void
    {
        $user = User::factory()->create();
        $phone = $this->exchange($user, null, 'phone');
        $center = $this->exchange($user, null, 'center');

        $this->withToken($phone['access_token'])->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $phone['refresh_token']])->assertStatus(401);
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $center['refresh_token']])->assertOk();
    }

    public function test_handshake_requires_admin(): void
    {
        $token = User::factory()->create()->createToken('t', ['*'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/handshake/webhook', [
            'webhook_url' => 'https://center.example.com/webhooks/panel/x',
            'webhook_secret' => Str::random(48),
        ])->assertForbidden();
    }

    public function test_handshake_returns_panel_identity_and_binds_family(): void
    {
        $user = User::factory()->admin()->create();
        $tokens = $this->exchange($user);

        $this->withToken($tokens['access_token'])->postJson('/api/v1/handshake/webhook', [
            'webhook_url' => 'https://center.example.com/webhooks/panel/x',
            'webhook_secret' => Str::random(48),
        ])->assertOk()
            ->assertJsonPath('data.panel_id', HandshakeController::panelId())
            ->assertJsonPath('data.signature_header', 'X-AlphaPanel-Signature');

        $row = RefreshToken::where('token_hash', hash('sha256', $tokens['refresh_token']))->first();
        $this->assertSame('https://center.example.com/webhooks/panel/x', $row->alpha_center_webhook_url);
    }

    public function test_handshake_rejects_plain_http_and_short_secret(): void
    {
        $token = User::factory()->admin()->create()->createToken('t', ['*'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/handshake/webhook', [
            'webhook_url' => 'http://center.example.com/hook',
            'webhook_secret' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors(['webhook_url', 'webhook_secret']);
    }
}
