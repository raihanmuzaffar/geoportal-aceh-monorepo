<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\PopulationClusterController;
use App\Http\Controllers\Api\MlCatalogController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\UserRoleController;

// ==========================================
// ROUTE PUBLIK (Bisa diakses tanpa login)
// ==========================================
Route::prefix('v1/auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login'])->name('login');
});

// URL lama dipertahankan agar integrasi yang sudah ada tetap berjalan.
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::get('/kependudukan/population-clusters', [PopulationClusterController::class, 'index']);
Route::get('/kependudukan/population-clusters/summary', [PopulationClusterController::class, 'summary']);
Route::get('/v1/ml/catalog', [MlCatalogController::class, 'index']);
Route::get('/v1/ml/catalog/{sector}', [MlCatalogController::class, 'show']);

// ==========================================
// ROUTE PRIVAT (Wajib membawa Bearer Token)
// ==========================================
Route::middleware('auth:sanctum')->group(function () {

    // Auth & User
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // Route Lokasi Dasar (Dikerjakan Backend Dev 2)
    Route::get('/locations', [LocationController::class, 'index']);
    Route::post('/locations', [LocationController::class, 'store'])->middleware('role:admin,operator');

    // ==========================================
    // MODULAR ROUTING (ANTI-BENTROK)
    // ==========================================
    // Tech Lead bertanggung jawab memanggil file-file di bawah ini.
    // Backend Dev 1 & 2 hanya boleh mengedit isi file di folder routes/api/

    Route::prefix('dashboard')->group(base_path('routes/api/dashboard.php'));
    Route::prefix('kependudukan')->group(base_path('routes/api/kependudukan.php'));
    Route::prefix('kesehatan')->group(base_path('routes/api/kesehatan.php'));
    Route::prefix('pendidikan')->group(base_path('routes/api/pendidikan.php'));
    Route::prefix('pertanian')->group(base_path('routes/api/pertanian.php'));
    Route::prefix('kebencanaan')->group(base_path('routes/api/kebencanaan.php'));

    // API v1 untuk area Backend Dev 1. Route Dev 2 di atas tetap pada
    // registrasi dan prefix yang sudah disepakati tim.
    Route::prefix('v1')->name('v1.')->group(function () {
        Route::prefix('auth')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::get('/user', function (Request $request) {
                return $request->user();
            });
        });

        Route::prefix('datasets')
            ->middleware('role:admin_ml')
            ->group(base_path('routes/api/datasets.php'));

        Route::prefix('ml')
            ->group(base_path('routes/api/ml.php'));

        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->middleware('role:admin_ml');

        Route::prefix('users')->middleware('role:admin')->group(function () {
            Route::get('/', [UserRoleController::class, 'index']);
            Route::patch('/{user}/role', [UserRoleController::class, 'updateRole']);
        });

        Route::prefix('dashboard')->group(base_path('routes/api/dashboard.php'));
        Route::prefix('kependudukan')->group(base_path('routes/api/kependudukan.php'));
        Route::prefix('kesehatan')->group(base_path('routes/api/kesehatan.php'));
    });
});
