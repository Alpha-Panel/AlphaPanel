<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\PanelSsoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PanelSsoLoginController extends Controller
{
    /**
     * Redeem a one-time SSO link issued via POST /api/auth/sso-link.
     *
     * The link already proves an authenticated API session, so the OTP challenge is
     * marked as passed, the same way a passkey login does.
     */
    public function __invoke(Request $request, string $token, PanelSsoService $sso): RedirectResponse
    {
        $payload = $sso->consume($token);
        $user = $payload ? User::find($payload['user_id']) : null;

        if (! $user) {
            return redirect()->route('login')->with('error', __('This sign-in link is invalid or has expired.'));
        }

        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('otp', true);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'panel_sso_login',
            'summary' => "Signed in via AlphaCenter SSO link as {$user->email}.",
            'ip_address' => $request->ip(),
        ]);

        $redirect = $sso->isSafeRedirect($payload['redirect']) ? $payload['redirect'] : '/';

        return redirect()->to($redirect);
    }
}
