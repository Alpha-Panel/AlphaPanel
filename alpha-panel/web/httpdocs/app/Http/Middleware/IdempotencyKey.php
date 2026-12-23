<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key support for POST endpoints.
 *
 * Clients pass `Idempotency-Key: <unique-string>`. The first request for that
 * key is processed normally; the response (status + body) is cached for 24h.
 * A retry of the same request with the same key replays the original response,
 * preventing duplicate-resource creation when the client retries on transient
 * network failure.
 *
 * This middleware runs before the ability and policy checks of the route, so a
 * replay is only given to the credential that made the original request, for
 * the same method, URL and body. Anything else with that key is a new request.
 * Responses can hold secrets (a new API token, a sign-in link): they are stored
 * encrypted.
 *
 * Skip rules:
 *  - No header → process normally (header is opt-in).
 *  - Non-mutating verbs (GET/HEAD/OPTIONS) → skip.
 *  - Unauthenticated → skip (keyed by user ID).
 */
class IdempotencyKey
{
    private const CACHE_PREFIX = 'idem:';

    private const TTL_SECONDS = 86_400;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        $user = $request->user();

        if ($key === null || $user === null || ! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $key = trim((string) $key);
        if ($key === '' || strlen($key) > 255) {
            return $next($request);
        }

        $cacheKey = self::CACHE_PREFIX.$user->id.':'.hash('sha256', implode("\n", [
            $this->credential($request),
            $request->method(),
            $request->getRequestUri(),
            hash('sha256', $request->getContent().json_encode($request->post())),
            $key,
        ]));

        $cached = $this->cached($cacheKey);
        if ($cached !== null) {
            return new JsonResponse(
                json_decode((string) $cached['body'], true),
                (int) $cached['status'],
                ['Idempotent-Replay' => 'true'],
            );
        }

        /** @var Response $response */
        $response = $next($request);

        if ($response->isSuccessful() || $response->isRedirection()) {
            Cache::put($cacheKey, encrypt([
                'status' => $response->getStatusCode(),
                'body' => (string) $response->getContent(),
            ]), self::TTL_SECONDS);
        }

        return $response;
    }

    /**
     * What the request was authenticated with: the id of the API token, or the
     * browser session.
     */
    private function credential(Request $request): string
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            return 'token:'.$token->getKey();
        }

        return 'session:'.($request->hasSession() ? $request->session()->getId() : '');
    }

    /**
     * @return array{status: mixed, body: mixed}|null
     */
    private function cached(string $cacheKey): ?array
    {
        $stored = Cache::get($cacheKey);

        if (! is_string($stored)) {
            return null;
        }

        try {
            $cached = decrypt($stored);
        } catch (DecryptException) {
            return null;
        }

        return is_array($cached) && isset($cached['status'], $cached['body']) ? $cached : null;
    }
}
