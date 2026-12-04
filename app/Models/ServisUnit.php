<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use Illuminate\Database\Eloquent\Model;

/**
 * Satu baris = satu unit dalam sebuah servis.
 * Keluhan, status, perkiraan selesai, dan garansi servis ada di sini.
 */
class ServisUnit extends Model
{
    protected $table = 'tr_servis_unit';
    protected $primaryKey = 'id_servis_unit';

    protected $fillable = [
        'id_servis', 'id_unit', 'keluhan', 'kelengkapan', 'status',
        'tanggal_estimasi_selesai', 'masa_garansi_hari', 'garansi_berakhir',
    ];

    protected $casts = [
        'tanggal_estimasi_selesai' => 'date',
        'garansi_berakhir'         => 'date',
    ];

    protected static function booted()
    {
        // Terfilter lewat tiket servis induknya
        static::addGlobalScope(new CabangScope('servis'));
    }

    public function servis()
    {
        return $this->belongsTo(Servis::class, 'id_servis', 'id_servis');
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'id_unit', 'id_unit');
    }

    public function details()
    {
        return $this->hasMany(ServisDetail::class, 'id_servis_unit', 'id_servis_unit');
    }

    // Contoh hasil: "AC Daikin (Inverter 1 PK)"
    public function getLabelUnitAttribute(): string
    {
        $u = $this->unit;
        if (!$u) {
            return '-';
        }

        $jenis = ($u->jenis_unit === 'Lainnya' && !empty($u->jenis_unit_lainnya))
            ? $u->jenis_unit_lainnya
            : $u->jenis_unit;

        return trim($jenis . ' ' . $u->merek . ($u->tipe_model ? ' (' . $u->tipe_model . ')' : ''));
    }

    // Contoh hasil: "30 Hari" atau "Tanpa Garansi"
    public function getLabelGaransiAttribute(): string
    {
        return $this->masa_garansi_hari > 0 ? $this->masa_garansi_hari . ' Hari' : 'Tanpa Garansi';
    }
}