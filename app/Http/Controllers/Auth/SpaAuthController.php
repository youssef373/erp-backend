<?php

namespace App\Http\Controllers\Auth;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class SpaAuthController extends Controller
{
    /**
     * Log the SPA user in with the session guard (Sanctum stateful auth).
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            // A single generic error so the client cannot tell whether the
            // email or the password was wrong.
            return ApiResponse::error(
                'auth.invalid_credentials',
                'These credentials do not match our records.',
                null,
                422
            );
        }

        $user = $request->user();

        if (! $user->is_active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return ApiResponse::error(
                'auth.account_deactivated',
                'This account is deactivated.',
                null,
                403
            );
        }

        $request->session()->regenerate();

        return response()->json(array_merge(
            $user->only(['id', 'name', 'email']),
            [
                'roles' => [],
                'permissions' => $user->permissions(),
            ]
        ));
    }

    /**
     * Log the SPA user out and invalidate the session.
     */
    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
