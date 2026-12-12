<?php

use App\Http\Controllers\Api\AnnualMetricController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
    Route::get('/{sector}', [AnnualMetricController::class, 'index'])
        ->whereIn('sector', ['kependudukan', 'pendidikan', 'kesehatan', 'pertanian', 'kebencanaan'])
        ->middleware('role:admin,admin_ml,operator,analis,user');

    Route::get('/{sector}/ml-readiness', [AnnualMetricController::class, 'mlReadiness'])
        ->whereIn('sector', ['kependudukan', 'pendidikan', 'kesehatan', 'pertanian', 'kebencanaan'])
        ->middleware('role:admin,admin_ml,operator,analis');

    Route::middleware('role:admin,operator')->group(function () {
        Route::post('/{sector}', [AnnualMetricController::class, 'store'])
            ->whereIn('sector', ['kependudukan', 'pendidikan', 'kesehatan', 'pertanian', 'kebencanaan']);
        Route::match(['put', 'patch'], '/{sector}/{id}', [AnnualMetricController::class, 'update'])
            ->whereIn('sector', ['kependudukan', 'pendidikan', 'kesehatan', 'pertanian', 'kebencanaan'])
            ->whereNumber('id');
    });

    Route::delete('/{sector}/{id}', [AnnualMetricController::class, 'destroy'])
        ->whereIn('sector', ['kependudukan', 'pendidikan', 'kesehatan', 'pertanian', 'kebencanaan'])
        ->whereNumber('id')
        ->middleware('role:admin');
});
