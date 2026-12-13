<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AgriculturalLandController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DisasterIncidentController;
use App\Http\Controllers\Api\DisasterZoneController;
use App\Http\Controllers\Api\HealthFacilityController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\MlCatalogController;
use App\Http\Controllers\Api\PopulationClusterController;
use App\Http\Controllers\Api\PopulationController;
use App\Http\Controllers\Api\PublicHomeSummaryController;
use App\Http\Controllers\Api\PublicIntelligenceController;
use App\Http\Controllers\Api\PublicationGovernanceController;
use App\Http\Controllers\Api\RegionController;
use App\Http\Controllers\Api\SchoolController;
use App\Http\Controllers\Api\UserRoleController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// ==========================================
// ROUTE PUBLIK (Bisa diakses tanpa login)
// ==========================================
Route::prefix('v1/auth')->middleware('throttle:20,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login'])->name('login');
});

// URL lama dipertahankan agar integrasi yang sudah ada tetap berjalan.
Route::middleware('throttle:20,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware('throttle:60,1')->group(function () {
    Route::get('/kependudukan/population-clusters', [PopulationClusterController::class, 'index']);
    Route::get('/kependudukan/population-clusters/summary', [PopulationClusterController::class, 'summary']);
    Route::get('/v1/ml/catalog', [MlCatalogController::class, 'index']);
    Route::get('/v1/ml/catalog/{sector}', [MlCatalogController::class, 'show']);
});

// Endpoint GeoJSON publik read-only untuk WebGIS publik (tanpa data sensitif/owner_name).
Route::get('/public/home-summary', PublicHomeSummaryController::class)->middleware('throttle:120,1');

Route::prefix('v1/public')->middleware('throttle:120,1')->group(function () {
    Route::get('/datasets', [PublicIntelligenceController::class, 'datasets']);
    Route::get('/datasets/{id}', [PublicIntelligenceController::class, 'datasetDetail']);
    Route::get('/publications', [PublicIntelligenceController::class, 'publications']);
    Route::get('/publications/{id}', [PublicIntelligenceController::class, 'publicationDetail']);
    Route::get('/sectors/{sector}/summary', [PublicIntelligenceController::class, 'sectorSummary']);
    Route::get('/analytics/overview', [PublicIntelligenceController::class, 'analyticsOverview']);
    Route::get('/analytics/{sector}', [PublicIntelligenceController::class, 'sectorAnalytics']);
    Route::get('/gis/layers', [PublicIntelligenceController::class, 'gisLayers']);
    Route::get('/gis/layers/{layer}', [PublicIntelligenceController::class, 'gisLayerMeta']);
    Route::get('/gis/layers/{layer}/geojson', [PublicIntelligenceController::class, 'gisLayerGeoJson']);
});

Route::prefix('public/geojson')->middleware('throttle:120,1')->group(function () {
    Route::get('/schools', [SchoolController::class, 'geojson']);
    Route::get('/facilities', [HealthFacilityController::class, 'geojson']);
    Route::get('/populations', [PopulationController::class, 'geojson']);
    Route::get('/lands', [AgriculturalLandController::class, 'geojson']);
    Route::get('/incidents', [DisasterIncidentController::class, 'geojson']);
    Route::get('/zones', [DisasterZoneController::class, 'geojson']);
});

// Master Wilayah Administratif 4 Tingkat (Read & GeoJSON publik read-only tanpa PII).
Route::prefix('v1/regions')->middleware('throttle:120,1')->group(function () {
    Route::get('/provinces', [RegionController::class, 'provinces']);
    Route::get('/regencies', [RegionController::class, 'regencies']);
    Route::get('/districts', [RegionController::class, 'districts']);
    Route::get('/villages', [RegionController::class, 'villages']);
    Route::get('/hierarchy', [RegionController::class, 'hierarchy']);
    Route::get('/geojson', [RegionController::class, 'geojson']);
});

