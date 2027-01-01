<?php

namespace App\Http\Middleware;

use App\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a signed-in user whose account has been deactivated.
 *
 * Login checks this once; this middleware checks it on every request, so a
 * session or token issued before the deactivation stops working immediately.
 * It must run after the authentication middleware.
 */
class EnsureUserIsActive
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->is_active) {
            return ApiResponse::error(
                'auth.account_deactivated',
                'This account is deactivated.',
                null,
                403
            );
        }

        return $next($request);
    }
}
