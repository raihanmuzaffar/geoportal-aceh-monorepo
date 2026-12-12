<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssistanceDisbursement extends Model
{
    use HasFactory;

    protected $table = 'penyaluran_bantuan';

    protected $fillable = [
        'bantuan_sosial_id',
        'kode_penyaluran',
        'tanggal_penyaluran',
        'tahap_ke',
        'status_penyaluran',
        'nominal_bantuan',
        'bentuk_bantuan',
        'catatan_penyaluran_encrypted',
        'dokumen_penyaluran_ref',
        'petugas_id',
        'sumber_data',
    ];

    protected $hidden = [
        'catatan_penyaluran_encrypted',
        'dokumen_penyaluran_ref',
    ];

    protected function casts(): array
    {
        return [
            'bantuan_sosial_id' => 'integer',
            'tanggal_penyaluran' => 'date:Y-m-d',
            'tahap_ke' => 'integer',
            'nominal_bantuan' => 'float',
            'catatan_penyaluran_encrypted' => 'encrypted',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(SocialAssistanceRecipient::class, 'bantuan_sosial_id');
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'petugas_id');
    }
}
