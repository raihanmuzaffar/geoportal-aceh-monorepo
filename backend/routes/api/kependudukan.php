<?php

use App\Http\Controllers\Api\PopulationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('populations', PopulationController::class)->only(['index', 'show']);

    Route::apiResource('populations', PopulationController::class)
        ->only(['store', 'update'])
        ->middleware('role:admin,operator');

    Route::apiResource('populations', PopulationController::class)
        ->only(['destroy'])
        ->middleware('role:admin');

});
