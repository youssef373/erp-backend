<?php

use App\Http\Controllers\Api\V1\AuditEntryController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Auth\SpaAuthController;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'name' => config('app.name'),
        'status' => 'ok',
        'laravel' => app()->version(),
    ]);
});

// Cookie-based SPA auth (call GET /sanctum/csrf-cookie first).
// The login and logout routes touch the session, so they need StartSession
// (the api middleware group does not include it).
Route::post('/login', [SpaAuthController::class, 'login'])
    ->middleware(['throttle:login', StartSession::class]);
Route::post('/logout', [SpaAuthController::class, 'logout'])
    ->middleware(['auth:sanctum', StartSession::class]);

Route::get('/user', function (Request $request) {
    $user = $request->user();

    return response()->json(array_merge(
        $user->only(['id', 'name', 'email']),
        [
            'roles' => [],
            'permissions' => $user->permissions(),
        ]
    ));
})->middleware('auth:sanctum');

// Versioned API (v1). All v1 endpoints use the ApiResponse envelope and the
// agreed error mapping in bootstrap/app.php.
Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('/audit-entries', [AuditEntryController::class, 'index'])
        ->name('audit-entries.index')
        ->middleware('auth:sanctum');

    Route::get('/settings', [SettingsController::class, 'index'])
        ->name('settings.index')
        ->middleware('auth:sanctum');
    Route::get('/settings/{key}', [SettingsController::class, 'show'])
        ->name('settings.show')
        ->middleware('auth:sanctum');
    Route::put('/settings/{key}', [SettingsController::class, 'update'])
        ->name('settings.update')
        ->middleware('auth:sanctum');
});
