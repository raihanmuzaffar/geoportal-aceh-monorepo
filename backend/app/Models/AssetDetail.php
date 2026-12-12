<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetDetail extends Model
{
    use HasFactory;

    protected $table = 'detail_aset';

    protected $fillable = [
        'aset_keluarga_id',
        'jenis_perubahan',
        'spesifikasi_ringkas',
        'jumlah_sebelumnya',
        'jumlah_sesudah',
        'nilai_sebelumnya',
        'nilai_sesudah',
        'tanggal_pencatatan',
        'sumber_data',
        'keterangan_terbatas_encrypted',
        'recorded_by',
    ];

    protected $hidden = [
        'keterangan_terbatas_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'aset_keluarga_id' => 'integer',
            'jumlah_sebelumnya' => 'float',
            'jumlah_sesudah' => 'float',
            'nilai_sebelumnya' => 'float',
            'nilai_sesudah' => 'float',
            'tanggal_pencatatan' => 'date:Y-m-d',
            'keterangan_terbatas_encrypted' => 'encrypted',
        ];
    }

    public function familyAsset(): BelongsTo
    {
        return $this->belongsTo(FamilyAsset::class, 'aset_keluarga_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
