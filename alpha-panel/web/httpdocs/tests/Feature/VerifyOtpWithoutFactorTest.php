<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyOTP;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class VerifyOtpWithoutFactorTest extends TestCase
{
    private function userWith(bool $totp, bool $passkeys): User
    {
        $user = new class extends User
        {
            public bool $fakePasskeys = false;

            public function hasPasskeysEnabled(): bool
            {
                return $this->fakePasskeys;
            }
        };
        $user->forceFill(['id' => 1, 'otp' => true, 'two_factor_confirmed' => $totp]);
        $user->fakePasskeys = $passkeys;

        return $user;
    }

    private function pass(User $user): Response
    {
        Auth::setUser($user);
        $request = Request::create('/home');
        $request->setLaravelSession($this->app['session.store']);

        return (new VerifyOTP)->handle($request, fn () => response('ok'));
    }

    public function test_user_flagged_for_otp_without_any_factor_is_not_locked_out(): void
    {
        $this->assertSame('ok', $this->pass($this->userWith(totp: false, passkeys: false))->getContent());
    }

    public function test_user_with_a_passkey_is_sent_to_the_challenge(): void
    {
        $this->assertTrue($this->pass($this->userWith(totp: false, passkeys: true))->isRedirect(route('otp.challenge')));
    }

    public function test_user_with_confirmed_totp_is_sent_to_the_challenge(): void
    {
        $this->assertTrue($this->pass($this->userWith(totp: true, passkeys: false))->isRedirect(route('otp.challenge')));
    }
}
