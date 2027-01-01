<?php

use App\Http\Controllers\Api\V1\AuditEntryController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Auth\SpaAuthController;
use App\Http\Middleware\EnsureUserIsActive;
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
    return response()->json($request->user()->toSessionArray());
})->middleware(['auth:sanctum', EnsureUserIsActive::class]);

// Versioned API (v1). All v1 endpoints use the ApiResponse envelope and the
// agreed error mapping in bootstrap/app.php, and require an active signed-in user.
Route::prefix('v1')->name('api.v1.')->middleware(['auth:sanctum', EnsureUserIsActive::class])->group(function () {
    Route::get('/audit-entries', [AuditEntryController::class, 'index'])
        ->name('audit-entries.index');

    Route::get('/settings', [SettingsController::class, 'index'])
        ->name('settings.index');
    Route::get('/settings/{key}', [SettingsController::class, 'show'])
        ->name('settings.show');
    Route::put('/settings/{key}', [SettingsController::class, 'update'])
        ->name('settings.update');

    // Roles and permissions — administered dynamically from the dashboard.
    // Requires the `manage-roles` permission; `manage-users` is enough to read
    // permissions. Enforced in the form requests and controllers.
    Route::apiResource('permissions', PermissionController::class)
        ->names('permissions');

    Route::apiResource('roles', RoleController::class)
        ->names('roles');

    Route::put('/roles/{role}/permissions', [RoleController::class, 'syncPermissions'])
        ->name('roles.sync-permissions');

    // User management, for holders of `manage-users` (Admins only). There is no
    // delete route: users are deactivated so their documents keep their name.
    Route::apiResource('users', UserController::class)
        ->except('destroy')
        ->names('users');
});
