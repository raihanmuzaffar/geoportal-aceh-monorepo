<?php

namespace Database\Seeders;

use App\Services\RegionImportService;
use Illuminate\Database\Seeder;

/**
 * Seeds ONLY verified BPS Provinsi Aceh (kode 11) and 23 Kabupaten/Kota (1101-1175).
 * Districts, villages, and administrative boundary geometries remain null/empty until official
 * BPS/Kemendagri/BIG source files are imported via regions:import or POST /api/v1/regions/import.
 */
class BpsAcehRegionSeeder extends Seeder
{
    private const SOURCE = 'BPS Provinsi Aceh (produksi-padi-1.csv & bps-kependudukan-2024.csv)';

    private const SOURCE_YEAR = 2024;

    public function run(RegionImportService $importService): void
    {
        $importService->importRows(
            'provinces',
            [
                [
                    'kode_provinsi' => '11',
                    'nama_provinsi' => 'Aceh',
                ],
            ],
            self::SOURCE,
            self::SOURCE_YEAR,
        );

        $regencies = [
            ['kode_kabupaten_kota' => '1101', 'kode_kemendagri' => '11.09', 'nama_kabupaten_kota' => 'Kabupaten Simeulue', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1102', 'kode_kemendagri' => '11.10', 'nama_kabupaten_kota' => 'Kabupaten Aceh Singkil', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1103', 'kode_kemendagri' => '11.01', 'nama_kabupaten_kota' => 'Kabupaten Aceh Selatan', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1104', 'kode_kemendagri' => '11.02', 'nama_kabupaten_kota' => 'Kabupaten Aceh Tenggara', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1105', 'kode_kemendagri' => '11.03', 'nama_kabupaten_kota' => 'Kabupaten Aceh Timur', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1106', 'kode_kemendagri' => '11.04', 'nama_kabupaten_kota' => 'Kabupaten Aceh Tengah', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1107', 'kode_kemendagri' => '11.05', 'nama_kabupaten_kota' => 'Kabupaten Aceh Barat', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1108', 'kode_kemendagri' => '11.06', 'nama_kabupaten_kota' => 'Kabupaten Aceh Besar', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1109', 'kode_kemendagri' => '11.07', 'nama_kabupaten_kota' => 'Kabupaten Pidie', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1110', 'kode_kemendagri' => '11.11', 'nama_kabupaten_kota' => 'Kabupaten Bireuen', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1111', 'kode_kemendagri' => '11.08', 'nama_kabupaten_kota' => 'Kabupaten Aceh Utara', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1112', 'kode_kemendagri' => '11.12', 'nama_kabupaten_kota' => 'Kabupaten Aceh Barat Daya', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1113', 'kode_kemendagri' => '11.13', 'nama_kabupaten_kota' => 'Kabupaten Gayo Lues', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1114', 'kode_kemendagri' => '11.16', 'nama_kabupaten_kota' => 'Kabupaten Aceh Tamiang', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1115', 'kode_kemendagri' => '11.15', 'nama_kabupaten_kota' => 'Kabupaten Nagan Raya', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1116', 'kode_kemendagri' => '11.14', 'nama_kabupaten_kota' => 'Kabupaten Aceh Jaya', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1117', 'kode_kemendagri' => '11.17', 'nama_kabupaten_kota' => 'Kabupaten Bener Meriah', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1118', 'kode_kemendagri' => '11.18', 'nama_kabupaten_kota' => 'Kabupaten Pidie Jaya', 'tipe_wilayah' => 'Kabupaten'],
            ['kode_kabupaten_kota' => '1171', 'kode_kemendagri' => '11.71', 'nama_kabupaten_kota' => 'Kota Banda Aceh', 'tipe_wilayah' => 'Kota'],
            ['kode_kabupaten_kota' => '1172', 'kode_kemendagri' => '11.72', 'nama_kabupaten_kota' => 'Kota Sabang', 'tipe_wilayah' => 'Kota'],
            ['kode_kabupaten_kota' => '1173', 'kode_kemendagri' => '11.74', 'nama_kabupaten_kota' => 'Kota Langsa', 'tipe_wilayah' => 'Kota'],
            ['kode_kabupaten_kota' => '1174', 'kode_kemendagri' => '11.73', 'nama_kabupaten_kota' => 'Kota Lhokseumawe', 'tipe_wilayah' => 'Kota'],
            ['kode_kabupaten_kota' => '1175', 'kode_kemendagri' => '11.75', 'nama_kabupaten_kota' => 'Kota Subulussalam', 'tipe_wilayah' => 'Kota'],
        ];

        $rows = array_map(
            fn (array $item) => array_merge($item, ['kode_provinsi' => '11']),
            $regencies,
        );

        $importService->importRows('regencies', $rows, self::SOURCE, self::SOURCE_YEAR);
    }
}
