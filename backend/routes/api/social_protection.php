<?php

use App\Http\Controllers\Api\FamilyAssetController;
use App\Http\Controllers\Api\FamilyController;
use App\Http\Controllers\Api\HouseController;
use App\Http\Controllers\Api\IndividualController;
use App\Http\Controllers\Api\SocialAnalyticsController;
use App\Http\Controllers\Api\SocialAssistanceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
    // 1. Statistik & Agregasi Anonim (Analis, Admin, Operator scoped; ML Readiness juga untuk admin_ml tanpa PII)
    Route::prefix('social-analytics')->group(function () {
        Route::get('/summary', [SocialAnalyticsController::class, 'summary'])
            ->middleware('role:admin,operator,analis');
        Route::get('/ml-readiness', [SocialAnalyticsController::class, 'mlReadiness'])
            ->middleware('role:admin,admin_ml,operator,analis');
    });

    // 2. Individu (Entitas Induk Penduduk - Sensitif PII)
    Route::prefix('individu')->middleware('role:admin,operator')->group(function () {
        Route::post('/export', [IndividualController::class, 'exportCsv'])->middleware('throttle:30,1');
        Route::get('/', [IndividualController::class, 'index']);
        Route::get('/{individual}', [IndividualController::class, 'show'])->whereNumber('individual');
        Route::post('/{individual}/sensitive-detail', [IndividualController::class, 'sensitiveDetail'])->whereNumber('individual');
        Route::post('/', [IndividualController::class, 'store']);
        Route::match(['put', 'patch'], '/{individual}', [IndividualController::class, 'update'])->whereNumber('individual');
        Route::delete('/{individual}', [IndividualController::class, 'destroy'])
            ->whereNumber('individual')
            ->middleware('role:admin');
    });

    // 3. Keluarga & Anggota Keluarga (Temporal History)
    Route::prefix('keluarga')->middleware('role:admin,operator')->group(function () {
        Route::post('/export', [FamilyController::class, 'exportCsv'])->middleware('throttle:30,1');
        Route::get('/', [FamilyController::class, 'index']);
        Route::get('/{family}', [FamilyController::class, 'show'])->whereNumber('family');
        Route::post('/{family}/sensitive-detail', [FamilyController::class, 'sensitiveDetail'])->whereNumber('family');
        Route::post('/', [FamilyController::class, 'store']);
        Route::match(['put', 'patch'], '/{family}', [FamilyController::class, 'update'])->whereNumber('family');
        Route::post('/{family}/members', [FamilyController::class, 'addMember'])->whereNumber('family');
        Route::post('/{destinationFamily}/transfer-member', [FamilyController::class, 'transferMember'])
            ->whereNumber('destinationFamily');
        Route::delete('/{family}', [FamilyController::class, 'destroy'])
            ->whereNumber('family')
            ->middleware('role:admin');
    });

    // 4. Rumah & Riwayat Hunian (Privat SRID 4326, tidak masuk GeoJSON publik)
    Route::prefix('rumah')->middleware('role:admin,operator')->group(function () {
        Route::post('/export', [HouseController::class, 'exportCsv'])->middleware('throttle:30,1');
        Route::get('/', [HouseController::class, 'index']);
        Route::get('/{house}', [HouseController::class, 'show'])->whereNumber('house');
        Route::post('/{house}/sensitive-detail', [HouseController::class, 'sensitiveDetail'])->whereNumber('house');
        Route::post('/', [HouseController::class, 'store']);
        Route::match(['put', 'patch'], '/{house}', [HouseController::class, 'update'])->whereNumber('house');
        Route::post('/{house}/occupancies', [HouseController::class, 'moveFamily'])->whereNumber('house');
        Route::delete('/{house}', [HouseController::class, 'destroy'])
            ->whereNumber('house')
            ->middleware('role:admin');
    });

    // 5. Aset Keluarga & Detail Aset
    Route::prefix('aset-keluarga')->middleware('role:admin,operator')->group(function () {
        Route::post('/export', [FamilyAssetController::class, 'exportCsv'])->middleware('throttle:30,1');
        Route::get('/', [FamilyAssetController::class, 'index']);
        Route::get('/{asset}', [FamilyAssetController::class, 'show'])->whereNumber('asset');
        Route::post('/{asset}/sensitive-detail', [FamilyAssetController::class, 'sensitiveDetail'])->whereNumber('asset');
        Route::post('/', [FamilyAssetController::class, 'store']);
        Route::match(['put', 'patch'], '/{asset}', [FamilyAssetController::class, 'update'])->whereNumber('asset');
        Route::post('/{asset}/details', [FamilyAssetController::class, 'recordDetail'])->whereNumber('asset');
        Route::delete('/{asset}', [FamilyAssetController::class, 'destroy'])
            ->whereNumber('asset')
            ->middleware('role:admin');
    });

    // 6. Bantuan Sosial (Master Jenis & Program terpisah dari Pengajuan, Verifikasi, dan Penyaluran)
    Route::prefix('bantuan-sosial')->middleware('role:admin,operator')->group(function () {
        Route::get('/types', [SocialAssistanceController::class, 'listTypes']);
        Route::post('/types', [SocialAssistanceController::class, 'storeType'])->middleware('role:admin');

        Route::get('/programs', [SocialAssistanceController::class, 'listPrograms']);
        Route::post('/programs', [SocialAssistanceController::class, 'storeProgram'])->middleware('role:admin');

        Route::post('/recipients/export', [SocialAssistanceController::class, 'exportRecipientsCsv'])->middleware('throttle:30,1');
        Route::get('/recipients', [SocialAssistanceController::class, 'listRecipients']);
        Route::get('/recipients/{recipient}', [SocialAssistanceController::class, 'showRecipient'])->whereNumber('recipient');
        Route::post('/recipients/{recipient}/sensitive-detail', [SocialAssistanceController::class, 'sensitiveDetailRecipient'])->whereNumber('recipient');
        Route::post('/recipients', [SocialAssistanceController::class, 'storeRecipient']);
        Route::patch('/recipients/{recipient}/verify', [SocialAssistanceController::class, 'verifyRecipient'])
            ->whereNumber('recipient')
            ->middleware('role:admin');
        Route::post('/recipients/{recipient}/disbursements', [SocialAssistanceController::class, 'recordDisbursement'])
            ->whereNumber('recipient');
        Route::delete('/recipients/{recipient}', [SocialAssistanceController::class, 'destroyRecipient'])
            ->whereNumber('recipient')
            ->middleware('role:admin');
    });
});
