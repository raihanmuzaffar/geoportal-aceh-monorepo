<?php

namespace Tests\Feature;

use App\Models\DatasetVersion;
use App\Services\DatasetValidationService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DatasetHeaderNormalizationTest extends TestCase
{
    public function test_official_portal_bps_headers_map_to_canonical_columns(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('datasets/penduduk.csv', implode("\n", [
            'bps_kode_provinsi,bps_nama_provinsi,bps_kode_kabupaten,bps_nama_kabupaten,tahun,jumlah_penduduk',
            '11,Aceh,1101,Kabupaten Simeulue,2024,8111',
        ]));

        $version = new DatasetVersion([
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/penduduk.csv',
        ]);

        $parsed = app(DatasetValidationService::class)->readRows($version);

        $this->assertContains('kode_wilayah', $parsed['headers']);
        $this->assertContains('nama_wilayah', $parsed['headers']);
        $this->assertNotContains('bps_kode_kabupaten', $parsed['headers']);
        $this->assertSame('1101', $parsed['rows'][0]['kode_wilayah']);
        $this->assertSame('Kabupaten Simeulue', $parsed['rows'][0]['nama_wilayah']);
    }

    public function test_existing_canonical_headers_are_not_overwritten_by_aliases(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('datasets/penduduk.csv', implode("\n", [
            'kode_wilayah,nama_wilayah,bps_kode_kabupaten,jumlah_penduduk',
            '11.01,Kabupaten Aceh Selatan,1101,1000',
        ]));

        $version = new DatasetVersion([
            'format' => 'csv',
            'disk' => 'local',
            'stored_path' => 'datasets/penduduk.csv',
        ]);

        $parsed = app(DatasetValidationService::class)->readRows($version);

        $this->assertSame('11.01', $parsed['rows'][0]['kode_wilayah']);
        $this->assertSame('1101', $parsed['rows'][0]['bps_kode_kabupaten']);
    }
}
