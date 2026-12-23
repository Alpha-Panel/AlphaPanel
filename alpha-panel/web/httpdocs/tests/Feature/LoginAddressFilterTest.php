<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\LoginIpRule;
use App\Models\OAuthAuthorizationCode;
use App\Models\SecuritySetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The address a sign-in comes from is the address the connection comes from.
 * A header that names another one is believed only from a proxy that was
 * configured, and every way to sign in with a password obeys the filter.
 */
class LoginAddressFilterTest extends TestCase
{
    use DatabaseTransactions;

    private const ALLOWED = '203.0.113.10';

    private const ELSEWHERE = '198.51.100.7';

    /** A container on the network the panel shares with the hosted sites. */
    private const NEIGHBOUR = '172.18.0.9';

    private const PASSWORD = 'not-a-real-password';

    private const APP_CALLBACK = 'https://app.example/callback';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'honeypot.enabled' => false,
            'panel.oauth.redirect_uris' => [self::APP_CALLBACK],
        ]);

        Route::get('/__address', fn () => request()->ip());
    }

    /** @return array<string, array{string}> */
    public static function privateAddresses(): array
    {
        return [
            'a container next to the panel' => [self::NEIGHBOUR],
            'the gateway of the container network' => ['172.18.0.1'],
            'a machine on the private network' => ['10.8.0.4'],
            'a machine on a home network' => ['192.168.1.20'],
            'the panel itself' => ['127.0.0.1'],
        ];
    }

    #[DataProvider('privateAddresses')]
    public function test_an_address_named_in_a_header_is_not_believed(string $address): void
    {
        $this->assertNull(config('trustedproxy.proxies'));

        $this->connectingFrom($address, self::ALLOWED)->get('/__address')->assertContent($address);
    }

    public function test_a_proxy_that_was_configured_is_believed_and_no_other(): void
    {
        config(['trustedproxy.proxies' => self::NEIGHBOUR.', 192.0.2.1']);

        $this->connectingFrom(self::NEIGHBOUR, self::ALLOWED)->get('/__address')->assertContent(self::ALLOWED);
        $this->connectingFrom('172.18.0.10', self::ALLOWED)->get('/__address')->assertContent('172.18.0.10');
    }

    public function test_the_filter_is_not_passed_by_naming_an_allowed_address(): void
    {
        $user = $this->someone();
        $this->allowOnly(self::ALLOWED);

        $this->connectingFrom(self::NEIGHBOUR, self::ALLOWED)
            ->post('/login', ['login' => $user->email, 'password' => self::PASSWORD])
            ->assertSessionHasErrors(['login' => __('Access denied from your IP address.')]);

        $this->assertGuest();
    }

    public function test_an_allowed_address_signs_in(): void
    {
        $user = $this->someone();
        $this->allowOnly(self::ALLOWED);

        $this->connectingFrom(self::ALLOWED)
            ->post('/login', ['login' => $user->email, 'password' => self::PASSWORD])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_the_api_sign_in_obeys_the_filter(): void
    {
        $user = $this->someone();
        $this->allowOnly(self::ALLOWED);

        $this->apiSignIn($user, self::ELSEWHERE)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['login' => __('Access denied from your IP address.')]);

        $this->assertSame(0, $user->tokens()->count());

        $this->apiSignIn($user, self::ALLOWED)->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_the_sign_in_form_of_the_app_obeys_the_filter(): void
    {
        $user = $this->someone();
        $this->allowOnly(self::ALLOWED);

        $this->appSignIn($user, self::ELSEWHERE)
            ->assertSessionHasErrors(['login' => __('Access denied from your IP address.')]);

        $this->assertSame(0, OAuthAuthorizationCode::where('user_id', $user->id)->count());

        $this->appSignIn($user, self::ALLOWED)->assertRedirectContains(self::APP_CALLBACK.'?code=');

        $this->assertSame(1, OAuthAuthorizationCode::where('user_id', $user->id)->count());
    }

    public function test_a_refused_address_is_refused_on_every_sign_in(): void
    {
        $user = $this->someone();
        SecuritySetting::instance()->update(['ip_filter_mode' => 'blacklist']);
        LoginIpRule::create(['ip_address' => self::ELSEWHERE]);

        $this->apiSignIn($user, self::ELSEWHERE)->assertUnprocessable()->assertJsonValidationErrors(['login']);
        $this->appSignIn($user, self::ELSEWHERE)->assertSessionHasErrors(['login']);

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, OAuthAuthorizationCode::where('user_id', $user->id)->count());

        $this->apiSignIn($user, self::ALLOWED)->assertOk();
    }

    public function test_a_password_reset_does_not_sign_in_from_an_address_that_may_not(): void
    {
        $user = $this->someone();
        $this->allowOnly(self::ALLOWED);

        $reset = fn (string $address): TestResponse => $this->connectingFrom($address)->post('/password/reset', [
            'token' => app('auth.password.broker')->createToken($user),
            'email' => $user->email,
            'password' => 'another-password-1A!',
            'password_confirmation' => 'another-password-1A!',
        ]);

        $reset(self::ELSEWHERE)->assertSessionHasErrors(['login' => __('Access denied from your IP address.')]);

        $this->assertGuest();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));

        $reset(self::ALLOWED)->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_refresh_continues_a_sign_in_and_is_not_a_new_one(): void
    {
        // As with a browser session, the filter is asked where a sign-in
        // starts. What a token may be used from is the token's own address rules.
        $user = $this->someone();
        $this->allowOnly(self::ALLOWED);

        $refreshToken = $this->apiSignIn($user, self::ALLOWED)->assertOk()->json('refresh_token');

        $this->connectingFrom(self::ELSEWHERE)
            ->postJson('/api/auth/refresh', ['refresh_token' => $refreshToken])
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_a_refused_sign_in_is_written_to_the_audit_log_a_few_times_a_minute(): void
    {
        $user = $this->someone();
        $this->allowOnly(self::ALLOWED);
        $refusals = fn (): int => AuditLog::where('action', 'login_ip_denied')->where('ip_address', self::ELSEWHERE)->count();
        $before = $refusals();

        for ($i = 0; $i < 8; $i++) {
            $this->connectingFrom(self::ELSEWHERE)
                ->post('/login', ['login' => $user->email, 'password' => self::PASSWORD])
                ->assertSessionHasErrors('login');
        }

        $this->assertSame(5, $refusals() - $before);

        $entry = AuditLog::where('action', 'login_ip_denied')->where('ip_address', self::ELSEWHERE)->latest('id')->first();

        $this->assertSame('Sign-in refused by the login IP filter: POST /login', $entry->summary);
        $this->assertNull($entry->user_id);
        $this->assertStringNotContainsString($user->email, (string) $entry->summary.$entry->details);
    }

    public function test_the_token_of_a_refused_login_link_is_not_written_to_the_audit_log(): void
    {
        $this->allowOnly(self::ALLOWED);
        $token = str_repeat('t', 64);

        $this->connectingFrom(self::ELSEWHERE)->get('/auth/sso/'.$token);

        $entry = AuditLog::where('action', 'login_ip_denied')->where('ip_address', self::ELSEWHERE)->latest('id')->first();

        $this->assertSame('Sign-in refused by the login IP filter: GET /auth/sso/{token}', $entry->summary);
        $this->assertStringNotContainsString($token, $entry->summary.$entry->details);
    }

    public function test_with_the_filter_off_every_address_signs_in(): void
    {
        $user = $this->someone();

        $this->apiSignIn($user, self::ELSEWHERE)->assertOk();
        $this->appSignIn($user, self::ELSEWHERE)->assertRedirectContains(self::APP_CALLBACK.'?code=');
    }

    private function someone(): User
    {
        $name = 'address-'.bin2hex(random_bytes(5));

        return User::factory()->create([
            'username' => $name,
            'email' => "{$name}@example.com",
            'password' => self::PASSWORD,
        ]);
    }

    private function allowOnly(string $address): void
    {
        SecuritySetting::instance()->update(['ip_filter_mode' => 'whitelist']);
        LoginIpRule::create(['ip_address' => $address]);
    }

    private function connectingFrom(string $address, ?string $namedInHeader = null): static
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        return $namedInHeader === null
            ? $this->withoutHeader('X-Forwarded-For')
            : $this->withHeader('X-Forwarded-For', $namedInHeader);
    }

    private function apiSignIn(User $user, string $address): TestResponse
    {
        return $this->connectingFrom($address)
            ->postJson('/api/auth/login', ['email' => $user->email, 'password' => self::PASSWORD]);
    }

    private function appSignIn(User $user, string $address): TestResponse
    {
        return $this->connectingFrom($address)->post('/oauth/authorize', [
            'login' => $user->email,
            'password' => self::PASSWORD,
            'redirect_uri' => self::APP_CALLBACK,
            'state' => 'state-of-the-app',
        ]);
    }
}
