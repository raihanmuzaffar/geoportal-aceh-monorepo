<?php

use App\Http\Controllers\Api\DatasetController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DatasetController::class, 'index']);
Route::get('/templates', [DatasetController::class, 'templates']);
Route::get('/templates/{targetSlug}/download', [DatasetController::class, 'downloadTemplate'])
    ->where('targetSlug', '[a-z0-9_]+');
Route::post('/upload', [DatasetController::class, 'upload'])->middleware('throttle:10,1');
Route::get('/{dataset}', [DatasetController::class, 'show'])->whereNumber('dataset');
Route::get('/{dataset}/versions', [DatasetController::class, 'versions'])->whereNumber('dataset');
Route::post('/{dataset}/versions/upload', [DatasetController::class, 'uploadVersion'])
    ->whereNumber('dataset')
    ->middleware('throttle:10,1');
Route::get('/{dataset}/imports', [DatasetController::class, 'imports'])->whereNumber('dataset');
Route::post('/{dataset}/versions/{version}/import', [DatasetController::class, 'import'])
    ->whereNumber(['dataset', 'version']);
Route::post('/versions/{version}/validate', [DatasetController::class, 'validate'])
    ->whereNumber('version')
    ->middleware('throttle:30,1');
Route::get('/versions/{version}/validation', [DatasetController::class, 'validation'])
    ->whereNumber('version');
Route::post('/versions/{version}/approve', [DatasetController::class, 'approve'])
    ->whereNumber('version')
    ->middleware('throttle:20,1');
Route::post('/versions/{version}/reject', [DatasetController::class, 'reject'])
    ->whereNumber('version')
    ->middleware('throttle:20,1');
Route::patch('/versions/{version}/provenance', [DatasetController::class, 'updateProvenance'])
    ->whereNumber('version')
    ->middleware('throttle:20,1');
Route::get('/versions/{version}/preview', [DatasetController::class, 'preview'])
    ->whereNumber('version');
Route::get('/versions/{version}/profile', [DatasetController::class, 'profile'])
    ->whereNumber('version');
Route::post('/versions/{version}/preprocess', [DatasetController::class, 'preprocess'])
    ->whereNumber('version')
    ->middleware('throttle:30,1');
