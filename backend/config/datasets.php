<?php

return [
    'max_upload_bytes' => (int) env('DATASET_MAX_UPLOAD_BYTES', 20 * 1024 * 1024),

    'allowed_extensions' => [
        'csv',
        'json',
        'geojson',
    ],

    'allowed_mime_types' => [
        'text/csv',
        'text/plain',
        'application/csv',
        'application/vnd.ms-excel',
        'application/json',
        'application/geo+json',
        'application/octet-stream',
    ],

    'schemas' => [
        'kependudukan' => [
            'required_columns' => [
                'kode_wilayah',
                'nama_wilayah',
                'jumlah_penduduk',
                'kepadatan_penduduk_per_km2',
                'laju_pertumbuhan_penduduk_persen',
            ],
            'numeric_columns' => [
                'jumlah_penduduk',
                'kepadatan_penduduk_per_km2',
                'laju_pertumbuhan_penduduk_persen',
            ],
            'positive_columns' => [
                'jumlah_penduduk',
                'kepadatan_penduduk_per_km2',
            ],
            'region_column' => 'kode_wilayah',
        ],
        'pendidikan' => [
            'required_columns' => [
                'kode_wilayah',
                'nama_wilayah',
                'jumlah_murid_sd',
                'jumlah_murid_smp',
                'jumlah_murid_sma',
            ],
            'numeric_columns' => [
                'jumlah_murid_sd',
                'jumlah_murid_smp',
                'jumlah_murid_sma',
            ],
            'positive_columns' => [
                'jumlah_murid_sd',
                'jumlah_murid_smp',
                'jumlah_murid_sma',
            ],
            'region_column' => 'kode_wilayah',
        ],
        'kesehatan' => [
            'required_columns' => [
                'nama_faskes',
                'jenis',
                'wilayah',
                'alamat',
                'kapasitas_bed',
                'jumlah_dokter',
                'status',
                'kontak',
            ],
            'numeric_columns' => [
                'kapasitas_bed',
                'jumlah_dokter',
            ],
            'positive_columns' => [
                'kapasitas_bed',
                'jumlah_dokter',
            ],
        ],
        'pertanian' => [
            'required_columns' => [
                'komoditas',
                'jenis_lahan',
                'wilayah',
                'luas_ha',
                'produksi_ton',
                'produktivitas',
                'musim_tanam',
            ],
            'numeric_columns' => [
                'luas_ha',
                'produksi_ton',
                'produktivitas',
            ],
            'positive_columns' => [
                'luas_ha',
                'produksi_ton',
            ],
        ],
        'kebencanaan' => [
            'required_columns' => [
                'jenis_bencana',
                'wilayah',
                'lokasi_detail',
                'tanggal_kejadian',
                'tingkat_dampak',
                'warga_terdampak',
                'status_penanganan',
            ],
            'numeric_columns' => [
                'warga_terdampak',
            ],
            'positive_columns' => [
                'warga_terdampak',
            ],
        ],
    ],

    'aceh_region_codes' => [
        '1101',
        '1102',
        '1103',
        '1104',
        '1105',
        '1106',
        '1107',
        '1108',
        '1109',
        '1110',
        '1111',
        '1112',
        '1113',
        '1114',
        '1115',
        '1116',
        '1117',
        '1118',
        '1171',
        '1172',
        '1173',
        '1174',
        '1175',
    ],
];
