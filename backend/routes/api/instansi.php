<?php

use App\Http\Controllers\Api\AgencyController;
use App\Http\Controllers\Api\AgencyMemberController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
    Route::prefix('instansi')->group(function () {
        Route::get('/', [AgencyController::class, 'index'])
            ->middleware('role:admin,operator,analis,user');
        Route::get('/{agency}', [AgencyController::class, 'show'])
            ->whereNumber('agency')
            ->middleware('role:admin,operator,analis,user');

        Route::middleware('role:admin')->group(function () {
            Route::post('/', [AgencyController::class, 'store']);
            Route::match(['put', 'patch'], '/{agency}', [AgencyController::class, 'update'])->whereNumber('agency');
            Route::delete('/{agency}', [AgencyController::class, 'destroy'])->whereNumber('agency');
        });
    });

    Route::prefix('anggota-instansi')->group(function () {
        Route::get('/', [AgencyMemberController::class, 'index'])
            ->middleware('role:admin,operator,analis,user');
        Route::get('/{member}', [AgencyMemberController::class, 'show'])
            ->whereNumber('member')
            ->middleware('role:admin,operator,analis,user');

        Route::middleware('role:admin')->group(function () {
            Route::post('/', [AgencyMemberController::class, 'store']);
            Route::match(['put', 'patch'], '/{member}', [AgencyMemberController::class, 'update'])->whereNumber('member');
            Route::patch('/{member}/deactivate', [AgencyMemberController::class, 'deactivate'])->whereNumber('member');
            Route::delete('/{member}', [AgencyMemberController::class, 'destroy'])->whereNumber('member');
        });
    });
});
