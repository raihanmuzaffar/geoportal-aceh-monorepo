<?php

namespace App\Models\Concerns;

use App\Models\District;
use App\Models\Regency;
use App\Models\Village;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Shared master region relationships and lightweight non-geometry eager-loading scope for sector models.
 */
trait BelongsToMasterRegion
{
    public function regencyRegion(): BelongsTo
    {
        return $this->belongsTo(Regency::class, 'regency_id');
    }

    public function districtRegion(): BelongsTo
    {
        return $this->belongsTo(District::class, 'district_id');
    }

    public function villageRegion(): BelongsTo
    {
        return $this->belongsTo(Village::class, 'village_id');
    }

    public function scopeWithMasterRegions(Builder $query): Builder
    {
        return $query->with([
            'regencyRegion:id,province_id,kode_kabupaten_kota,kode_kemendagri,nama_kabupaten_kota,tipe_wilayah',
            'regencyRegion.province:id,kode_provinsi,nama_provinsi',
            'districtRegion:id,regency_id,kode_kecamatan,kode_bps,nama_kecamatan,latitude,longitude',
            'villageRegion:id,district_id,kode_kelurahan_desa,nama_kelurahan_desa,tipe',
        ]);
    }

    /**
     * Format clean hierarchical region metadata without geometry payloads or PII.
     *
     * @return array<string, mixed>|null
     */
    public function toRegionMetadata(): ?array
    {
        $regency = $this->regency_id ? $this->regencyRegion : null;
        $district = $this->district_id ? $this->districtRegion : null;
        $village = $this->village_id ? $this->villageRegion : null;

        if (! $regency && ! $district && ! $village) {
            return null;
        }

        $province = $regency?->province;

        return [
            'province' => $province ? [
                'id' => $province->id,
                'kode_provinsi' => $province->kode_provinsi,
                'nama_provinsi' => $province->nama_provinsi,
            ] : null,
            'regency' => $regency ? [
                'id' => $regency->id,
                'kode_kabupaten_kota' => $regency->kode_kabupaten_kota,
                'kode_kemendagri' => $regency->kode_kemendagri,
                'nama_kabupaten_kota' => $regency->nama_kabupaten_kota,
                'tipe_wilayah' => $regency->tipe_wilayah,
            ] : null,
            'district' => $district ? [
                'id' => $district->id,
                'kode_kecamatan' => $district->kode_kecamatan,
                'kode_bps' => $district->kode_bps,
                'nama_kecamatan' => $district->nama_kecamatan,
            ] : null,
            'village' => $village ? [
                'id' => $village->id,
                'kode_kelurahan_desa' => $village->kode_kelurahan_desa,
                'nama_kelurahan_desa' => $village->nama_kelurahan_desa,
                'tipe' => $village->tipe,
            ] : null,
        ];
    }
}
