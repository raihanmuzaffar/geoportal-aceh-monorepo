<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class FamilyAsset extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'aset_keluarga';

    protected $fillable = [
        'keluarga_id',
        'kode_aset',
        'nama_aset',
        'kategori',
        'jumlah',
        'nilai_estimasi',
        'status_kepemilikan',
        'tanggal_pendataan',
        'sumber_data',
        'keterangan_terbatas_encrypted',
        'status_aktif',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'keterangan_terbatas_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'keluarga_id' => 'integer',
            'jumlah' => 'float',
            'nilai_estimasi' => 'float',
            'tanggal_pendataan' => 'date:Y-m-d',
            'keterangan_terbatas_encrypted' => 'encrypted',
            'status_aktif' => 'boolean',
        ];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class, 'keluarga_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(AssetDetail::class, 'aset_keluarga_id');
    }
}
