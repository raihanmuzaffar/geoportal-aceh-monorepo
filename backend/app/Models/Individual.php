<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Individual extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'individu';

    protected $fillable = [
        'kode_individu',
        'nik_encrypted',
        'nik_hmac',
        'nik_last4',
        'nama_lengkap',
        'jenis_kelamin',
        'tempat_lahir_encrypted',
        'tanggal_lahir_encrypted',
        'tahun_lahir',
        'status_perkawinan',
        'pekerjaan',
        'jenjang_pendidikan_id',
        'pendidikan_terakhir',
        'status_aktif',
        'province_id',
        'regency_id',
        'district_id',
        'village_id',
        'alamat_ktp_encrypted',
        'tanggal_pendataan',
        'sumber_data',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'nik_encrypted',
        'nik_hmac',
        'nik_last4',
        'nama_lengkap',
        'tempat_lahir_encrypted',
        'tanggal_lahir_encrypted',
        'alamat_ktp_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'nik_encrypted' => 'encrypted',
            'nama_lengkap' => 'encrypted',
            'tempat_lahir_encrypted' => 'encrypted',
            'tanggal_lahir_encrypted' => 'encrypted',
            'alamat_ktp_encrypted' => 'encrypted',
            'tahun_lahir' => 'integer',
            'jenjang_pendidikan_id' => 'integer',
            'status_aktif' => 'boolean',
            'province_id' => 'integer',
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'tanggal_pendataan' => 'date:Y-m-d',
        ];
    }

    public function educationLevel(): BelongsTo
    {
        return $this->belongsTo(EducationLevel::class, 'jenjang_pendidikan_id');
    }

    public function familyMemberships(): HasMany
    {
        return $this->hasMany(FamilyMember::class, 'individu_id');
    }

    public function activeFamilyMembership(): HasOne
    {
        return $this->hasOne(FamilyMember::class, 'individu_id')
            ->where('status_aktif', true)
            ->whereNull('ended_at');
    }

    public function headedFamilies(): HasMany
    {
        return $this->hasMany(Family::class, 'kepala_keluarga_id');
    }

    public function assistanceRecipients(): HasMany
    {
        return $this->hasMany(SocialAssistanceRecipient::class, 'individu_id');
    }
}
