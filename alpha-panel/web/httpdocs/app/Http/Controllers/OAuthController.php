<?php

namespace App\Http\Controllers;

use App\Models\OAuthAuthorizationCode;
use App\Models\SecuritySetting;
use App\Models\User;
use App\Services\LoginSecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class OAuthController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        abort_unless($request->filled('redirect_uri') && filter_var($request->redirect_uri, FILTER_VALIDATE_URL), 400, 'Invalid redirect_uri.');
        abort_unless(in_array($request->redirect_uri, config('panel.oauth.redirect_uris'), true), 400, 'Unregistered redirect_uri.');
        abort_unless($request->filled('state'), 400, 'state required.');

        $pkce = $this->pkceFrom($request, $request->redirect_uri);
        $scopes = $this->scopesFrom($request);

        if (Auth::check()) {
            // Public clients (custom scheme / loopback) cannot be authenticated —
            // any app can claim alphapanel://. Never mint a code silently from an
            // existing browser session; the user must approve explicitly.
            if ($this->isPublicClient($request->redirect_uri)) {
                return view('oauth.consent', [
                    'redirect_uri' => $request->redirect_uri,
                    'state' => $request->state,
                    'code_challenge' => $pkce['code_challenge'],
                    'code_challenge_method' => $pkce['code_challenge_method'],
                    'scope' => $request->input('scope'),
                    'scopes' => $scopes,
                    'user' => Auth::user(),
                    'deny_url' => $request->redirect_uri.'?'.http_build_query(['error' => 'access_denied', 'state' => $request->state]),
                ]);
            }

            return $this->issueCodeAndRedirect(Auth::user(), $request->redirect_uri, $request->state, $pkce, $scopes);
        }

        return view('oauth.authorize', [
            'scope' => $request->input('scope'),
            'redirect_uri' => $request->redirect_uri,
            'state' => $request->state,
            'code_challenge' => $pkce['code_challenge'],
            'code_challenge_method' => $pkce['code_challenge_method'],
            'captcha' => $this->captchaConfig(),
        ]);
    }

    public function checkUser(Request $request): JsonResponse
    {
        $request->validate([
            'login' => 'required|string|max:255',
        ]);

        $user = User::where('email', $request->input('login'))
            ->orWhere('username', $request->input('login'))
            ->first();

        if (! $user) {
            return response()->json(['found' => false]);
        }

        $hasWebauthn = $user->hasPasskeysEnabled();

        return response()->json([
            'found' => true,
            'email' => $hasWebauthn ? $user->email : null,
            'has_webauthn' => $hasWebauthn,
            'has_password' => ! is_null($user->password),
        ]);
    }

    public function submit(Request $request, LoginSecurityService $security): RedirectResponse
    {
        $rules = [
            'login' => 'required|string|max:255',
            'password' => 'required|string',
            'redirect_uri' => 'required|string|max:255',
            'state' => 'required|string',
            'code_challenge' => 'sometimes|nullable|string',
            'code_challenge_method' => 'sometimes|nullable|string',
            'scope' => 'sometimes|nullable|string|max:1000',
            'code' => 'sometimes|nullable|string',
        ];

        $settings = SecuritySetting::instance();

        if ($settings->isCaptchaEnabled()) {
            $rules['captcha_token'] = 'required|string';
        }

        $validated = $request->validate($rules);

        abort_unless(in_array($validated['redirect_uri'], config('panel.oauth.redirect_uris'), true), 400, 'Unregistered redirect_uri.');

        $pkce = $this->pkceFrom($request, $validated['redirect_uri']);
        $scopes = $this->scopesFrom($request);

        if ($settings->isCaptchaEnabled()) {
            if (! $security->verifyCaptcha($validated['captcha_token'], $request->ip())) {
                return back()
                    ->withInput($request->only('login', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope'))
                    ->withErrors(['captcha_token' => 'Captcha doğrulaması başarısız. Lütfen tekrar deneyin.']);
            }
        }

        $user = User::where('email', $validated['login'])
            ->orWhere('username', $validated['login'])
            ->first();

        if (! $user || ! $user->password || ! Hash::check($validated['password'], $user->password)) {
            return back()
                ->withInput($request->only('login', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope'))
                ->withErrors(['login' => 'Kimlik bilgileri hatalı.']);
        }

        if ($user->hasPasskeysEnabled()) {
            return back()
                ->withInput($request->only('login', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope'))
                ->withErrors(['login' => 'Bu hesapta passkey aktif — parola ile giriş engellenmiştir.']);
        }

        if ($user->two_factor_confirmed) {
            $code = (string) ($validated['code'] ?? '');

            if ($code === '' || ! $user->confirmTwoFactorAuth($code)) {
                return back()
                    ->withInput($request->only('login', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope'))
                    ->withErrors(['code' => __('Invalid Two Factor Authentication code')]);
            }
        }

        return $this->issueCodeAndRedirect($user, $validated['redirect_uri'], $validated['state'], $pkce, $scopes);
    }

    /**
     * Explicit approval from the consent page shown to a signed-in user.
     */
    public function approve(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'redirect_uri' => 'required|string|max:255',
            'state' => 'required|string',
        ]);

        abort_unless(in_array($validated['redirect_uri'], config('panel.oauth.redirect_uris'), true), 400, 'Unregistered redirect_uri.');

        $pkce = $this->pkceFrom($request, $validated['redirect_uri']);
        $scopes = $this->scopesFrom($request);

        return $this->issueCodeAndRedirect($request->user(), $validated['redirect_uri'], $validated['state'], $pkce, $scopes);
    }

    /**
     * Space-separated `scope` → validated ability list; absent → ['*'].
     *
     * @return list<string>
     */
    private function scopesFrom(Request $request): array
    {
        $raw = trim((string) $request->input('scope', ''));

        if ($raw === '' || $raw === '*') {
            return ['*'];
        }

        $scopes = array_values(array_unique(preg_split('/\s+/', $raw)));
        $unknown = array_diff($scopes, config('panel.oauth.abilities'));

        abort_unless($unknown === [], 400, 'Unknown scope: '.implode(' ', $unknown));

        return $scopes;
    }

    private function isPublicClient(string $redirectUri): bool
    {
        return parse_url($redirectUri, PHP_URL_SCHEME) !== 'https';
    }

    /**
     * PKCE (RFC 7636). Only S256 is accepted. Public clients — any redirect_uri
     * that is not https (custom app scheme, loopback) — must send a challenge,
     * since they cannot keep a client secret.
     *
     * @return array{code_challenge: ?string, code_challenge_method: ?string}
     */
    private function pkceFrom(Request $request, string $redirectUri): array
    {
        $challenge = $request->input('code_challenge');
        $isPublicClient = $this->isPublicClient($redirectUri);

        if (! is_string($challenge) || $challenge === '') {
            abort_if($isPublicClient, 400, 'code_challenge required for this redirect_uri.');

            return ['code_challenge' => null, 'code_challenge_method' => null];
        }

        abort_unless($request->input('code_challenge_method') === 'S256', 400, 'code_challenge_method must be S256.');
        abort_unless(preg_match('/\A[A-Za-z0-9_-]{43,128}\z/', $challenge) === 1, 400, 'Invalid code_challenge.');

        return ['code_challenge' => $challenge, 'code_challenge_method' => 'S256'];
    }

    /**
     * @param  array{code_challenge: ?string, code_challenge_method: ?string}  $pkce
     * @param  list<string>  $scopes
     */
    private function issueCodeAndRedirect(User $user, string $redirectUri, string $state, array $pkce, array $scopes): RedirectResponse
    {
        $code = Str::random(64);

        OAuthAuthorizationCode::create([
            'code' => $code,
            'user_id' => $user->id,
            'redirect_uri' => $redirectUri,
            ...$pkce,
            'scopes' => $scopes,
            'expires_at' => now()->addSeconds(90),
        ]);

        return redirect($redirectUri.'?'.http_build_query([
            'code' => $code,
            'state' => $state,
        ]));
    }

    /** @return array{provider:string,site_key:string,recaptcha_version?:string}|null */
    private function captchaConfig(): ?array
    {
        $settings = SecuritySetting::instance();

        if (! $settings->isCaptchaEnabled()) {
            return null;
        }

        $config = [
            'provider' => $settings->captcha_provider,
            'site_key' => $settings->captcha_provider === 'turnstile'
                ? $settings->turnstile_site_key
                : $settings->recaptcha_site_key,
        ];

        if ($settings->captcha_provider === 'recaptcha') {
            $config['recaptcha_version'] = $settings->recaptcha_version ?? 'v2';
        }

        return $config;
    }
}
