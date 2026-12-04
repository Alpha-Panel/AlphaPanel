<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\OAuthAuthorizationCode;
use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends ApiController
{
    private const ACCESS_TOKEN_TTL_MINUTES = 15;

    private const REFRESH_TOKEN_TTL_DAYS = 30;

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'sometimes|string|max:255',
            'code' => 'sometimes|nullable|string',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if ($user->hasPasskeysEnabled()) {
            throw ValidationException::withMessages([
                'email' => [__('Bu hesapta passkey aktif — parola ile giriş engellenmiştir.')],
            ]);
        }

        if ($user->two_factor_confirmed) {
            $code = (string) $request->input('code', '');

            if ($code === '' || ! $user->confirmTwoFactorAuth($code)) {
                throw ValidationException::withMessages([
                    'code' => [__('Invalid Two Factor Authentication code')],
                ]);
            }
        }

        return response()->json([
            ...$this->issueTokens($request, $user, ['*'], $request->input('device_name', 'alphacenter')),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $request->validate(['refresh_token' => 'required|string']);

        $tokenRow = RefreshToken::where('token_hash', hash('sha256', $request->input('refresh_token')))->first();

        if (! $tokenRow) {
            return response()->json(['message' => 'Invalid or expired refresh token.'], 401);
        }

        // Reuse detection: a rotated (revoked) token presented again means it
        // leaked or was replayed — kill that device's whole chain.
        if ($tokenRow->revoked_at !== null) {
            $tokenRow->revokeFamily();

            return response()->json(['message' => 'Refresh token reuse detected.'], 401);
        }

        if (! $tokenRow->isValid()) {
            return response()->json(['message' => 'Invalid or expired refresh token.'], 401);
        }

        $rotated = RefreshToken::whereKey($tokenRow->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'last_used_at' => now()]);

        if ($rotated !== 1) {
            $tokenRow->revokeFamily();

            return response()->json(['message' => 'Refresh token reuse detected.'], 401);
        }

        return response()->json($this->issueTokens(
            $request,
            $tokenRow->user,
            $tokenRow->scopes ?? ['*'],
            $tokenRow->device_name ?? 'alphacenter-refresh',
            $tokenRow,
        ));
    }

    public function token(Request $request): JsonResponse
    {
        $request->validate([
            'code' => 'required|string',
            'redirect_uri' => 'required|string',
            'code_verifier' => 'sometimes|nullable|string|min:43|max:128',
            'device_name' => 'sometimes|nullable|string|max:255',
        ]);

        $authCode = OAuthAuthorizationCode::where('code', $request->input('code'))->first();

        if (! $authCode || ! $authCode->isValid()) {
            return response()->json(['message' => 'Invalid or expired authorization code.'], 401);
        }

        abort_unless($authCode->redirect_uri === $request->input('redirect_uri'), 400, 'redirect_uri mismatch.');

        if (! $authCode->verifiesPkce($request->input('code_verifier'))) {
            return response()->json(['message' => 'Invalid code_verifier.'], 401);
        }

        $consumed = OAuthAuthorizationCode::whereKey($authCode->id)->whereNull('used_at')->update(['used_at' => now()]);

        if ($consumed !== 1) {
            return response()->json(['message' => 'Invalid or expired authorization code.'], 401);
        }

        return response()->json($this->issueTokens(
            $request,
            $authCode->user,
            $authCode->scopes ?? ['*'],
            $request->input('device_name') ?: 'alphacenter-oauth',
        ));
    }

    /**
     * Mint an access token + rotating refresh token. A rotation passes the
     * previous row so the new one stays in the same family and keeps its
     * scopes, device name and AlphaCenter webhook binding.
     *
     * @param  list<string>  $scopes
     * @return array{access_token: string, refresh_token: string, expires_at: string, scopes: list<string>}
     */
    private function issueTokens(Request $request, User $user, array $scopes, string $deviceName, ?RefreshToken $previous = null): array
    {
        $expiresAt = now()->addMinutes(self::ACCESS_TOKEN_TTL_MINUTES);
        $sanctumToken = $user->createToken($deviceName, $scopes, $expiresAt);
        $rawRefresh = Str::random(64);

        RefreshToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $rawRefresh),
            'scopes' => $scopes,
            'family_id' => $previous?->family_id ?? (string) Str::ulid(),
            'personal_access_token_id' => $sanctumToken->accessToken->id,
            'device_name' => $deviceName,
            'alpha_center_webhook_url' => $previous?->alpha_center_webhook_url,
            'alpha_center_webhook_secret' => $previous?->alpha_center_webhook_secret,
            'expires_at' => now()->addDays(self::REFRESH_TOKEN_TTL_DAYS),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return [
            'access_token' => $sanctumToken->plainTextToken,
            'refresh_token' => $rawRefresh,
            'expires_at' => $expiresAt->toIso8601String(),
            'scopes' => $scopes,
        ];
    }

    /**
     * Identity of the token holder, for API clients (mobile/desktop app,
     * AlphaCenter) to decide which sections to show.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => $user->isAdmin(),
                'roles' => $user->getRoleNames()->values(),
                'permissions' => $user->getAllPermissions()->pluck('name')->values(),
                'token_abilities' => $user->currentAccessToken()?->abilities ?? [],
                'panel_version' => config('app.version', '1.0.0'),
            ],
        ]);
    }

    /**
     * Sign out this device only: revoke the refresh-token family bound to the
     * calling access token. Other devices (mobile app, AlphaCenter) stay
     * signed in. Tokens not created through OAuth/refresh (no family) just
     * lose the current access token.
     */
    public function logout(Request $request): Response
    {
        $accessToken = $request->user()?->currentAccessToken();

        if ($accessToken !== null) {
            RefreshToken::where('personal_access_token_id', $accessToken->getKey())->first()?->revokeFamily();
            $accessToken->delete();
        }

        return response()->noContent();
    }
}
