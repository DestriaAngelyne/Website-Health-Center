<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResepObat extends Model
{
    protected $table = 'resep_obat';

    protected $fillable = [
        'antrian_id', 'obat_id', 'nama_obat', 'dosis',
        'jumlah', 'aturan_pakai', 'keterangan',
    ];

    protected $casts = [
        'jumlah' => 'integer',
    ];

    public function antrian(): BelongsTo
    {
        return $this->belongsTo(Antrian::class, 'antrian_id');
    }

    public function obat(): BelongsTo
    {
        return $this->belongsTo(Obat::class, 'obat_id');
    }
}