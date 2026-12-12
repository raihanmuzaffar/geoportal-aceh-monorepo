<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SocialAssistanceRecipient extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'bantuan_sosial';

    protected $fillable = [
        'program_bantuan_id',
        'periode_penyaluran',
        'keluarga_id',
        'individu_id',
        'province_id',
        'regency_id',
        'district_id',
        'village_id',
        'tanggal_pengajuan',
        'tanggal_penetapan',
        'status_verifikasi',
        'verified_by',
        'verified_at',
        'dokumen_pendukung_ref',
        'catatan_terbatas_encrypted',
        'sumber_data',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'catatan_terbatas_encrypted',
        'dokumen_pendukung_ref',
    ];

    protected function casts(): array
    {
        return [
            'program_bantuan_id' => 'integer',
            'keluarga_id' => 'integer',
            'individu_id' => 'integer',
            'province_id' => 'integer',
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'tanggal_pengajuan' => 'date:Y-m-d',
            'tanggal_penetapan' => 'date:Y-m-d',
            'verified_at' => 'datetime',
            'catatan_terbatas_encrypted' => 'encrypted',
        ];
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(AssistanceProgram::class, 'program_bantuan_id');
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class, 'keluarga_id');
    }

    public function individual(): BelongsTo
    {
        return $this->belongsTo(Individual::class, 'individu_id');
    }

    public function disbursements(): HasMany
    {
        return $this->hasMany(AssistanceDisbursement::class, 'bantuan_sosial_id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(AssistanceStatusHistory::class, 'bantuan_sosial_id');
    }
}
