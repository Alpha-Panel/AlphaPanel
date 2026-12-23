<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * API counterpart of VerifyOTP.
 *
 * The API also accepts the browser session (statefulApi), and Sanctum gives
 * such a request every token ability. A session that has passed the password
 * but not yet the second factor must not get that far: it could create an API
 * token or a sign-in link and skip the second factor for good. Requests that
 * carry a personal access token are not affected.
 */
class EnsureSessionPassedSecondFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->currentAccessToken() instanceof TransientToken) {
            return $next($request);
        }

        $verified = $request->hasSession() && $request->session()->get('otp');

        // Same condition as VerifyOTP applies to the web routes.
        if ($user->otp && $user->hasSecondFactor() && ! $verified) {
            return response()->json(['message' => __('Two-factor verification required.')], 403);
        }

        return $next($request);
    }
}
