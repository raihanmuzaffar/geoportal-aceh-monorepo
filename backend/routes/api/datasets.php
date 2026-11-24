<?php

use App\Http\Controllers\Api\DatasetController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DatasetController::class, 'index']);
Route::post('/upload', [DatasetController::class, 'upload'])->middleware('throttle:10,1');
Route::get('/{dataset}', [DatasetController::class, 'show']);
Route::get('/{dataset}/versions', [DatasetController::class, 'versions']);
Route::get('/{dataset}/imports', [DatasetController::class, 'imports']);
Route::post('/{dataset}/versions/{version}/import', [DatasetController::class, 'import']);
Route::post('/versions/{version}/validate', [DatasetController::class, 'validate'])->middleware('throttle:30,1');
Route::get('/versions/{version}/validation', [DatasetController::class, 'validation']);
Route::get('/versions/{version}/preview', [DatasetController::class, 'preview']);
