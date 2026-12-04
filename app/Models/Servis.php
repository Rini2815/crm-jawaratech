<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use Illuminate\Database\Eloquent\Model;

/**
 * Header servis: satu baris per transaksi (konsumen + tanggal + pembayaran).
 * Unit yang diservis ada di tabel tr_servis_unit (bisa banyak).
 */
class Servis extends Model
{
    protected $table = 'tr_servis';
    protected $primaryKey = 'id_servis';

    protected $fillable = [
        'id_cabang', 'id_konsumen', 'id_teknisi', 'no_tiket', 'no_invoice',
        'tanggal_masuk', 'diskon', 'total_bayar', 'status_pembayaran',
        'metode_pembayaran', 'cabang_lainnya', 'jumlah_dp', 'tanggal_dp',
        'jumlah_pelunasan', 'tanggal_pelunasan', 'catatan',
    ];

    protected $casts = [
        'tanggal_masuk'     => 'date',
        'tanggal_dp'        => 'date',
        'tanggal_pelunasan' => 'date',
    ];

    protected static function booted()
    {
        static::addGlobalScope(new CabangScope);

        // Akun admin cabang: tiket selalu atas nama cabang akunnya
        static::creating(function ($model) {
            $user = auth()->user();
            if ($user && $user->id_cabang !== null) {
                $model->id_cabang = $user->id_cabang;
            }
        });
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'id_cabang', 'id_cabang');
    }

    public function konsumen()
    {
        return $this->belongsTo(Konsumen::class, 'id_konsumen', 'id_konsumen');
    }

    public function teknisi()
    {
        return $this->belongsTo(Teknisi::class, 'id_teknisi', 'id_teknisi');
    }

    // Semua unit dalam satu servis
    public function units()
    {
        return $this->hasMany(ServisUnit::class, 'id_servis', 'id_servis');
    }

    // Contoh hasil: "AC Daikin (Inverter 1 PK), Kulkas Sharp"
    public function getLabelUnitAttribute(): string
    {
        return $this->units->map(fn ($u) => $u->label_unit)->filter()->implode(', ') ?: '-';
    }

    // Nama cabang: kalau "Lainnya", pakai nama yang diketik manual
    public function getLabelCabangAttribute(): string
    {
        $nama = $this->cabang?->nama_cabang;

        if ($nama === 'Lainnya' && $this->cabang_lainnya) {
            return $this->cabang_lainnya;
        }

        return $nama ?? '-';
    }

    // Sisa yang masih harus dibayar konsumen
    public function getSisaBayarAttribute(): int
    {
        if ($this->status_pembayaran === 'Lunas') {
            return 0;
        }

        return max(0, (int) $this->total_bayar - (int) $this->jumlah_dp);
    }
}