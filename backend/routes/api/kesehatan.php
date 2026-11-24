<?php

use App\Http\Controllers\Api\HealthFacilityController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('facilities', HealthFacilityController::class)->only(['index', 'show']);

    Route::apiResource('facilities', HealthFacilityController::class)
        ->only(['store', 'update'])
        ->middleware('role:admin,operator');

    Route::apiResource('facilities', HealthFacilityController::class)
        ->only(['destroy'])
        ->middleware('role:admin');
});
