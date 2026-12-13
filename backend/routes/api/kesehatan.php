<?php

use App\Http\Controllers\Api\HealthFacilityController;
use App\Http\Controllers\Api\HealthServiceController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('facilities/geojson', [HealthFacilityController::class, 'geojson'])->middleware('throttle:120,1');
    Route::apiResource('facilities', HealthFacilityController::class)->only(['index', 'show']);

    Route::apiResource('facilities', HealthFacilityController::class)
        ->only(['store', 'update'])
        ->middleware('role:admin,operator');

    Route::apiResource('facilities', HealthFacilityController::class)
        ->only(['destroy'])
        ->middleware('role:admin');

    Route::prefix('services')->group(function () {
        Route::get('/', [HealthServiceController::class, 'index'])
            ->middleware('role:admin,admin_ml,operator,analis,user');
        Route::get('/{service}', [HealthServiceController::class, 'show'])
            ->whereNumber('service')
            ->middleware('role:admin,admin_ml,operator,analis,user');

        Route::middleware('role:admin,operator')->group(function () {
            Route::post('/', [HealthServiceController::class, 'store']);
            Route::match(['put', 'patch'], '/{service}', [HealthServiceController::class, 'update'])
                ->whereNumber('service');
        });

        Route::delete('/{service}', [HealthServiceController::class, 'destroy'])
            ->whereNumber('service')
            ->middleware('role:admin');
    });
});
