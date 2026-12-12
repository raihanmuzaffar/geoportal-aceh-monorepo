<?php

use App\Http\Controllers\Api\MlCatalogController;
use App\Http\Controllers\Api\MlPredictionController;
use App\Http\Controllers\Api\MlSummaryController;
use App\Http\Controllers\Api\MlTrainingController;
use App\Http\Controllers\Api\MlModelController;
use App\Http\Controllers\Api\OfficialDataSourceController;
use App\Http\Controllers\Api\PublicationGovernanceController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/results', [MlPredictionController::class, 'latestResults'])
        ->middleware('role:admin,admin_ml,operator,analis');
    Route::get('/readiness', [MlCatalogController::class, 'readiness'])
        ->middleware('role:admin,admin_ml,operator,analis');
    Route::get('/schema-readiness', [MlCatalogController::class, 'schemaReadiness'])
        ->middleware('role:admin,admin_ml,operator,analis');
    Route::get('/sources', [OfficialDataSourceController::class, 'index'])
        ->middleware('role:admin,admin_ml,operator,analis');
    Route::get('/sources/{sourceKey}', [OfficialDataSourceController::class, 'show'])
        ->where('sourceKey', '[a-z0-9_.-]+')
        ->middleware('role:admin,admin_ml,operator,analis');

    Route::middleware('role:admin_ml,operator')->group(function () {
        Route::get('/predictions', [MlPredictionController::class, 'index']);
        Route::post('/predictions', [MlPredictionController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/predictions/{job}', [MlPredictionController::class, 'show']);
    });

    Route::middleware('role:admin_ml')->group(function () {
        Route::get('/summary', [MlSummaryController::class, 'index']);

        Route::post('/sources', [OfficialDataSourceController::class, 'store']);
        Route::match(['put', 'patch'], '/sources/{sourceKey}', [OfficialDataSourceController::class, 'update'])
            ->where('sourceKey', '[a-z0-9_.-]+');
        Route::post('/sources/acquire', [OfficialDataSourceController::class, 'acquire'])
            ->middleware('throttle:10,1');
        Route::get('/acquisitions', [OfficialDataSourceController::class, 'acquisitions']);

        Route::get('/training-center/overview', [MlTrainingController::class, 'overview']);
        Route::post('/training-center/jobs/recover-stale', [MlTrainingController::class, 'recoverStaleJobs']);
        Route::get('/datasets/eligible', [MlTrainingController::class, 'eligibleDatasets']);
        Route::get('/experiments/compare', [MlTrainingController::class, 'compareExperiments']);

        Route::get('/training-requests', [MlTrainingController::class, 'index']);
        Route::post('/training-requests', [MlTrainingController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/training-requests/{trainingRequest}/approve', [MlTrainingController::class, 'approve']);
        Route::post('/training-requests/{trainingRequest}/reject', [MlTrainingController::class, 'reject']);
        Route::get('/training-jobs', [MlTrainingController::class, 'jobs']);
        Route::get('/training-jobs/{job}', [MlTrainingController::class, 'job']);
        Route::post('/training-jobs/{job}/cancel', [MlTrainingController::class, 'cancelJob']);
        Route::post('/training-jobs/{job}/retry', [MlTrainingController::class, 'retryJob']);

        Route::get('/models', [MlModelController::class, 'index']);
        Route::get('/model-approvals', [MlModelController::class, 'approvals']);
        Route::get('/models/{model}', [MlModelController::class, 'show']);
        Route::get('/models/{model}/versions', [MlModelController::class, 'versions']);
        Route::post('/model-versions/{version}/evaluate', [MlModelController::class, 'evaluateVersion']);
        Route::post('/model-versions/{version}/approve', [MlModelController::class, 'approveCandidate']);
        Route::post('/model-versions/{version}/reject', [MlModelController::class, 'rejectCandidate']);
        Route::post('/model-versions/{version}/activate', [MlModelController::class, 'requestActivation']);
        Route::post('/model-versions/{version}/execute-activate', [MlModelController::class, 'executeActivation']);
        Route::post('/model-versions/{version}/deactivate', [MlModelController::class, 'deactivateVersion']);
        Route::post('/model-versions/{version}/retire', [MlModelController::class, 'retireVersion']);
        Route::post('/model-versions/{version}/verify-artifact', [MlModelController::class, 'verifyVersionArtifact']);
        Route::post('/model-versions/{version}/rollback-request', [MlModelController::class, 'requestVersionRollback']);
        Route::post('/model-approvals/{approval}/approve', [MlModelController::class, 'approveActivation']);
        Route::post('/model-approvals/{approval}/reject', [MlModelController::class, 'rejectActivation']);
        Route::post('/models/{model}/rollback', [MlModelController::class, 'rollback']);

        // Publication Governance (terpisah dari aktivasi model)
        Route::prefix('publications')->group(function () {
            Route::get('/', [PublicationGovernanceController::class, 'index']);
            Route::post('/', [PublicationGovernanceController::class, 'store']);
            Route::get('/{publication}', [PublicationGovernanceController::class, 'show'])->whereNumber('publication');
            Route::get('/{publication}/eligibility', [PublicationGovernanceController::class, 'eligibility'])->whereNumber('publication');
            Route::post('/{publication}/eligibility', [PublicationGovernanceController::class, 'evaluateEligibility'])->whereNumber('publication');
            Route::post('/{publication}/submit', [PublicationGovernanceController::class, 'submit'])->whereNumber('publication');
            Route::post('/{publication}/approve', [PublicationGovernanceController::class, 'approve'])->whereNumber('publication');
            Route::post('/{publication}/publish', [PublicationGovernanceController::class, 'publish'])->whereNumber('publication');
            Route::post('/{publication}/internal-only', [PublicationGovernanceController::class, 'markInternalOnly'])->whereNumber('publication');
            Route::post('/{publication}/suppress', [PublicationGovernanceController::class, 'suppress'])->whereNumber('publication');
            Route::post('/{publication}/reject', [PublicationGovernanceController::class, 'reject'])->whereNumber('publication');
        });
    });
});
