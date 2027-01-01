<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Private channel auth for the SPA: POST /api/broadcasting/auth, using the
    // Sanctum session cookie.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum', EnsureUserIsActive::class]],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Treat requests from SANCTUM_STATEFUL_DOMAINS (the React SPA) as
        // cookie/session authenticated.
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Every error on a versioned API (api/v1/*, api/v2/*, ...) uses the ApiResponse envelope with a stable
        // error code. Other routes keep Laravel's default error responses.
        ApiExceptionRenderer::register($exceptions);
    })->create();
