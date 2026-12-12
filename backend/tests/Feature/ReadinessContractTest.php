<?php

namespace Tests\Feature;

use App\Services\MlReadinessService;
use Database\Seeders\MlSectorSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReadinessContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Kontrak readiness kanonik diuji pada PostgreSQL geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
        DB::beginTransaction();
        $this->seed(MlSectorSeeder::class);
        Http::fake([
            '*/ready' => Http::response([
                'status' => 'degraded',
                'targets' => [],
                'target_capabilities' => [],
                'capabilities' => [],
            ], 200),
        ]);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_every_canonical_target_exposes_the_unified_readiness_contract(): void
    {
        $entries = collect(app(MlReadinessService::class)->evaluateAllTargets(includeDeprecated: false));
        $canonical = [
            'population_cluster',
            'population_forecast',
            'education_indicator_rf',
            'agriculture_region_cluster',
            'health_region_cluster',
            'disaster_risk_classification',
        ];

        foreach ($canonical as $target) {
            $entry = $entries->firstWhere('target', $target);
            $this->assertNotNull($entry, "Target {$target} harus memiliki entri readiness.");

            foreach ([
                'sector',
                'target',
                'algorithm',
                'completion_status',
                'implementation_ready',
                'dataset_status',
                'dataset_version',
                'source_information',
                'quality_status',
                'geographic_coverage',
                'temporal_coverage',
                'feature_summary',
                'label_status',
                'blocked_reasons',
                'next_requirements',
                'training_readiness',
                'inference_readiness',
                'deployment_readiness',
                'active_model',
            ] as $key) {
                $this->assertArrayHasKey($key, $entry, "Target {$target} kehilangan kunci {$key}.");
            }

            $this->assertIsString($entry['algorithm']);
            $this->assertIsBool($entry['implementation_ready']);
            $this->assertContains($entry['completion_status'], [
                'IMPLEMENTATION_READY',
                'DATASET_PENDING',
                'DATASET_ACQUIRED',
                'DATA_VALIDATION_FAILED',
                'DATA_VALIDATED',
                'TRAINING_BLOCKED',
                'TRAINING_READY',
                'TRAINING_IN_PROGRESS',
                'MODEL_EVALUATION_REQUIRED',
                'MODEL_CANDIDATE',
                'MODEL_APPROVED',
                'MODEL_ACTIVE',
                'INFERENCE_READY',
                'PUBLICATION_READY',
            ]);
            $this->assertArrayHasKey('verified_distinct_regencies', $entry['geographic_coverage']);
            $this->assertArrayHasKey('verified_years', $entry['temporal_coverage']);
            $this->assertIsArray($entry['blocked_reasons']);
            $this->assertSame($entry['blocked_reasons'], $entry['next_requirements']);
        }

        $this->assertContains($entries->firstWhere('target', 'population_cluster')['dataset_status'], [
            'NO_DATA',
            'DATA_VALIDATION_FAILED',
            'DATASET_APPROVED',
            'DATA_VALIDATED',
            'DATASET_ACQUIRED',
        ]);
        $this->assertNotNull($entries->firstWhere('target', 'education_indicator_rf')['label_status']);
        $this->assertNotNull($entries->firstWhere('target', 'disaster_risk_classification')['label_status']);
        $this->assertNull($entries->firstWhere('target', 'health_region_cluster')['label_status']);
    }
}
