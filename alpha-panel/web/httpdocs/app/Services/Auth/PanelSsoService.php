<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One-time browser login links for AlphaCenter: an API token holder trades its
 * authenticated API session for a short-lived URL that opens a web session.
 * Only the SHA-256 of the token is stored; the token is single use.
 */
class PanelSsoService
{
    public const TTL_SECONDS = 60;

    public const TOKEN_LENGTH = 64;

    /**
     * Relative path only: starts with one "/", no "//" or "/\" (protocol-relative), no whitespace or backslashes.
     */
    public const REDIRECT_PATTERN = '#^/(?![/\\\\])[^\s\\\\]*$#';

    /**
     * @return array{url: string, expires_at: string}
     */
    public function issue(User $user, string $redirect = '/'): array
    {
        $token = Str::random(self::TOKEN_LENGTH);
        $expiresAt = Carbon::now()->addSeconds(self::TTL_SECONDS);

        Cache::put($this->cacheKey($token), [
            'user_id' => $user->id,
            'redirect' => $this->isSafeRedirect($redirect) ? $redirect : '/',
        ], $expiresAt);

        return [
            'url' => rtrim((string) config('app.url'), '/').'/auth/sso/'.$token,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Consume a token. Returns null when it is unknown, expired or already used.
     *
     * @return array{user_id: int, redirect: string}|null
     */
    public function consume(string $token): ?array
    {
        if (strlen($token) !== self::TOKEN_LENGTH) {
            return null;
        }

        $key = $this->cacheKey($token);
        $payload = Cache::lock($key.':lock', 5)->get(fn () => Cache::pull($key));

        return is_array($payload) ? $payload : null;
    }

    public function isSafeRedirect(string $redirect): bool
    {
        return preg_match(self::REDIRECT_PATTERN, $redirect) === 1;
    }

    private function cacheKey(string $token): string
    {
        return 'panel-sso:'.hash('sha256', $token);
    }
}
