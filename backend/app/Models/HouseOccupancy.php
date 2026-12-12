<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HouseOccupancy extends Model
{
    use HasFactory;

    protected $table = 'hunian_keluarga';

    protected $fillable = [
        'keluarga_id',
        'rumah_id',
        'status_hunian',
        'started_at',
        'ended_at',
        'catatan_kepindahan',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'keluarga_id' => 'integer',
            'rumah_id' => 'integer',
            'started_at' => 'date:Y-m-d',
            'ended_at' => 'date:Y-m-d',
        ];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class, 'keluarga_id');
    }

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class, 'rumah_id');
    }
}