// ==========================================
// ROUTE PRIVAT (Wajib membawa Bearer Token)
// ==========================================
Route::middleware('auth:sanctum')->group(function () {

    // Auth & User
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);

    // Route Lokasi Dasar (Dikerjakan Backend Dev 2)
    Route::get('/locations', [LocationController::class, 'index']);
    Route::get('/locations/{location}', [LocationController::class, 'show'])->whereNumber('location');
    Route::post('/locations', [LocationController::class, 'store'])->middleware('role:admin,operator');
    Route::match(['put', 'patch'], '/locations/{location}', [LocationController::class, 'update'])
        ->whereNumber('location')
        ->middleware('role:admin,operator');
    Route::delete('/locations/{location}', [LocationController::class, 'destroy'])
        ->whereNumber('location')
        ->middleware('role:admin');

    // ==========================================
    // MODULAR ROUTING (ANTI-BENTROK)
    // ==========================================
    // Tech Lead bertanggung jawab memanggil file-file di bawah ini.
    // Backend Dev 1 & 2 hanya boleh mengedit isi file di folder routes/api/

    Route::prefix('dashboard')->group(base_path('routes/api/dashboard.php'));
    Route::prefix('kependudukan')->group(base_path('routes/api/kependudukan.php'));
    Route::prefix('kesehatan')->group(base_path('routes/api/kesehatan.php'));
    Route::prefix('pendidikan')->group(base_path('routes/api/pendidikan.php'));
    Route::prefix('pertanian')->group(base_path('routes/api/pertanian.php'));
    Route::prefix('kebencanaan')->group(base_path('routes/api/kebencanaan.php'));

    // API v1 untuk area Backend Dev 1. Route Dev 2 di atas tetap pada
    // registrasi dan prefix yang sudah disepakati tim.
    Route::prefix('v1')->name('v1.')->group(function () {
        Route::prefix('auth')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::get('/user', [AuthController::class, 'user']);
        });

        Route::prefix('account')->middleware('throttle:60,1')->group(function () {
            Route::patch('/profile', [AccountController::class, 'updateProfile']);
            Route::put('/password', [AccountController::class, 'updatePassword']);
            Route::get('/activity', [AccountController::class, 'activity']);
        });

        Route::prefix('datasets')
            ->middleware('role:admin_ml')
            ->group(base_path('routes/api/datasets.php'));

        Route::prefix('ml')
            ->group(base_path('routes/api/ml.php'));

        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->middleware('role:admin_ml');

        Route::prefix('publications')->middleware('role:admin,admin_ml,operator,analis')->group(function () {
            Route::get('/', [PublicationGovernanceController::class, 'index']);
            Route::get('/{publication}', [PublicationGovernanceController::class, 'show'])->whereNumber('publication');
            Route::get('/{publication}/eligibility', [PublicationGovernanceController::class, 'eligibility'])
                ->whereNumber('publication')
                ->middleware('role:admin,admin_ml');
            Route::post('/{publication}/eligibility', [PublicationGovernanceController::class, 'evaluateEligibility'])
                ->whereNumber('publication')
                ->middleware('role:admin,admin_ml');
        });

        Route::get('/sector-audit-logs', [AuditLogController::class, 'sectorAuditLogs'])
            ->middleware('role:admin');
        Route::get('/resident-audit-logs', [AuditLogController::class, 'residentAuditLogs'])
            ->middleware('role:admin');

        Route::prefix('users')->middleware('role:admin')->group(function () {
            Route::get('/', [UserRoleController::class, 'index']);
            Route::get('/audit-logs', [AuditLogController::class, 'userAuditLogs']);
            Route::patch('/{user}/role', [UserRoleController::class, 'updateRole']);
        });

        Route::prefix('dashboard')->group(base_path('routes/api/dashboard.php'));
        Route::prefix('kependudukan')->group(base_path('routes/api/kependudukan.php'));
        Route::prefix('kesehatan')->group(base_path('routes/api/kesehatan.php'));
        Route::prefix('pendidikan')->group(base_path('routes/api/pendidikan.php'));
        Route::prefix('pertanian')->group(base_path('routes/api/pertanian.php'));
        Route::prefix('kebencanaan')->name('kebencanaan.')->group(base_path('routes/api/kebencanaan.php'));
        Route::prefix('regions')->name('regions.')->group(base_path('routes/api/regions.php'));
        Route::prefix('annual-metrics')->name('annual-metrics.')->group(base_path('routes/api/annual_metrics.php'));
        Route::group([], base_path('routes/api/instansi.php'));
        Route::group([], base_path('routes/api/social_protection.php'));
    });
});
