<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Same as Laravel's verified middleware, plus a clear flash message that
 * explains which gated action (integration, invite, addon, checkout) needs
 * email verification.
 */
class EnsureEmailIsVerified
{
    public const DEFAULT_MESSAGE = 'Verify your email before creating integrations, inviting teammates, downloading the WHMCS addon, or starting checkout.';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $redirectToRoute = null): Response
    {
        $user = $request->user();

        if ($user === null
            || ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail())) {
            $message = $this->messageFor($request);

            if ($request->expectsJson()) {
                abort(403, $message);
            }

            return Redirect::guest(URL::route($redirectToRoute ?: 'verification.notice'))
                ->with('status', $message)
                ->with('verification_required_message', $message);
        }

        return $next($request);
    }

    private function messageFor(Request $request): string
    {
        $path = '/'.ltrim($request->path(), '/');

        return match (true) {
            str_starts_with($path, '/integrations') => 'Verify your email before creating a WHMCS integration.',
            str_contains($path, '/memberships') => 'Verify your email before inviting workspace members.',
            str_starts_with($path, '/whmcs-addon') => 'Verify your email before downloading the WHMCS addon.',
            str_contains($path, '/billing/checkout') || str_contains($path, '/billing/trial') => 'Verify your email before starting checkout or a trial.',
            default => self::DEFAULT_MESSAGE,
        };
    }
}
