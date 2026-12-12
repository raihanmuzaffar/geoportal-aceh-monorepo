<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Family extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'keluarga';

    protected $fillable = [
        'kode_keluarga',
        'nomor_kk_encrypted',
        'nomor_kk_hmac',
        'kepala_keluarga_id',
        'alamat_domisili_encrypted',
        'province_id',
        'regency_id',
        'district_id',
        'village_id',
        'status_keluarga',
        'tanggal_pendataan',
        'sumber_data',
        'catatan_terbatas_encrypted',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'nomor_kk_encrypted',
        'nomor_kk_hmac',
        'alamat_domisili_encrypted',
        'catatan_terbatas_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'nomor_kk_encrypted' => 'encrypted',
            'alamat_domisili_encrypted' => 'encrypted',
            'catatan_terbatas_encrypted' => 'encrypted',
            'kepala_keluarga_id' => 'integer',
            'province_id' => 'integer',
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'tanggal_pendataan' => 'date:Y-m-d',
        ];
    }

    public function headOfFamily(): BelongsTo
    {
        return $this->belongsTo(Individual::class, 'kepala_keluarga_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(FamilyMember::class, 'keluarga_id');
    }

    public function activeMembers(): HasMany
    {
        return $this->hasMany(FamilyMember::class, 'keluarga_id')
            ->where('status_aktif', true)
            ->whereNull('ended_at');
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(HouseOccupancy::class, 'keluarga_id');
    }

    public function activeOccupancy(): HasOne
    {
        return $this->hasOne(HouseOccupancy::class, 'keluarga_id')
            ->where('status_hunian', 'aktif')
            ->whereNull('ended_at');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(FamilyAsset::class, 'keluarga_id');
    }

    public function assistanceRecipients(): HasMany
    {
        return $this->hasMany(SocialAssistanceRecipient::class, 'keluarga_id');
    }
}
