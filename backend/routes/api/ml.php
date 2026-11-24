<?php

use App\Http\Controllers\Api\MlPredictionController;
use App\Http\Controllers\Api\MlTrainingController;
use App\Http\Controllers\Api\MlModelController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::middleware('role:admin_ml,operator')->group(function () {
        Route::get('/predictions', [MlPredictionController::class, 'index']);
        Route::post('/predictions', [MlPredictionController::class, 'store']);
        Route::get('/predictions/{job}', [MlPredictionController::class, 'show']);
    });

    Route::middleware('role:admin_ml')->group(function () {
        Route::get('/training-requests', [MlTrainingController::class, 'index']);
        Route::post('/training-requests', [MlTrainingController::class, 'store']);
        Route::post('/training-requests/{trainingRequest}/approve', [MlTrainingController::class, 'approve']);
        Route::post('/training-requests/{trainingRequest}/reject', [MlTrainingController::class, 'reject']);
        Route::get('/training-jobs/{job}', [MlTrainingController::class, 'job']);

        Route::get('/models', [MlModelController::class, 'index']);
        Route::get('/model-approvals', [MlModelController::class, 'approvals']);
        Route::get('/models/{model}', [MlModelController::class, 'show']);
        Route::get('/models/{model}/versions', [MlModelController::class, 'versions']);
        Route::post('/model-versions/{version}/activate', [MlModelController::class, 'requestActivation']);
        Route::post('/model-approvals/{approval}/approve', [MlModelController::class, 'approveActivation']);
        Route::post('/model-approvals/{approval}/reject', [MlModelController::class, 'rejectActivation']);
        Route::post('/models/{model}/rollback', [MlModelController::class, 'rollback']);
    });
});
