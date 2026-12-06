<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify password-reset / verification-resend / register POSTs need named limiters.
 * Login is throttled by Fortify itself via config('fortify.limiters.login').
 */
class ThrottleSensitiveAuthRequests
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $limiter = match (true) {
            $request->routeIs('password.email', 'password.update') => 'password-reset',
            // verification.send / verification.verify already use throttle:verification via Fortify.
            // Fortify does not attach config('fortify.limiters.register') to register.store.
            $request->routeIs('register.store') => 'register',
            default => null,
        };

        if ($limiter === null) {
            return $next($request);
        }

        return app(ThrottleRequests::class)->handle($request, $next, $limiter);
    }
}
