<?php

use App\Http\Controllers\Api\AgriculturalLandController;
use App\Http\Controllers\Api\FarmerController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('lands', [AgriculturalLandController::class, 'index']);
    Route::get('lands/geojson', [AgriculturalLandController::class, 'geojson'])->middleware('throttle:120,1');
    Route::get('lands/{land}', [AgriculturalLandController::class, 'show'])->whereNumber('land');

    Route::middleware('role:admin,operator')->group(function () {
        Route::post('lands', [AgriculturalLandController::class, 'store']);
        Route::put('lands/{land}', [AgriculturalLandController::class, 'update']);
        Route::patch('lands/{land}', [AgriculturalLandController::class, 'update']);
    });

    Route::middleware('role:admin')->group(function () {
        Route::delete('lands/{land}', [AgriculturalLandController::class, 'destroy']);
    });

    // Data Petani (PII terproteksi; analis hanya mengakses agregasi anonim)
    Route::prefix('petani')->group(function () {
        Route::get('/summary', [FarmerController::class, 'summary'])
            ->middleware('role:admin,operator,analis');

        Route::middleware('role:admin,operator')->group(function () {
            Route::post('/export', [FarmerController::class, 'exportCsv'])->middleware('throttle:30,1');
            Route::get('/', [FarmerController::class, 'index']);
            Route::get('/{farmer}', [FarmerController::class, 'show'])->whereNumber('farmer');
            Route::post('/', [FarmerController::class, 'store']);
            Route::match(['put', 'patch'], '/{farmer}', [FarmerController::class, 'update'])->whereNumber('farmer');
        });

        Route::delete('/{farmer}', [FarmerController::class, 'destroy'])
            ->whereNumber('farmer')
            ->middleware('role:admin');
    });
});
