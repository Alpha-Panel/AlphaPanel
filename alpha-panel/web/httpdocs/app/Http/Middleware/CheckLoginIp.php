<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Services\LoginSecurityService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CheckLoginIp
{
    public function __construct(private LoginSecurityService $security) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->security->isIpAllowed($request->ip())) {
            // No more than a few a minute for one address: a refused address is one that keeps trying.
            RateLimiter::attempt('login-ip-denied:'.$request->ip(), 5, fn () => AuditLog::create([
                'action' => 'login_ip_denied',
                // The route template, not the path: auth/sso/{token} carries a login token that is still valid.
                'summary' => "Sign-in refused by the login IP filter: {$request->method()} /".ltrim($request->route()?->uri() ?? '', '/'),
            ]), 60);

            throw ValidationException::withMessages([
                'login' => [__('Access denied from your IP address.')],
            ]);
        }

        return $next($request);
    }
}
