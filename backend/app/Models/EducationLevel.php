<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EducationLevel extends Model
{
    use HasFactory;

    protected $table = 'jenjang_pendidikan';

    protected $fillable = [
        'kode_jenjang',
        'nama_jenjang',
        'keterangan',
        'status_aktif',
        'urutan',
    ];

    protected function casts(): array
    {
        return [
            'status_aktif' => 'boolean',
            'urutan' => 'integer',
        ];
    }

    public function schools(): HasMany
    {
        return $this->hasMany(School::class, 'jenjang_id');
    }
}
