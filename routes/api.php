<?php

use App\Http\Controllers\Api\V1\AuditEntryController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Auth\SpaAuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'name' => config('app.name'),
        'status' => 'ok',
        'laravel' => app()->version(),
    ]);
});

// Cookie-based SPA auth (call GET /sanctum/csrf-cookie first).
Route::post('/login', [SpaAuthController::class, 'login']);
Route::post('/logout', [SpaAuthController::class, 'logout'])->middleware('auth:sanctum');

Route::get('/user', function (Request $request) {
    return $request->user();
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
