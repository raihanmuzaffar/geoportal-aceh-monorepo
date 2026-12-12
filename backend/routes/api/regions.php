<?php

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\RegionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Master Wilayah Administratif 4 Tingkat (Admin CRUD, Import, & Audit)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'role:admin'])->group(function () {
    Route::get('/audit-logs', [AuditLogController::class, 'regionAuditLogs']);

    Route::post('/provinces', [RegionController::class, 'storeProvince']);
    Route::match(['put', 'patch'], '/provinces/{province}', [RegionController::class, 'updateProvince'])->whereNumber('province');
    Route::delete('/provinces/{province}', [RegionController::class, 'destroyProvince'])->whereNumber('province');

    Route::post('/regencies', [RegionController::class, 'storeRegency']);
    Route::match(['put', 'patch'], '/regencies/{regency}', [RegionController::class, 'updateRegency'])->whereNumber('regency');
    Route::delete('/regencies/{regency}', [RegionController::class, 'destroyRegency'])->whereNumber('regency');

    Route::post('/districts', [RegionController::class, 'storeDistrict']);
    Route::match(['put', 'patch'], '/districts/{district}', [RegionController::class, 'updateDistrict'])->whereNumber('district');
    Route::delete('/districts/{district}', [RegionController::class, 'destroyDistrict'])->whereNumber('district');

    Route::post('/villages', [RegionController::class, 'storeVillage']);
    Route::match(['put', 'patch'], '/villages/{village}', [RegionController::class, 'updateVillage'])->whereNumber('village');
    Route::delete('/villages/{village}', [RegionController::class, 'destroyVillage'])->whereNumber('village');

    Route::post('/import', [RegionController::class, 'import']);
    Route::post('/spatial-match', [RegionController::class, 'spatialMatch']);
});
