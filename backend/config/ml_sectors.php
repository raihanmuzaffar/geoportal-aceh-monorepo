<?php

return [
    'kependudukan' => [
        'name' => 'Kependudukan',
        'description' => 'Analisis clustering indikator kependudukan kabupaten/kota Aceh.',
        'status' => 'ready',
        'targets' => [
            'population_cluster' => [
                'name' => 'Cluster kependudukan',
                'task_type' => 'clustering',
                'target_type' => 'cluster_id',
                'unit' => 'cluster',
                'period_scope' => 'Tahunan',
                'region_scope' => 'Kabupaten/kota Aceh',
                'data_requirements' => [
                    'kode_wilayah',
                    'nama_wilayah',
                    'jumlah_penduduk',
                    'kepadatan_penduduk_per_km2',
                    'laju_pertumbuhan_penduduk_persen',
                ],
                'algorithms' => ['K-Means'],
                'metrics' => [
                    'silhouette_score',
                    'davies_bouldin_index',
                    'calinski_harabasz_score',
                ],
                'limitations' => [
                    'Cluster adalah label algoritmik, bukan peringkat atau kategori kesejahteraan.',
                ],
                'status' => 'ready',
            ],
        ],
    ],
    'pendidikan' => [
        'name' => 'Pendidikan',
        'description' => 'Analisis distribusi murid dan sekolah pada tingkat kabupaten/kota Aceh.',
        'status' => 'ready',
        'targets' => [
            'student_distribution_cluster' => [
                'name' => 'Cluster distribusi murid SD, SMP, dan SMA',
                'task_type' => 'clustering',
                'target_type' => 'cluster_id',
                'unit' => 'cluster',
                'period_scope' => '2024 semester ganjil',
                'region_scope' => 'Kabupaten/kota Aceh',
                'data_requirements' => [
                    'kemendagri_kode_kabupaten_kota',
                    'kemendagri_nama_kabupaten_kota',
                    'jumlah_murid_sd',
                    'jumlah_murid_smp',
                    'jumlah_murid_sma',
                ],
                'algorithms' => ['K-Means'],
                'metrics' => [
                    'silhouette_score',
                    'davies_bouldin_index',
                    'calinski_harabasz_score',
                ],
                'limitations' => [
                    'Cluster menunjukkan pola distribusi jumlah murid, bukan prediksi kualitas atau prestasi pendidikan.',
                ],
                'status' => 'ready',
            ],
        ],
    ],
    'kesehatan' => [
        'name' => 'Kesehatan',
        'description' => 'Analisis fasilitas dan tenaga kesehatan berbasis data agregat.',
        'status' => 'not_ready',
        'targets' => [
            'health_facility_distribution' => [
                'name' => 'Distribusi rumah sakit',
                'task_type' => 'descriptive',
                'target_type' => 'count',
                'unit' => 'unit',
                'period_scope' => '2022-2023 tersedia',
                'region_scope' => 'Kabupaten/kota Aceh',
                'data_requirements' => [
                    'kode_wilayah',
                    'tahun',
                    'rumah_sakit_umum',
                ],
                'algorithms' => [],
                'metrics' => [],
                'limitations' => [
                    'Belum ada model terlatih dan tidak digunakan untuk prediksi klinis.',
                ],
                'status' => 'not_ready',
            ],
        ],
    ],
    'pertanian' => [
        'name' => 'Pertanian',
        'description' => 'Analisis produksi padi berdasarkan wilayah dan periode.',
        'status' => 'not_ready',
        'targets' => [
            'rice_production' => [
                'name' => 'Produksi padi',
                'task_type' => 'forecast',
                'target_type' => 'numeric',
                'unit' => 'ton',
                'period_scope' => 'Tahunan',
                'region_scope' => 'Kabupaten/kota Aceh',
                'data_requirements' => [
                    'kode_wilayah',
                    'tahun',
                    'produksi_padi',
                ],
                'algorithms' => [],
                'metrics' => ['mae', 'rmse', 'mape'],
                'limitations' => [
                    'Belum ada model terlatih. Rekap alternatif mengandung nilai kosong.',
                ],
                'status' => 'not_ready',
            ],
        ],
    ],
    'kebencanaan' => [
        'name' => 'Kebencanaan',
        'description' => 'Analisis historis dan kerentanan kebencanaan.',
        'status' => 'not_ready',
        'targets' => [
            'disaster_history' => [
                'name' => 'Historis kejadian bencana',
                'task_type' => 'descriptive',
                'target_type' => 'event',
                'unit' => 'kejadian',
                'period_scope' => 'Belum ditentukan',
                'region_scope' => 'Kabupaten/kota Aceh',
                'data_requirements' => [
                    'jenis_bencana',
                    'lokasi',
                    'tanggal',
                    'dampak',
                ],
                'algorithms' => [],
                'metrics' => [],
                'limitations' => [
                    'Belum ada dataset ML terverifikasi. Tidak boleh disajikan sebagai peringatan dini.',
                ],
                'status' => 'not_ready',
            ],
        ],
    ],
];
