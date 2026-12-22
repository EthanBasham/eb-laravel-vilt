<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Closure;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the shared guest sign-in (config guest.username) out of a route:
 * anybody can use it, so nothing personal to the owner, or reaching outside
 * the app on its behalf — connecting a bank — may run from it.
 */
class RefuseGuest
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->user()?->email === config('guest.username'), 403, 'Not available to the guest account.');

        return $next($request);
    }
}
