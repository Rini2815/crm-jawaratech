<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    protected $table = 'ms_unit';
    protected $primaryKey = 'id_unit';

    protected $fillable = [
        'id_konsumen', 'jenis_unit', 'jenis_unit_lainnya', 'merek',
        'tipe_model', 'interval_bulan', 'garansi_brand',
    ];

    protected static function booted()
    {
        // Terfilter lewat konsumen pemiliknya
        static::addGlobalScope(new CabangScope('konsumen'));
    }

    public function konsumen()
    {
        return $this->belongsTo(Konsumen::class, 'id_konsumen', 'id_konsumen');
    }

    // Nama jenis: kalau "Lainnya", pakai nama yang diketik manual
    public function getNamaJenisAttribute(): string
    {
        if ($this->jenis_unit === 'Lainnya' && !empty($this->jenis_unit_lainnya)) {
            return $this->jenis_unit_lainnya;
        }

        return (string) $this->jenis_unit;
    }

    // Kompatibilitas tampilan lama: tanggal masuk unit = tanggal data unit dibuat
    public function getTanggalMasukAttribute()
    {
        return $this->created_at ?? now();
    }

    // Kompatibilitas tampilan lama: "Aktif" jika garansi brand terisi, selain itu "Tidak Bergaransi"
    public function getStatusGaransiAttribute(): string
    {
        $brand = trim((string) $this->garansi_brand);

        return ($brand === '' || strcasecmp($brand, 'Tidak Bergaransi') === 0)
            ? 'Tidak Bergaransi'
            : 'Aktif';
    }
}