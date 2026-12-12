<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssistanceType extends Model
{
    use HasFactory;

    protected $table = 'jenis_bantuan';

    protected $fillable = [
        'kode_jenis',
        'nama_jenis',
        'kategori_bantuan',
        'deskripsi',
        'status_aktif',
    ];

    protected function casts(): array
    {
        return [
            'status_aktif' => 'boolean',
        ];
    }

    public function programs(): HasMany
    {
        return $this->hasMany(AssistanceProgram::class, 'jenis_bantuan_id');
    }
}
