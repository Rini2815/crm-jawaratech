<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Header servis (tr_servis). Unit yang diservis ada di tr_servis_unit (bisa banyak).
 * Accessor di bawah memetakan nama kolom lama (keluhan, status, dst.) ke unit pertama
 * supaya view lama tetap berfungsi.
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

    // ---------------- Relasi ----------------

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
        return $this->hasMany(ServisUnit::class, 'id_servis', 'id_servis')->orderBy('id_servis_unit');
    }

    // Data master unit (dipakai tampilan lama: $servis->unit->konsumen->nama)
    public function unit()
    {
        return $this->hasOneThrough(Unit::class, ServisUnit::class, 'id_servis', 'id_unit', 'id_servis', 'id_unit');
    }

    // Semua rincian biaya dari seluruh unit
    public function details()
    {
        return $this->hasManyThrough(ServisDetail::class, ServisUnit::class, 'id_servis', 'id_servis_unit', 'id_servis', 'id_servis_unit');
    }

    // ---------------- Kompatibilitas kolom lama ----------------

    protected function unitPertama(): ?ServisUnit
    {
        return $this->units->first();
    }

    public function getIdUnitAttribute()
    {
        return $this->unitPertama()?->id_unit;
    }

    public function getKeluhanAttribute()
    {
        return $this->unitPertama()?->keluhan;
    }

    public function getKelengkapanAttribute()
    {
        return $this->unitPertama()?->kelengkapan;
    }

    public function getTanggalEstimasiSelesaiAttribute()
    {
        return $this->unitPertama()?->tanggal_estimasi_selesai;
    }

    public function getMasaGaransiHariAttribute(): int
    {
        return (int) ($this->unitPertama()?->masa_garansi_hari ?? 0);
    }

    public function getGaransiBerakhirAttribute()
    {
        return $this->unitPertama()?->garansi_berakhir;
    }

    // Status tiket: 'Selesai' hanya jika semua unit Selesai, selain itu 'Pending'
    public function getStatusAttribute(): string
    {
        $units = $this->units;

        if ($units->isEmpty()) {
            return 'Pending';
        }

        return $units->every(fn ($u) => $u->status === 'Selesai') ? 'Selesai' : 'Pending';
    }

    // Tanggal closing diambil dari riwayat status "Selesai" terakhir
    public function getTanggalClosingAttribute()
    {
        if ($this->status !== 'Selesai') {
            return null;
        }

        $tgl = DB::table('tr_riwayat_status')
            ->join('tr_servis_unit', 'tr_riwayat_status.id_servis_unit', '=', 'tr_servis_unit.id_servis_unit')
            ->where('tr_servis_unit.id_servis', $this->id_servis)
            ->where('tr_riwayat_status.status_baru', 'Selesai')
            ->max('tr_riwayat_status.created_at');

        return $tgl ? Carbon::parse($tgl) : $this->updated_at;
    }

    public function getBiayaJasaAttribute(): int
    {
        return (int) $this->details->where('jenis', 'Jasa')->sum('subtotal');
    }

    public function getBiayaSparepartAttribute(): int
    {
        return (int) $this->details->where('jenis', 'Sparepart')->sum('subtotal');
    }

    public function getBiayaTransportAttribute(): int
    {
        return (int) $this->details->where('jenis', 'Transport')->sum('subtotal');
    }

    // ---------------- Label ----------------

    // Contoh hasil: "AC Daikin (Inverter 1 PK), Kulkas Sharp"
    public function getLabelUnitAttribute(): string
    {
        return $this->units->map(fn ($u) => $u->label_unit)->filter()->implode(', ') ?: '-';
    }

    // Contoh hasil: "30 Hari" atau "Tanpa Garansi"
    public function getLabelGaransiAttribute(): string
    {
        return $this->masa_garansi_hari > 0 ? $this->masa_garansi_hari . ' Hari' : 'Tanpa Garansi';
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