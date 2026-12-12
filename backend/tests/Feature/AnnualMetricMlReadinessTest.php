<?php

namespace Tests\Feature;

use App\Models\DisasterAnnualMetric;
use App\Models\EducationAnnualMetric;
use App\Models\HealthAnnualMetric;
use App\Models\Regency;
use App\Services\AnnualSectorMetricService;
use Database\Seeders\BpsAcehRegionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnnualMetricMlReadinessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Kesiapan metrik tahunan diuji pada PostgreSQL/PostGIS geoportal_test.');
        }

        $this->assertSame('geoportal_test', DB::connection()->getDatabaseName());
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function seedRegencies(int $count = 8): array
    {
        $this->seed(BpsAcehRegionSeeder::class);

        return Regency::query()->orderBy('id')->limit($count)->get()->all();
    }

    public function test_education_rf_requires_explicit_label_and_two_numeric_features(): void
    {
        $regencies = $this->seedRegencies(8);
        $service = app(AnnualSectorMetricService::class);

        foreach ($regencies as $index => $regency) {
            EducationAnnualMetric::query()->create([
                'regency_id' => $regency->id,
                'kode_wilayah' => $regency->kode_kabupaten_kota,
                'tahun' => 2024,
                'grain_key' => "pendidikan-{$regency->kode_kabupaten_kota}-2024",
                'jumlah_murid_sd' => 1000 + $index,
                'jumlah_murid_smp' => 600 + $index,
                'jumlah_murid_sma' => 400 + $index,
                'jumlah_guru' => 100 + $index,
                'rasio_murid_guru' => null,
                'sumber_data' => 'Dapodik Aceh 2024',
                'is_verified' => true,
            ]);
        }

        $blocked = $service->evaluateMlReadiness('pendidikan');
        $this->assertFalse($blocked['target_readiness']['education_indicator_rf']);
        $this->assertNotEmpty($blocked['blocked_reasons']['education_indicator_rf']);
        $this->assertStringContainsString('label target eksplisit', implode(' ', $blocked['blocked_reasons']['education_indicator_rf']));

        EducationAnnualMetric::query()->update(['rasio_murid_guru' => 12.5]);

        $ready = $service->evaluateMlReadiness('pendidikan');
        $this->assertTrue($ready['target_readiness']['education_indicator_rf']);
        $this->assertSame([], $ready['blocked_reasons']['education_indicator_rf'] ?? []);
        $this->assertNotEmpty($ready['feature_summary']['available_features']);
    }

    public function test_health_clustering_counts_only_verified_rows_with_two_features(): void
    {
        $regencies = $this->seedRegencies(6);
        $service = app(AnnualSectorMetricService::class);

        foreach ($regencies as $index => $regency) {
            HealthAnnualMetric::query()->create([
                'regency_id' => $regency->id,
                'kode_wilayah' => $regency->kode_kabupaten_kota,
                'tahun' => 2024,
                'grain_key' => "kesehatan-{$regency->kode_kabupaten_kota}-2024",
                'jumlah_faskes' => 10 + $index,
                'jumlah_tenaga_medis' => 50 + $index,
                'sumber_data' => 'Dinkes Aceh 2024',
                'is_verified' => false,
            ]);
        }

        $unverified = $service->evaluateMlReadiness('kesehatan');
        $this->assertFalse($unverified['target_readiness']['health_region_cluster']);
        $this->assertSame(0, $unverified['verified_rows']);
        $this->assertSame(6, $unverified['unverified_rows']);

        HealthAnnualMetric::query()->update(['is_verified' => true]);

        $verified = $service->evaluateMlReadiness('kesehatan');
        $this->assertTrue($verified['target_readiness']['health_region_cluster']);
        $this->assertSame(6, $verified['feature_summary']['verified_rows_with_two_features']);
    }

    public function test_disaster_classification_is_blocked_without_official_label_and_pre_event_features(): void
    {
        $regencies = $this->seedRegencies(2);
        $service = app(AnnualSectorMetricService::class);

        foreach (range(1, 10) as $index) {
            $regency = $regencies[$index % 2];
            DisasterAnnualMetric::query()->create([
                'regency_id' => $regency->id,
                'kode_wilayah' => $regency->kode_kabupaten_kota,
                'tahun' => 2020 + ($index % 3),
                'jenis_bencana' => $index % 2 === 0 ? 'Banjir' : 'Tanah Longsor',
                'grain_key' => "bencana-{$regency->kode_kabupaten_kota}-{$index}",
                'jumlah_kejadian' => $index,
                'kejadian_terverifikasi' => $index,
                'sumber_data' => 'BPBA Aceh',
                'is_verified' => true,
            ]);
        }

        $report = $service->evaluateMlReadiness('kebencanaan');

        $this->assertFalse($report['target_readiness']['disaster_risk_classification']);
        $this->assertSame(10, $report['feature_summary']['verified_rows']);
        $this->assertSame(2, $report['feature_summary']['verified_distinct_disaster_types']);
        $this->assertSame('kategori_risiko', $report['feature_summary']['label_column']);
        $this->assertSame(0, $report['feature_summary']['verified_label_rows']);
        $this->assertSame(0, $report['feature_summary']['verified_coordinate_rows']);
        $this->assertStringContainsString('minimal 10 label', implode(' ', $report['blocked_reasons']['disaster_risk_classification']));
        $this->assertStringContainsString('latitude/longitude', implode(' ', $report['blocked_reasons']['disaster_risk_classification']));
    }

    public function test_disaster_classification_requires_label_source_two_classes_and_pre_event_coordinates(): void
    {
        $regencies = $this->seedRegencies(2);
        $service = app(AnnualSectorMetricService::class);

        foreach (range(1, 10) as $index) {
            $regency = $regencies[$index % 2];
            DisasterAnnualMetric::query()->create([
                'regency_id' => $regency->id,
                'kode_wilayah' => $regency->kode_kabupaten_kota,
                'tahun' => 2020 + ($index % 3),
                'jenis_bencana' => $index % 2 === 0 ? 'Banjir' : 'Tanah Longsor',
                'grain_key' => "bencana-label-{$regency->kode_kabupaten_kota}-{$index}",
                'jumlah_kejadian' => $index,
                'kejadian_terverifikasi' => $index,
                'kategori_risiko' => $index % 2 === 0 ? 'Tinggi' : 'Sedang',
                'sumber_label' => 'BPBA Aceh - Peta Risiko 2024',
                'latitude' => 5.1 + ($index / 100),
                'longitude' => 95.3 + ($index / 100),
                'sumber_data' => 'BPBA Aceh',
                'is_verified' => true,
            ]);
        }

        $ready = $service->evaluateMlReadiness('kebencanaan');
        $this->assertTrue($ready['target_readiness']['disaster_risk_classification']);
        $this->assertSame(10, $ready['feature_summary']['verified_label_rows']);
        $this->assertSame(2, $ready['feature_summary']['distinct_risk_classes']);
        $this->assertSame(10, $ready['feature_summary']['verified_coordinate_rows']);
        $this->assertSame([], $ready['blocked_reasons']['disaster_risk_classification'] ?? []);

        DisasterAnnualMetric::query()->update(['sumber_label' => null]);
        $blocked = $service->evaluateMlReadiness('kebencanaan');
        $this->assertFalse($blocked['target_readiness']['disaster_risk_classification']);
        $this->assertSame(0, $blocked['feature_summary']['verified_label_rows']);
    }
}
