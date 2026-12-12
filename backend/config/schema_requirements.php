<?php

/*
|--------------------------------------------------------------------------
| Schema Readiness Requirements (Tahap 7G)
|--------------------------------------------------------------------------
| Fokus pada tabel, kolom, index, dan foreign key kritikal untuk lima
| layanan sektoral, katalog sumber resmi, provenance, dan registry ML.
| Daftar ini sengaja terbatas pada kontrak inti agar pemeriksaan stabil
| dan dapat dipertanggungjawabkan. Tabel tambahan tetap diverifikasi
| melalui status migration di database.
*/

return [
    'postgis_required' => true,

    'spatial_tables' => [
        'regencies' => 'geom',
        'districts' => 'geom',
        'villages' => 'geom',
    ],

    'requirements' => [
        'provinces' => [
            'columns' => ['id', 'kode_provinsi', 'nama_provinsi'],
        ],
        'regencies' => [
            'columns' => ['id', 'province_id', 'kode_kabupaten_kota', 'kode_kemendagri', 'nama_kabupaten_kota', 'geom'],
            'indexes' => ['regencies_geom_gist', 'regencies_kode_kabupaten_kota_unique'],
            'foreign_keys' => [
                ['column' => 'province_id', 'references_table' => 'provinces', 'references_column' => 'id'],
            ],
        ],
        'districts' => [
            'columns' => ['id', 'regency_id', 'kode_kecamatan', 'nama_kecamatan', 'geom'],
            'indexes' => ['districts_geom_gist'],
            'foreign_keys' => [
                ['column' => 'regency_id', 'references_table' => 'regencies', 'references_column' => 'id'],
            ],
        ],
        'villages' => [
            'columns' => ['id', 'district_id', 'kode_kelurahan_desa', 'nama_kelurahan_desa'],
            'foreign_keys' => [
                ['column' => 'district_id', 'references_table' => 'districts', 'references_column' => 'id'],
            ],
        ],

        'population_annual_metrics' => [
            'columns' => ['regency_id', 'kode_wilayah', 'tahun', 'grain_key', 'jumlah_penduduk', 'kepadatan_penduduk_per_km2'],
            'indexes' => ['population_annual_metrics_grain_key_unique'],
            'foreign_keys' => [
                ['column' => 'regency_id', 'references_table' => 'regencies', 'references_column' => 'id'],
                ['column' => 'dataset_version_id', 'references_table' => 'dataset_versions', 'references_column' => 'id'],
            ],
        ],
        'education_annual_metrics' => [
            'columns' => ['regency_id', 'kode_wilayah', 'tahun', 'grain_key', 'jumlah_murid_sd', 'jumlah_murid_smp', 'jumlah_murid_sma'],
            'foreign_keys' => [
                ['column' => 'regency_id', 'references_table' => 'regencies', 'references_column' => 'id'],
            ],
        ],
        'agriculture_annual_metrics' => [
            'columns' => ['regency_id', 'kode_wilayah', 'tahun', 'komoditas', 'grain_key', 'luas_panen_ha', 'produksi_ton', 'produktivitas'],
            'foreign_keys' => [
                ['column' => 'regency_id', 'references_table' => 'regencies', 'references_column' => 'id'],
            ],
        ],
        'health_annual_metrics' => [
            'columns' => ['regency_id', 'kode_wilayah', 'tahun', 'grain_key', 'jumlah_faskes', 'jumlah_tenaga_medis'],
            'foreign_keys' => [
                ['column' => 'regency_id', 'references_table' => 'regencies', 'references_column' => 'id'],
            ],
        ],
        'disaster_annual_metrics' => [
            'columns' => ['regency_id', 'kode_wilayah', 'tahun', 'jenis_bencana', 'grain_key', 'jumlah_kejadian'],
            'foreign_keys' => [
                ['column' => 'regency_id', 'references_table' => 'regencies', 'references_column' => 'id'],
            ],
        ],

        'official_data_sources' => [
            'columns' => ['id', 'source_key', 'sector', 'agency_name', 'official_url', 'verification_status'],
            'indexes' => ['official_data_sources_source_key_unique'],
        ],
        'dataset_acquisitions' => [
            'columns' => ['id', 'acquisition_uuid', 'source_key', 'status', 'file_checksum_sha256'],
        ],

        'datasets' => [
            'columns' => ['id', 'category', 'title', 'status', 'checksum', 'sector_id', 'target_id', 'task_type'],
        ],
        'dataset_versions' => [
            'columns' => ['id', 'dataset_id', 'version_number', 'checksum', 'status', 'sector_id', 'target_id'],
        ],
        'ml_models' => [
            'columns' => ['id', 'sector', 'target', 'status', 'sector_id', 'target_id'],
        ],
        'ml_model_versions' => [
            'columns' => ['id', 'ml_model_id', 'version', 'checksum', 'status', 'is_active', 'pipeline_version', 'algorithm', 'target_id'],
        ],
        'ml_publications' => [
            'columns' => ['id', 'publication_uuid', 'sector_slug', 'target_slug', 'publication_status', 'has_geojson'],
        ],
        'ml_publication_approvals' => [
            'columns' => ['id', 'publication_id', 'action', 'status'],
        ],
    ],
];
