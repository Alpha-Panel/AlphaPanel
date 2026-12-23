<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The API accepts the browser session as well as tokens. A session that has
 * passed the password but not the second factor must stay out of it, or it
 * could mint a token or a sign-in link and never be asked for the factor.
 */
class ApiSessionSecondFactorTest extends TestCase
{
    use DatabaseTransactions;

    /** Sent by the panel's own pages; makes Sanctum load the session for the request. */
    private const FROM_PANEL = ['Origin' => 'http://localhost'];

    public function test_a_session_waiting_for_the_second_factor_is_refused(): void
    {
        $user = $this->user(twoFactor: true);

        $this->actingAs($user)->getJson('/api/api-tokens', self::FROM_PANEL)->assertForbidden();
        $this->actingAs($user)->getJson('/api/me', self::FROM_PANEL)->assertForbidden();
    }

    public function test_such_a_session_can_create_neither_a_token_nor_a_sign_in_link(): void
    {
        $user = $this->user(twoFactor: true);

        $this->actingAs($user)
            ->postJson('/api/api-tokens', ['name' => 'bypass', 'abilities' => ['*']], self::FROM_PANEL)
            ->assertForbidden();

        $this->actingAs($user)->postJson('/api/auth/sso-link', [], self::FROM_PANEL)->assertForbidden();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_session_that_passed_the_second_factor_is_served(): void
    {
        $user = $this->user(twoFactor: true);

        $this->actingAs($user)
            ->withSession(['otp' => true])
            ->getJson('/api/api-tokens', self::FROM_PANEL)
            ->assertOk();
    }

    public function test_a_session_of_a_user_without_a_second_factor_is_served(): void
    {
        $this->actingAs($this->user(twoFactor: false))->getJson('/api/api-tokens', self::FROM_PANEL)->assertOk();
    }

    public function test_a_user_flagged_for_otp_without_any_factor_is_not_locked_out(): void
    {
        $user = $this->user(twoFactor: false);
        $user->forceFill(['otp' => true])->save();

        $this->actingAs($user)->getJson('/api/api-tokens', self::FROM_PANEL)->assertOk();
    }

    public function test_a_personal_access_token_is_not_asked_for_the_session_state(): void
    {
        $user = $this->user(twoFactor: true);
        $token = $user->createToken('cli', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/api-tokens')->assertOk();
    }

    private function user(bool $twoFactor): User
    {
        $name = 'second-factor-'.bin2hex(random_bytes(5));

        $user = User::factory()->create(['username' => $name, 'email' => "{$name}@example.com", 'admin' => true]);
        $user->forceFill(['otp' => $twoFactor, 'two_factor_confirmed' => $twoFactor])->save();

        return $user;
    }
}
