<?php

namespace App\Services;

use App\Models\DatasetVersion;
use App\Models\MlPredictionJob;
use App\Models\MlSector;
use App\Models\MlTarget;
use App\Models\MlTrainingJob;
use App\Models\MlTrainingRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MlPipelineRegistry
{
    public const PIPELINE_VERSION = '2.1.0';

    public const PIPELINES = [
        'kependudukan:population_cluster' => [
            'sector' => 'kependudukan',
            'target' => 'population_cluster',
            'task_type' => 'clustering',
            'pipeline_version' => self::PIPELINE_VERSION,
            'model_name' => 'KMeans Kependudukan',
            'algorithms' => ['K-Means'],
            'default_algorithm' => 'K-Means',
            'train_path' => '/api/ml/kependudukan/train',
            'predict_path' => '/api/ml/kependudukan/cluster',
            'predict_version_path' => '/api/ml/kependudukan/cluster-by-version',
            'activate_path' => '/api/ml/kependudukan/activate',
            'deactivate_path' => '/api/ml/kependudukan/deactivate',
            'verify_path' => '/api/ml/kependudukan/verify',
            'rollback_path' => '/api/ml/kependudukan/rollback',
            'min_rows' => 4,
            'feature_schema' => ['jumlah_penduduk', 'kepadatan_penduduk_per_km2', 'laju_pertumbuhan_penduduk_persen'],
            'target_schema' => null,
            'allowed_parameters' => [
                'n_clusters',
                'init',
                'n_init',
                'max_iter',
                'random_state',
                'use_standard_scaler',
                'evaluate_k_candidates',
            ],
        ],
        'kependudukan:population_forecast' => [
            'sector' => 'kependudukan',
            'target' => 'population_forecast',
            'task_type' => 'forecasting',
            'pipeline_version' => self::PIPELINE_VERSION,
            'model_name' => 'SARIMAX Forecasting Kependudukan',
            'algorithms' => ['SARIMAX'],
            'default_algorithm' => 'SARIMAX',
            'train_path' => '/api/ml/kependudukan/train-forecast',
            'predict_path' => '/api/ml/kependudukan/forecast',
            'predict_version_path' => '/api/ml/kependudukan/forecast-by-version',
            'activate_path' => '/api/ml/kependudukan/activate-forecast',
            'deactivate_path' => '/api/ml/kependudukan/deactivate-forecast',
            'verify_path' => '/api/ml/kependudukan/verify-forecast',
            'rollback_path' => '/api/ml/kependudukan/rollback-forecast',
            'min_rows' => 6,
            'feature_schema' => ['tahun', 'jumlah_penduduk'],
            'target_schema' => ['column' => 'jumlah_penduduk', 'unit' => 'jiwa'],
            'allowed_parameters' => ['order', 'seasonal_order', 'trend', 'frequency', 'forecast_horizon', 'exog_columns', 'kode_wilayah', 'test_size', 'validation_method'],
        ],
        'pendidikan:education_indicator_rf' => [
            'sector' => 'pendidikan',
            'target' => 'education_indicator_rf',
            'task_type' => 'classification_or_regression',
            'pipeline_version' => self::PIPELINE_VERSION,
            'model_name' => 'Random Forest Indikator Pendidikan',
            'algorithms' => ['RandomForestRegressor', 'RandomForestClassifier'],
            'default_algorithm' => 'RandomForestRegressor',
            'train_path' => '/api/ml/pendidikan/train-rf',
            'predict_path' => '/api/ml/pendidikan/predict-rf',
            'predict_version_path' => '/api/ml/pendidikan/predict-rf-by-version',
            'activate_path' => '/api/ml/pendidikan/activate-rf',
            'deactivate_path' => '/api/ml/pendidikan/deactivate-rf',
            'verify_path' => '/api/ml/pendidikan/verify-rf',
            'rollback_path' => '/api/ml/pendidikan/rollback-rf',
            'min_rows' => 8,
            'feature_schema' => ['jumlah_sekolah_sd', 'jumlah_sekolah_smp', 'jumlah_sekolah_sma', 'jumlah_sekolah', 'jumlah_murid_sd', 'jumlah_murid_smp', 'jumlah_murid_sma', 'jumlah_guru', 'persen_ruang_baik', 'tahun', 'jenjang'],
            'target_schema' => ['allowed_columns' => ['rasio_murid_guru', 'rata_rata_lama_sekolah', 'kategori_kondisi_pendidikan', 'kategori_distribusi_sekolah']],
            'allowed_parameters' => ['target_column', 'task_mode', 'features', 'n_estimators', 'max_depth', 'min_samples_split', 'min_samples_leaf', 'random_state', 'test_size', 'balance_classes', 'exclude_derived_leakage'],
        ],
        'pertanian:agriculture_region_cluster' => [
            'sector' => 'pertanian',
            'target' => 'agriculture_region_cluster',
            'task_type' => 'clustering',
            'pipeline_version' => self::PIPELINE_VERSION,
            'model_name' => 'KMeans Clustering Wilayah Pertanian',
            'algorithms' => ['K-Means'],
            'default_algorithm' => 'K-Means',
            'train_path' => '/api/ml/pertanian/train-clusters',
            'predict_path' => '/api/ml/pertanian/cluster',
            'predict_version_path' => '/api/ml/pertanian/cluster-by-version',
            'activate_path' => '/api/ml/pertanian/activate-clusters',
            'deactivate_path' => '/api/ml/pertanian/deactivate-clusters',
            'verify_path' => '/api/ml/pertanian/verify-clusters',
            'rollback_path' => '/api/ml/pertanian/rollback-clusters',
            'min_rows' => 6,
            'feature_schema' => ['luas_tanam_ha', 'luas_panen_ha', 'luas_ha', 'produksi_ton', 'produksi_padi', 'produktivitas', 'curah_hujan_mm', 'suhu_c'],
            'target_schema' => null,
            'allowed_parameters' => ['n_clusters', 'init', 'n_init', 'max_iter', 'random_state', 'use_standard_scaler', 'evaluate_k_candidates', 'features', 'tahun'],
        ],
        'kesehatan:health_region_cluster' => [
            'sector' => 'kesehatan',
            'target' => 'health_region_cluster',
            'task_type' => 'clustering',
            'pipeline_version' => self::PIPELINE_VERSION,
            'model_name' => 'KMeans Clustering Indikator Kesehatan',
            'algorithms' => ['K-Means'],
            'default_algorithm' => 'K-Means',
            'train_path' => '/api/ml/kesehatan/train-clusters',
            'predict_path' => '/api/ml/kesehatan/cluster',
            'predict_version_path' => '/api/ml/kesehatan/cluster-by-version',
            'activate_path' => '/api/ml/kesehatan/activate-clusters',
            'deactivate_path' => '/api/ml/kesehatan/deactivate-clusters',
            'verify_path' => '/api/ml/kesehatan/verify-clusters',
            'rollback_path' => '/api/ml/kesehatan/rollback-clusters',
            'min_rows' => 6,
            'feature_schema' => ['jumlah_kasus_penyakit', 'jumlah_faskes', 'jumlah_rumah_sakit', 'jumlah_tenaga_medis', 'rasio_tenaga_medis_per_1000', 'rasio_faskes_per_10000', 'indeks_sanitasi', 'cakupan_kia', 'jumlah_penduduk'],
            'target_schema' => null,
            'allowed_parameters' => ['n_clusters', 'init', 'n_init', 'max_iter', 'random_state', 'use_standard_scaler', 'evaluate_k_candidates', 'features', 'tahun'],
        ],
        'kebencanaan:disaster_risk_classification' => [
            'sector' => 'kebencanaan',
            'target' => 'disaster_risk_classification',
            'task_type' => 'classification',
            'pipeline_version' => self::PIPELINE_VERSION,
            'model_name' => 'Random Forest Classifier Risiko Kebencanaan',
            'algorithms' => ['RandomForestClassifier'],
            'default_algorithm' => 'RandomForestClassifier',
            'train_path' => '/api/ml/kebencanaan/train-risk',
            'predict_path' => '/api/ml/kebencanaan/classify-risk',
            'predict_version_path' => '/api/ml/kebencanaan/classify-risk-by-version',
            'activate_path' => '/api/ml/kebencanaan/activate-risk',
            'deactivate_path' => '/api/ml/kebencanaan/deactivate-risk',
            'verify_path' => '/api/ml/kebencanaan/verify-risk',
            'rollback_path' => '/api/ml/kebencanaan/rollback-risk',
            'min_rows' => 10,
            'feature_schema' => ['latitude', 'longitude', 'elevasi_m', 'kemiringan_lereng_deg', 'curah_hujan_mm', 'jarak_sungai_km', 'frekuensi_historis', 'bulan', 'jenis_bencana', 'musim'],
            'target_schema' => ['allowed_columns' => ['kategori_risiko', 'tingkat_risiko', 'risk_level']],
            'allowed_parameters' => ['target_column', 'features', 'n_estimators', 'max_depth', 'min_samples_split', 'min_samples_leaf', 'random_state', 'test_size', 'balance_classes', 'exclude_post_event_leakage', 'split_strategy'],
        ],

        // Legacy pipeline entries kept strictly for backward compatibility with archived versions & tests
        'pendidikan:student_distribution_cluster' => [
            'sector' => 'pendidikan',
            'target' => 'student_distribution_cluster',
            'task_type' => 'clustering',
            'model_name' => 'KMeans Distribusi Murid Pendidikan (Legacy)',
            'algorithms' => ['K-Means'],
            'default_algorithm' => 'K-Means',
            'train_path' => '/api/ml/pendidikan/train-students',
            'predict_path' => '/api/ml/pendidikan/cluster-students',
            'predict_version_path' => '/api/ml/pendidikan/cluster-students-by-version',
            'activate_path' => '/api/ml/pendidikan/activate-students',
            'deactivate_path' => '/api/ml/pendidikan/deactivate-students',
            'verify_path' => '/api/ml/pendidikan/verify-students',
            'rollback_path' => '/api/ml/pendidikan/rollback-students',
            'min_rows' => 4,
            'allowed_parameters' => ['n_clusters', 'features'],
            'legacy' => true,
        ],
        'kesehatan:health_risk_classification' => [
            'sector' => 'kesehatan',
            'target' => 'health_risk_classification',
            'task_type' => 'classification',
            'model_name' => 'XGBoost Klasifikasi Risiko Kesehatan (Legacy)',
            'algorithms' => ['XGBoost'],
            'default_algorithm' => 'XGBoost',
            'train_path' => '/api/ml/kesehatan/train-risk',
            'predict_path' => '/api/ml/kesehatan/classify-risk',
            'predict_version_path' => '/api/ml/kesehatan/classify-risk-by-version',
            'activate_path' => '/api/ml/kesehatan/activate-risk',
            'deactivate_path' => '/api/ml/kesehatan/deactivate-risk',
            'verify_path' => '/api/ml/kesehatan/verify-risk',
            'rollback_path' => '/api/ml/kesehatan/rollback-risk',
            'min_rows' => 12,
            'allowed_parameters' => ['features', 'n_estimators', 'max_depth', 'learning_rate', 'test_size', 'balance_classes'],
            'legacy' => true,
        ],
        'pertanian:agricultural_productivity' => [
            'sector' => 'pertanian',
            'target' => 'agricultural_productivity',
            'task_type' => 'regression',
            'model_name' => 'Random Forest Produktivitas Pertanian (Legacy)',
            'algorithms' => ['RandomForestRegressor'],
            'default_algorithm' => 'RandomForestRegressor',
            'train_path' => '/api/ml/pertanian/train-productivity',
            'predict_path' => '/api/ml/pertanian/predict-productivity',
            'predict_version_path' => '/api/ml/pertanian/predict-productivity-by-version',
            'activate_path' => '/api/ml/pertanian/activate-productivity',
            'deactivate_path' => '/api/ml/pertanian/deactivate-productivity',
            'verify_path' => '/api/ml/pertanian/verify-productivity',
            'rollback_path' => '/api/ml/pertanian/rollback-productivity',
            'min_rows' => 10,
            'allowed_parameters' => ['target_column', 'features', 'n_estimators', 'max_depth', 'min_samples_split', 'test_size', 'exclude_derived_leakage'],
            'legacy' => true,
        ],
        'kebencanaan:disaster_hotspot_clustering' => [
            'sector' => 'kebencanaan',
            'target' => 'disaster_hotspot_clustering',
            'task_type' => 'spatio_temporal_clustering',
            'model_name' => 'ST-DBSCAN Hotspot Kebencanaan (Legacy)',
            'algorithms' => ['ST-DBSCAN'],
            'default_algorithm' => 'ST-DBSCAN',
            'train_path' => '/api/ml/kebencanaan/train-hotspots',
            'predict_path' => '/api/ml/kebencanaan/cluster-hotspots',
            'predict_version_path' => '/api/ml/kebencanaan/cluster-hotspots-by-version',
            'activate_path' => '/api/ml/kebencanaan/activate-hotspots',
            'deactivate_path' => '/api/ml/kebencanaan/deactivate-hotspots',
            'verify_path' => '/api/ml/kebencanaan/verify-hotspots',
            'rollback_path' => '/api/ml/kebencanaan/rollback-hotspots',
            'min_rows' => 5,
            'allowed_parameters' => ['eps_spatial_km', 'eps_temporal_days', 'min_samples'],
            'legacy' => true,
        ],
    ];

    public function defaultTargetForSector(string $sectorSlug): ?string
    {
        return match ($sectorSlug) {
            'kependudukan' => 'population_cluster',
            'pendidikan' => 'education_indicator_rf',
            'kesehatan' => 'health_region_cluster',
            'pertanian' => 'agriculture_region_cluster',
            'kebencanaan' => 'disaster_risk_classification',
            default => null,
        };
    }

    public function get(string $sectorSlug, ?string $targetSlug = null): ?array
    {
        $resolvedTarget = $targetSlug ?: $this->defaultTargetForSector($sectorSlug);
        if (! $resolvedTarget) {
            return null;
        }

        return self::PIPELINES["{$sectorSlug}:{$resolvedTarget}"] ?? null;
    }

    public function getTrainingPipeline(string $sectorSlug, string $targetSlug): ?array
    {
        $pipeline = $this->get($sectorSlug, $targetSlug);
        if (! $pipeline) {
            return null;
        }

        if (! Schema::hasTable('ml_sectors') || ! Schema::hasTable('ml_targets')) {
            return empty($pipeline['legacy']) ? $pipeline : null;
        }

        $sectorId = MlSector::query()->where('slug', $sectorSlug)->value('id');
        $targetStatus = $sectorId
            ? MlTarget::query()
                ->where('sector_id', $sectorId)
                ->where('slug', $targetSlug)
                ->value('status')
            : null;

        if ($targetStatus === 'deprecated' || (! empty($pipeline['legacy']) && $targetStatus !== 'ready')) {
            return null;
        }

        return $pipeline;
    }

    public function validateTrainingConfig(
        string $sectorSlug,
        string $targetSlug,
        ?string $algorithm,
        array $parameters,
    ): array {
        $pipeline = $this->getTrainingPipeline($sectorSlug, $targetSlug);
        if (! $pipeline) {
            throw ValidationException::withMessages([
                'target_slug' => ["Pipeline untuk sektor {$sectorSlug} dan target {$targetSlug} tidak tersedia."],
            ]);
        }

        $chosenAlgorithm = $algorithm ?: $this->resolveDefaultAlgorithm(
            $targetSlug,
            $pipeline['default_algorithm'],
            $parameters,
        );
        if (! in_array($chosenAlgorithm, $pipeline['algorithms'], true)) {
            throw ValidationException::withMessages([
                'algorithm' => ['Algoritma tidak termasuk dalam allowlist pipeline ini.'],
            ]);
        }

        $allowedKeys = $pipeline['allowed_parameters'];
        $sanitized = [];

        foreach ($parameters as $key => $value) {
            if ($key === 'algorithm') {
                continue;
            }
            if (! in_array($key, $allowedKeys, true)) {
                throw ValidationException::withMessages([
                    "parameters.{$key}" => ["Parameter '{$key}' tidak diizinkan untuk pipeline {$targetSlug}."],
                ]);
            }
            $sanitized[$key] = $this->validateSingleParameter($targetSlug, $key, $value);
        }

        return [
            'algorithm' => $chosenAlgorithm,
            'parameters' => $sanitized,
        ];
    }

    /**
     * Resolve the default algorithm based on explicit task/target column when algorithm is omitted.
     */
    private function resolveDefaultAlgorithm(string $targetSlug, string $fallback, array $parameters): string
    {
        if ($targetSlug !== 'education_indicator_rf') {
            return $fallback;
        }

        $taskMode = strtolower(trim((string) ($parameters['task_mode'] ?? 'auto')));
        $targetColumn = strtolower(trim((string) ($parameters['target_column'] ?? '')));

        if (
            $taskMode === 'classification'
            || ($taskMode === 'auto' && in_array($targetColumn, ['kategori_kondisi_pendidikan', 'kategori_distribusi_sekolah'], true))
        ) {
            return 'RandomForestClassifier';
        }

        if (
            $taskMode === 'regression'
            || ($taskMode === 'auto' && in_array($targetColumn, ['rasio_murid_guru', 'rata_rata_lama_sekolah'], true))
        ) {
            return 'RandomForestRegressor';
        }

        return $fallback;
    }

    private function validateSingleParameter(string $targetSlug, string $key, mixed $value): mixed
    {
        return match ("{$targetSlug}:{$key}") {
            'population_cluster:n_clusters' => $this->validateIntRange($key, $value, 2, 6),
            'population_cluster:init' => $this->validateEnum($key, $value, ['k-means++', 'random']),
            'population_cluster:n_init' => $this->validateIntRange($key, $value, 10, 100),
            'population_cluster:max_iter' => $this->validateIntRange($key, $value, 100, 1000),
            'population_cluster:random_state' => $this->validateIntRange($key, $value, 0, 999999),
            'population_cluster:use_standard_scaler' => $this->validateMandatoryTrue($key, $value),
            'population_cluster:evaluate_k_candidates' => $this->validateBool($key, $value),

            'population_forecast:order' => $this->validateIntTuple($key, $value, 3, 0, 3),
            'population_forecast:seasonal_order' => $this->validateIntTuple($key, $value, 4, 0, 12),
            'population_forecast:trend' => $this->validateEnum($key, $value, ['n', 'c', 't', 'ct']),
            'population_forecast:frequency' => $this->validateEnum($key, $value, ['A', 'AS', 'YS', 'Y', 'YE']),
            'population_forecast:forecast_horizon' => $this->validateIntRange($key, $value, 1, 10),
            'population_forecast:test_size' => $this->validateFloatRange($key, $value, 0.15, 0.4),
            'population_forecast:validation_method' => $this->validateEnum($key, $value, ['time_split', 'walk_forward']),
            'population_forecast:exog_columns' => $this->validateStringArray($key, $value, [
                'jumlah_kelahiran',
                'jumlah_kematian',
                'migrasi_masuk',
                'migrasi_keluar',
                'kepadatan_penduduk_per_km2',
                'laju_pertumbuhan_penduduk_persen',
            ]),
            'population_forecast:kode_wilayah' => $this->validateOptionalRegionCode($key, $value),

            'education_indicator_rf:target_column' => $this->validateEnum($key, $value, ['rasio_murid_guru', 'rata_rata_lama_sekolah', 'kategori_kondisi_pendidikan', 'kategori_distribusi_sekolah']),
            'education_indicator_rf:task_mode' => $this->validateEnum($key, $value, ['auto', 'regression', 'classification']),
            'education_indicator_rf:features' => $this->validateStringArray($key, $value, [
                'jumlah_sekolah_sd',
                'jumlah_sekolah_smp',
                'jumlah_sekolah_sma',
                'jumlah_sekolah',
                'jumlah_murid_sd',
                'jumlah_murid_smp',
                'jumlah_murid_sma',
                'jumlah_guru',
                'rasio_murid_guru',
                'persen_ruang_baik',
                'rata_rata_lama_sekolah',
                'tahun',
                'jenjang',
            ], true),
            'education_indicator_rf:n_estimators' => $this->validateIntRange($key, $value, 10, 500),
            'education_indicator_rf:max_depth' => $value === null ? null : $this->validateIntRange($key, $value, 2, 30),
            'education_indicator_rf:min_samples_split' => $this->validateIntRange($key, $value, 2, 20),
            'education_indicator_rf:min_samples_leaf' => $this->validateIntRange($key, $value, 1, 20),
            'education_indicator_rf:random_state' => $this->validateIntRange($key, $value, 0, 999999),
            'education_indicator_rf:test_size' => $this->validateFloatRange($key, $value, 0.15, 0.4),
            'education_indicator_rf:balance_classes' => $this->validateBool($key, $value),
            'education_indicator_rf:exclude_derived_leakage' => $this->validateMandatoryTrue($key, $value),

            'agriculture_region_cluster:n_clusters' => $this->validateIntRange($key, $value, 2, 6),
            'agriculture_region_cluster:init' => $this->validateEnum($key, $value, ['k-means++', 'random']),
            'agriculture_region_cluster:n_init' => $this->validateIntRange($key, $value, 10, 100),
            'agriculture_region_cluster:max_iter' => $this->validateIntRange($key, $value, 100, 1000),
            'agriculture_region_cluster:random_state' => $this->validateIntRange($key, $value, 0, 999999),
            'agriculture_region_cluster:use_standard_scaler' => $this->validateMandatoryTrue($key, $value),
            'agriculture_region_cluster:evaluate_k_candidates' => $this->validateBool($key, $value),
            'agriculture_region_cluster:tahun' => $value === null ? null : $this->validateIntRange($key, $value, 1945, 2100),
            'agriculture_region_cluster:features' => $this->validateStringArray($key, $value, [
                'luas_tanam_ha',
                'luas_panen_ha',
                'luas_ha',
                'produksi_ton',
                'produksi_padi',
                'produktivitas',
                'curah_hujan_mm',
                'suhu_c',
            ], true),

            'health_region_cluster:n_clusters' => $this->validateIntRange($key, $value, 2, 6),
            'health_region_cluster:init' => $this->validateEnum($key, $value, ['k-means++', 'random']),
            'health_region_cluster:n_init' => $this->validateIntRange($key, $value, 10, 100),
            'health_region_cluster:max_iter' => $this->validateIntRange($key, $value, 100, 1000),
            'health_region_cluster:random_state' => $this->validateIntRange($key, $value, 0, 999999),
            'health_region_cluster:use_standard_scaler' => $this->validateMandatoryTrue($key, $value),
            'health_region_cluster:evaluate_k_candidates' => $this->validateBool($key, $value),
            'health_region_cluster:tahun' => $value === null ? null : $this->validateIntRange($key, $value, 1945, 2100),
            'health_region_cluster:features' => $this->validateStringArray($key, $value, [
                'jumlah_kasus_penyakit',
                'jumlah_faskes',
                'jumlah_rumah_sakit',
                'jumlah_tenaga_medis',
                'rasio_tenaga_medis_per_1000',
                'rasio_faskes_per_10000',
                'indeks_sanitasi',
                'cakupan_kia',
                'jumlah_penduduk',
            ], true),

            'disaster_risk_classification:target_column' => $this->validateEnum($key, $value, ['kategori_risiko', 'tingkat_risiko', 'risk_level']),
            'disaster_risk_classification:features' => $this->validateStringArray($key, $value, [
                'latitude',
                'longitude',
                'elevasi_m',
                'kemiringan_lereng_deg',
                'curah_hujan_mm',
                'jarak_sungai_km',
                'frekuensi_historis',
                'bulan',
                'jenis_bencana',
                'musim',
            ], true),
            'disaster_risk_classification:n_estimators' => $this->validateIntRange($key, $value, 10, 500),
            'disaster_risk_classification:max_depth' => $value === null ? null : $this->validateIntRange($key, $value, 2, 30),
            'disaster_risk_classification:min_samples_split' => $this->validateIntRange($key, $value, 2, 20),
            'disaster_risk_classification:min_samples_leaf' => $this->validateIntRange($key, $value, 1, 20),
            'disaster_risk_classification:random_state' => $this->validateIntRange($key, $value, 0, 999999),
            'disaster_risk_classification:test_size' => $this->validateFloatRange($key, $value, 0.15, 0.4),
            'disaster_risk_classification:balance_classes' => $this->validateBool($key, $value),
            'disaster_risk_classification:exclude_post_event_leakage' => $this->validateMandatoryTrue($key, $value),
            'disaster_risk_classification:split_strategy' => $this->validateEnum($key, $value, ['auto', 'stratified', 'region', 'time']),

            'student_distribution_cluster:n_clusters' => $this->validateIntRange($key, $value, 2, 6),
            'student_distribution_cluster:features' => $this->validateStringArray($key, $value, [
                'jumlah_murid_sd',
                'jumlah_murid_smp',
                'jumlah_murid_sma',
                'jumlah_sekolah_sd',
                'jumlah_sekolah_smp',
                'jumlah_sekolah_sma',
                'jumlah_guru',
                'rasio_murid_guru',
            ], true),

            'health_risk_classification:features' => $this->validateStringArray($key, $value, [
                'jumlah_kasus_penyakit',
                'jumlah_faskes',
                'jumlah_tenaga_medis',
                'rasio_tenaga_medis_per_1000',
                'indeks_sanitasi',
                'cakupan_kia',
                'jumlah_penduduk',
            ], true),
            'health_risk_classification:n_estimators' => $this->validateIntRange($key, $value, 10, 500),
            'health_risk_classification:max_depth' => $this->validateIntRange($key, $value, 2, 10),
            'health_risk_classification:learning_rate' => $this->validateFloatRange($key, $value, 0.01, 0.5),
            'health_risk_classification:test_size' => $this->validateFloatRange($key, $value, 0.15, 0.4),
            'health_risk_classification:balance_classes' => $this->validateBool($key, $value),

            'agricultural_productivity:target_column' => $this->validateEnum($key, $value, ['produktivitas', 'produksi_ton']),
            'agricultural_productivity:features' => $this->validateStringArray($key, $value, [
                'luas_tanam_ha',
                'luas_panen_ha',
                'luas_ha',
                'produksi_ton',
                'curah_hujan_mm',
                'suhu_c',
                'tahun',
                'komoditas',
                'jenis_lahan',
                'musim_tanam',
            ], true),
            'agricultural_productivity:n_estimators' => $this->validateIntRange($key, $value, 10, 500),
            'agricultural_productivity:max_depth' => $value === null ? null : $this->validateIntRange($key, $value, 2, 30),
            'agricultural_productivity:min_samples_split' => $this->validateIntRange($key, $value, 2, 20),
            'agricultural_productivity:test_size' => $this->validateFloatRange($key, $value, 0.15, 0.4),
            'agricultural_productivity:exclude_derived_leakage' => $this->validateBool($key, $value),

            'disaster_hotspot_clustering:eps_spatial_km' => $this->validateFloatRange($key, $value, 0.5, 200.0),
            'disaster_hotspot_clustering:eps_temporal_days' => $this->validateFloatRange($key, $value, 1.0, 365.0),
            'disaster_hotspot_clustering:min_samples' => $this->validateIntRange($key, $value, 2, 50),

            default => $value,
        };
    }

    private function validateIntRange(string $key, mixed $value, int $min, int $max): int
    {
        if (! is_int($value) && ! (is_numeric($value) && (string) (int) $value === (string) $value)) {
            throw ValidationException::withMessages(["parameters.{$key}" => ["Parameter {$key} harus berupa bilangan bulat."]]);
        }
        $int = (int) $value;
        if ($int < $min || $int > $max) {
            throw ValidationException::withMessages(["parameters.{$key}" => ["Parameter {$key} harus berada di rentang {$min}..{$max}."]]);
        }

        return $int;
    }

    private function validateFloatRange(string $key, mixed $value, float $min, float $max): float
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(["parameters.{$key}" => ["Parameter {$key} harus berupa angka."]]);
        }
        $num = (float) $value;
        if ($num < $min || $num > $max) {
            throw ValidationException::withMessages(["parameters.{$key}" => ["Parameter {$key} harus berada di rentang {$min}..{$max}."]]);
        }

        return $num;
    }

    private function validateIntTuple(string $key, mixed $value, int $len, int $min, int $max): array
    {
        if (! is_array($value) || count($value) !== $len) {
            throw ValidationException::withMessages(["parameters.{$key}" => ["Parameter {$key} harus berupa array {$len} bilangan bulat."]]);
        }
        $out = [];
        foreach (array_values($value) as $item) {
            $out[] = $this->validateIntRange($key, $item, $min, $max);
        }

        return $out;
    }

    private function validateStringArray(string $key, mixed $value, array $allowed, bool $nonEmpty = false): array
    {
        if (! is_array($value) || ($nonEmpty && $value === [])) {
            throw ValidationException::withMessages(["parameters.{$key}" => ["Parameter {$key} harus berupa daftar kolom yang valid."]]);
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_string($item) || ! in_array($item, $allowed, true)) {
                throw ValidationException::withMessages(["parameters.{$key}" => ["Nilai '{$item}' pada {$key} tidak diizinkan."]]);
            }
            $out[] = $item;
        }

        return array_values(array_unique($out));
    }

    private function validateOptionalRegionCode(string $key, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^\d{4}$/', $value)) {
            throw ValidationException::withMessages(["parameters.{$key}" => ['kode_wilayah harus berupa 4 digit kode BPS.']]);
        }

        return $value;
    }

    private function validateBool(string $key, mixed $value): bool
    {
        if (! is_bool($value)) {
            throw ValidationException::withMessages(["parameters.{$key}" => ["Parameter {$key} harus boolean."]]);
        }

        return $value;
    }

    private function validateMandatoryTrue(string $key, mixed $value): bool
    {
        if ($value !== true) {
            throw ValidationException::withMessages([
                "parameters.{$key}" => ["Pengamanan {$key} bersifat wajib dan tidak boleh dinonaktifkan."],
            ]);
        }

        return true;
    }

    private function validateEnum(string $key, mixed $value, array $allowed): string
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw ValidationException::withMessages(["parameters.{$key}" => ["Parameter {$key} harus salah satu dari: ".implode(', ', $allowed).'.']]);
        }

        return $value;
    }

    public function buildPredictionsFromResponse(
        MlPredictionJob $job,
        string $targetSlug,
        array $mlData,
    ): array {
        $base = [
            'prediction_job_id' => $job->id,
            'dataset_version_id' => $job->dataset_version_id,
            'sector_id' => $job->sector_id,
            'target_id' => $job->target_id,
            'task_type' => $job->task_type,
            'model_version_id' => $job->model_version_id,
            'period' => $job->period,
            'prediction_type' => $targetSlug,
        ];

        if ($targetSlug === 'population_forecast') {
            $rows = [];
            foreach ($mlData['forecasts'] ?? [] as $series) {
                $rows[] = [
                    ...$base,
                    'region_code' => (string) ($series['kode_wilayah'] ?? ''),
                    'region_name' => (string) ($series['nama_wilayah'] ?? ''),
                    'output' => [
                        'historical' => $series['historical'] ?? [],
                        'forecast' => $series['forecast'] ?? [],
                    ],
                ];
            }

            return $rows;
        }

        if ($targetSlug === 'disaster_hotspot_clustering') {
            $rows = [];
            foreach ($mlData['hotspots'] ?? [] as $item) {
                $rows[] = [
                    ...$base,
                    'region_code' => (string) ($item['kode_wilayah'] ?? ''),
                    'region_name' => (string) ($item['nama_wilayah'] ?? $item['jenis_bencana'] ?? ''),
                    'output' => $item,
                ];
            }

            return $rows;
        }

        $rows = [];
        foreach ($mlData['predictions'] ?? [] as $item) {
            $rows[] = [
                ...$base,
                'region_code' => (string) ($item['kode_wilayah'] ?? ''),
                'region_name' => (string) ($item['nama_wilayah'] ?? $item['jenis_bencana'] ?? ''),
                'output' => $item,
            ];
        }

        return $rows;
    }

    /**
     * Assemble a unified 7C training payload carrying governance metadata and algorithm parameters.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function buildTrainingPayload(
        MlTrainingJob $job,
        MlTrainingRequest $request,
        MlTarget $target,
        DatasetVersion $version,
        string $verifiedChecksum,
        array $rows,
        array $extraFlatParams = [],
    ): array {
        $pipeline = $this->get($target->sector?->slug ?? '', $target->slug) ?? [];
        $params = is_array($request->parameters) ? $request->parameters : [];
        $algorithm = is_string($params['algorithm'] ?? null)
            ? $params['algorithm']
            : ($pipeline['default_algorithm'] ?? null);
        unset($params['algorithm']);

        $payload = [
            'job_uuid' => $job->job_uuid,
            'dataset_checksum' => $verifiedChecksum,
            'rows' => $rows,
            ...$extraFlatParams,
            ...$params,
        ];

        // Legacy routers do not declare UnifiedTrainingContractMixin yet; attach unified metadata only for canonical pipelines.
        if (! ($pipeline['legacy'] ?? false)) {
            $payload['sector'] = $pipeline['sector'];
            $payload['target_code'] = $target->slug;
            $payload['task_type'] = $pipeline['task_type'];
            $payload['dataset_id'] = $version->dataset_id;
            $payload['dataset_version_id'] = $version->id;
            $payload['pipeline_version'] = $pipeline['pipeline_version'] ?? self::PIPELINE_VERSION;
            $payload['algorithm'] = $algorithm;
            $payload['hyperparameters'] = $params;
            $configuredSchema = is_array($pipeline['feature_schema'] ?? null)
                ? $pipeline['feature_schema']
                : [];
            $resolvedFeatureSchema = $params['features'] ?? $configuredSchema;
            if (! isset($params['features']) && $rows !== [] && is_array($rows[0] ?? null)) {
                $rowColumns = array_map(
                    static fn (int|string $col): string => strtolower((string) $col),
                    array_keys($rows[0]),
                );
                if (
                    $target->slug === 'disaster_risk_classification'
                    && in_array('tanggal_kejadian', $rowColumns, true)
                    && ! in_array('bulan', $rowColumns, true)
                ) {
                    $rowColumns[] = 'bulan';
                }
                $targetColumn = is_string($params['target_column'] ?? null)
                    ? strtolower($params['target_column'])
                    : (is_string($pipeline['target_schema']['target_column'] ?? null)
                        ? strtolower($pipeline['target_schema']['target_column'])
                        : null);
                $presentFeatures = array_values(array_filter(
                    $configuredSchema,
                    static fn (mixed $col): bool => is_string($col)
                        && in_array(strtolower($col), $rowColumns, true)
                        && strtolower($col) !== $targetColumn,
                ));
                if ($presentFeatures !== []) {
                    $resolvedFeatureSchema = $presentFeatures;
                }
            }
            $payload['feature_schema'] = $resolvedFeatureSchema;
            $version->loadMissing('dataset');
            $vMeta = is_array($version->metadata) ? $version->metadata : [];
            $contract = is_array($vMeta['dataset_contract'] ?? null) ? $vMeta['dataset_contract'] : [];
            $provenance = is_array($vMeta['provenance'] ?? null)
                ? $vMeta['provenance']
                : (is_array($contract['provenance'] ?? null) ? $contract['provenance'] : []);
            $classification = $provenance['dataset_classification']
                ?? $contract['dataset_classification']
                ?? ($vMeta['dataset_classification'] ?? 'INTERNAL_AGGREGATE');

            $baseTargetSchema = isset($params['target_column'])
                ? ['target_column' => $params['target_column'], 'task_type' => $target->task_type]
                : ($pipeline['target_schema'] ?? []);
            if (! is_array($baseTargetSchema)) {
                $baseTargetSchema = ['target_column' => $baseTargetSchema, 'task_type' => $target->task_type];
            }
            $baseTargetSchema['dataset_classification'] = $classification;
            $baseTargetSchema['provenance'] = array_filter([
                'source_catalog_key' => $provenance['source_catalog_key'] ?? ($vMeta['source_catalog_key'] ?? null),
                'source_agency' => $provenance['source_agency'] ?? ($contract['source_organization'] ?? $version->dataset?->source),
                'source_dataset_name' => $provenance['source_dataset_name'] ?? $version->dataset?->title,
                'source_url' => $provenance['source_url'] ?? null,
                'source_license' => $provenance['source_license'] ?? ($contract['license_basis'] ?? null),
                'reference_period' => $provenance['reference_period'] ?? ($version->dataset?->period_year !== null ? (string) $version->dataset->period_year : null),
                'geographic_coverage' => $provenance['geographic_coverage'] ?? $version->dataset?->region_scope,
                'file_checksum_sha256' => $verifiedChecksum,
                'dataset_classification' => $classification,
            ], static fn ($v) => $v !== null && $v !== '');

            $payload['target_schema'] = $baseTargetSchema;
            $payload['random_seed'] = $params['random_state'] ?? null;
            $payload['requested_by'] = $request->requested_by;
            $payload['training_job_id'] = $job->id;
            $payload['request_id'] = $job->job_uuid;
        }

        return $payload;
    }

    /**
     * Normalize training response data returned by FastAPI so Laravel job results carry unified 7C keys.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalizeTrainingResult(
        array $data,
        MlTrainingJob $job,
        MlTarget $target,
        DatasetVersion $version,
        string $verifiedChecksum,
    ): array {
        $pipeline = $this->get($target->sector?->slug ?? '', $target->slug) ?? [];

        return array_merge($data, [
            'training_job_id' => $data['training_job_id'] ?? $job->id,
            'request_id' => $data['request_id'] ?? $job->job_uuid,
            'target_code' => $data['target_code'] ?? $target->slug,
            'pipeline_version' => $data['pipeline_version'] ?? ($pipeline['pipeline_version'] ?? self::PIPELINE_VERSION),
            'status' => $data['status'] ?? 'COMPLETED',
            'artifact_checksum' => $data['artifact_checksum'] ?? ($data['checksum'] ?? null),
            'dataset_checksum' => $verifiedChecksum,
            'dataset_provenance' => $data['dataset_provenance'] ?? [
                'dataset_id' => $version->dataset_id,
                'dataset_version_id' => $version->id,
                'dataset_checksum' => $verifiedChecksum,
            ],
            'diagnostics' => $data['diagnostics'] ?? [],
            'warnings' => $data['warnings'] ?? [],
            'execution_duration' => $data['execution_duration'] ?? ($data['training_duration_ms'] ?? null),
        ]);
    }
}
