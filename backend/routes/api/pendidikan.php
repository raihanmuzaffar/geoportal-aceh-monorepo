<?php

use App\Http\Controllers\Api\EducationLevelController;
use App\Http\Controllers\Api\SchoolController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('schools', [SchoolController::class, 'index']);
    Route::get('schools/geojson', [SchoolController::class, 'geojson'])->middleware('throttle:120,1');
    Route::get('schools/{school}', [SchoolController::class, 'show'])->whereNumber('school');

    Route::middleware('role:admin,operator')->group(function () {
        Route::post('schools', [SchoolController::class, 'store']);
        Route::put('schools/{school}', [SchoolController::class, 'update']);
        Route::patch('schools/{school}', [SchoolController::class, 'update']);
    });

    Route::middleware('role:admin')->group(function () {
        Route::delete('schools/{school}', [SchoolController::class, 'destroy']);
    });

    Route::prefix('jenjang')->group(function () {
        Route::get('/', [EducationLevelController::class, 'index'])
            ->middleware('role:admin,admin_ml,operator,analis,user');
        Route::get('/{level}', [EducationLevelController::class, 'show'])
            ->whereNumber('level')
            ->middleware('role:admin,admin_ml,operator,analis,user');

        Route::middleware('role:admin')->group(function () {
            Route::post('/', [EducationLevelController::class, 'store']);
            Route::match(['put', 'patch'], '/{level}', [EducationLevelController::class, 'update'])
                ->whereNumber('level');
            Route::delete('/{level}', [EducationLevelController::class, 'destroy'])
                ->whereNumber('level');
        });
    });
});
