<?php

use App\Http\Controllers\Api\AdminMlMonitoringController;
use App\Http\Controllers\Api\DashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/', [DashboardController::class, 'index']);

    Route::middleware('role:admin,admin_ml,operator,analis')->group(function () {
        Route::get('/ml-monitoring', [AdminMlMonitoringController::class, 'index']);
        Route::get('/ml-monitoring/training-jobs', [AdminMlMonitoringController::class, 'trainingJobs']);
    });
});
