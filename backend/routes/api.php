<?php

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\MlIntegrationController;
use App\Http\Controllers\Api\UserRoleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| V1 API Routes (Dashboard, Auth, ML Governance & Sector Modules)
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::apiResource('locations', LocationController::class);

        Route::prefix('dashboard')->name('dashboard.')->group(function () {
            require base_path('routes/api/dashboard.php');
        });
        Route::prefix('kependudukan')->name('kependudukan.')->group(function () {
            require base_path('routes/api/kependudukan.php');
        });
        Route::prefix('kesehatan')->name('kesehatan.')->group(function () {
            require base_path('routes/api/kesehatan.php');
        });
        Route::prefix('pendidikan')->name('pendidikan.')->group(function () {
            require base_path('routes/api/pendidikan.php');
        });
        Route::prefix('pertanian')->name('pertanian.')->group(function () {
            require base_path('routes/api/pertanian.php');
        });
        Route::prefix('datasets')->name('datasets.')->group(function () {
            require base_path('routes/api/datasets.php');
        });
        Route::prefix('ml')->name('ml.')->group(function () {
            require base_path('routes/api/ml.php');
        });

        Route::middleware('role:admin')->group(function () {
            Route::get('/users', [UserRoleController::class, 'index']);
            Route::patch('/users/{user}/role', [UserRoleController::class, 'updateRole']);
            Route::get('/audit-logs', [AuditLogController::class, 'index']);
        });
    });
});

/*
|--------------------------------------------------------------------------
| Public BMKG Real-Time Weather & Nowcast Proxy
|--------------------------------------------------------------------------
*/

Route::prefix('kebencanaan/bmkg')->name('kebencanaan.bmkg.')->group(function () {
    Route::get('/prakiraan-cuaca', [MlIntegrationController::class, 'bmkgForecast'])
        ->name('forecast');
    Route::get('/peringatan-dini', [MlIntegrationController::class, 'bmkgEarlyWarning'])
        ->name('early-warning');
    Route::get('/peringatan-dini/{capCode}', [MlIntegrationController::class, 'bmkgCapDetail'])
        ->name('cap-detail');
});

/*
|--------------------------------------------------------------------------
| Protected Kebencanaan Routes
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')
    ->prefix('kebencanaan')
    ->name('kebencanaan.')
    ->group(function () {
        require base_path('routes/api/kebencanaan.php');
    });