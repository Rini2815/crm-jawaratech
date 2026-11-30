<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Rincian biaya per unit: Jasa, Sparepart, atau Transport.
 * Hanya baris di tabel inilah yang tercetak di invoice (keluhan tidak ikut).
 */
class ServisDetail extends Model
{
    protected $table = 'tr_servis_detail';
    protected $primaryKey = 'id_detail';

    protected $fillable = [
        'id_servis_unit', 'jenis', 'uraian', 'qty', 'harga_satuan', 'subtotal',
    ];

    public function servisUnit()
    {
        return $this->belongsTo(ServisUnit::class, 'id_servis_unit', 'id_servis_unit');
    }
}