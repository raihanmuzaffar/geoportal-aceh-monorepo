<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMasterRegion;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Agency extends Model
{
    use BelongsToMasterRegion;
    use HasFactory;

    protected $table = 'instansi_kantor';

    protected $fillable = [
        'kode_kantor',
        'nama_kantor',
        'domain_sistem',
        'alamat_kantor',
        'regency_id',
        'district_id',
        'village_id',
        'status_aktif',
    ];

    protected function casts(): array
    {
        return [
            'regency_id' => 'integer',
            'district_id' => 'integer',
            'village_id' => 'integer',
            'status_aktif' => 'boolean',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(AgencyMember::class, 'id_kantor');
    }
}
