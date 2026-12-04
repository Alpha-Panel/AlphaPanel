<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * POST /api/auth/sso-link + GET /auth/sso/{token} (AlphaCenter browser handoff).
 *
 * Uses DatabaseTransactions only — destructive database traits are forbidden in this project.
 */
class PanelSsoTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('app.url', 'https://panel.example.test');
    }

    public function test_link_requires_authentication(): void
    {
        $this->postJson('/api/auth/sso-link')->assertUnauthorized();
    }

    public function test_link_requires_panel_sso_ability(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->createToken('t', ['domains:read'])->plainTextToken)
            ->postJson('/api/auth/sso-link')
            ->assertForbidden();
    }

    public function test_link_is_absolute_and_logs_the_user_in_once(): void
    {
        $user = User::factory()->create();

        $response = $this->withToken($user->createToken('t', ['panel:sso'])->plainTextToken)
            ->postJson('/api/auth/sso-link', ['redirect' => '/domains'])
            ->assertOk()
            ->assertJsonStructure(['url', 'expires_at']);

        $url = $response->json('url');
        $this->assertMatchesRegularExpression('#^https://panel\.example\.test/auth/sso/[A-Za-z0-9]{64}$#', $url);
        $path = parse_url($url, PHP_URL_PATH);

        $this->app['auth']->forgetGuards();

        $this->get($path)->assertRedirect('/domains');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame(true, session('otp'));
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'panel_sso_login']);

        auth('web')->logout();

        $this->get($path)->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_expired_link_is_rejected(): void
    {
        $user = User::factory()->create();

        $url = $this->withToken($user->createToken('t', ['panel:sso'])->plainTextToken)
            ->postJson('/api/auth/sso-link')
            ->json('url');

        $this->app['auth']->forgetGuards();
        $this->travel(61)->seconds();

        $this->get(parse_url($url, PHP_URL_PATH))->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeRedirectProvider(): array
    {
        return [
            'protocol relative' => ['//evil.com'],
            'absolute url' => ['https://evil.com'],
            'backslash' => ['/\\evil.com'],
            'no leading slash' => ['domains'],
        ];
    }

    #[DataProvider('unsafeRedirectProvider')]
    public function test_open_redirects_are_rejected(string $redirect): void
    {
        $user = User::factory()->create();

        $this->withToken($user->createToken('t', ['panel:sso'])->plainTextToken)
            ->postJson('/api/auth/sso-link', ['redirect' => $redirect])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('redirect');
    }

    public function test_deleted_user_cannot_redeem_link(): void
    {
        $user = User::factory()->create();

        $url = $this->withToken($user->createToken('t', ['panel:sso'])->plainTextToken)
            ->postJson('/api/auth/sso-link')
            ->json('url');

        $this->app['auth']->forgetGuards();
        $user->tokens()->delete();
        $user->delete();

        $this->get(parse_url($url, PHP_URL_PATH))->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_malformed_token_does_not_match_route(): void
    {
        $this->get('/auth/sso/short')->assertNotFound();
    }
}
