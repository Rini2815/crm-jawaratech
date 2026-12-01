<?php

namespace App\Http\Controllers;

use App\Models\Cabang;
use App\Models\Konsumen;
use App\Models\Servis;
use App\Models\ServisUnit;
use App\Models\Teknisi;
use App\Models\Unit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Registrasi + Closing dalam satu form (sesuai sketsa klien).
 * - tr_servis        : header (pelanggan, tanggal, diskon, grand total, pembayaran)
 * - tr_servis_unit   : satu baris per unit (keluhan, status, garansi, perkiraan selesai)
 * - tr_servis_detail : baris Jasa / Sparepart / Transport per unit
 */
class RegistrasiController extends Controller
{
    private const JENIS_UNIT   = ['AC', 'Dispenser', 'Water Heater', 'Mesin Cuci', 'Lainnya'];
    private const KELENGKAPAN  = ['Unit Utama', 'Remote AC/TV', 'Kabel Power', 'Adaptor'];
    private const GARANSI      = [0, 7, 14, 30, 60];
    private const METODE       = ['Tunai', 'QRIS/Transfer'];
    private const STATUS_BAYAR = ['Belum Lunas', 'DP', 'Lunas'];
    private const BATAS_RUPIAH = 2000000000;

    public function index(Request $request)
    {
        $query = Servis::with(['units.unit', 'units.details', 'konsumen', 'teknisi', 'cabang'])
            ->orderByDesc('id_servis');

        if ($request->filled('status')) {
            $status = $request->status === 'Selesai' ? 'Selesai' : 'Pending';
            $query->whereHas('units', fn ($q) => $q->where('status', $status));
        }

        // Filter periode berdasarkan tanggal masuk (hari ini, minggu ini, bulan ini, tahun ini)
        if ($request->filled('periode')) {
            $sekarang = now();

            switch ($request->periode) {
                case 'hari_ini':
                    $query->whereDate('tanggal_masuk', $sekarang->toDateString());
                    break;
                case 'minggu_ini':
                    $query->whereBetween('tanggal_masuk', [
                        $sekarang->copy()->startOfWeek()->toDateString(),
                        $sekarang->copy()->endOfWeek()->toDateString(),
                    ]);
                    break;
                case 'bulan_ini':
                    $query->whereYear('tanggal_masuk', $sekarang->year)
                          ->whereMonth('tanggal_masuk', $sekarang->month);
                    break;
                case 'tahun_ini':
                    $query->whereYear('tanggal_masuk', $sekarang->year);
                    break;
            }
        }

        if ($request->filled('search')) {
            $kata = trim($request->search);
            $query->where(function ($q) use ($kata) {
                $q->where('no_tiket', 'like', "%{$kata}%")
                  ->orWhere('no_invoice', 'like', "%{$kata}%")
                  ->orWhereHas('teknisi', fn ($t) => $t->where('nama_teknisi', 'like', "%{$kata}%"))
                  ->orWhereHas('konsumen', fn ($k) => $k->where('nama', 'like', "%{$kata}%")
                        ->orWhere('no_whatsapp', 'like', "%{$kata}%"))
                  ->orWhereHas('units', fn ($u) => $u->where('keluhan', 'like', "%{$kata}%"))
                  ->orWhereHas('units.unit', function ($u) use ($kata) {
                      $u->where('merek', 'like', "%{$kata}%")
                        ->orWhere('jenis_unit', 'like', "%{$kata}%")
                        ->orWhere('jenis_unit_lainnya', 'like', "%{$kata}%")
                        ->orWhere('tipe_model', 'like', "%{$kata}%");
                  });
            });
        }

        $tiket = $query->get();

        // Kartu statistik: dihitung dari seluruh data (tidak terpengaruh filter)
        $tiketAktif   = Servis::whereHas('units', fn ($q) => $q->where('status', 'Pending'))->count();
        $tiketProses  = ServisUnit::where('status', 'Pending')->count();   // unit Pending
        $tiketSelesai = ServisUnit::where('status', 'Selesai')->count();   // unit Selesai

        return view('registrasi.index', [
            'tiket'          => $tiket,
            'tiketAktif'     => $tiketAktif,
            'tiketProses'    => $tiketProses,
            'tiketSelesai'   => $tiketSelesai,
            'konsumen'       => Konsumen::with('unit')->orderBy('nama')->get(),
            'teknisi'        => Teknisi::orderBy('nama_teknisi')->pluck('nama_teknisi'),
            'cabang'         => Cabang::orderBy('id_cabang')->get(),
            'unitSibuk'      => ServisUnit::where('status', 'Pending')->pluck('id_unit')->all(),
            'jenisUnit'      => self::JENIS_UNIT,
            'kelengkapanList'=> self::KELENGKAPAN,
            'garansiList'    => self::GARANSI,
            'noTiketBerikut' => $this->buatNoTiket(),
        ]);
    }

    public function store(Request $request)
    {
        try {
            $data = $this->validasi($request, null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()->with('_modal', 'tambah');
        }

        $servis = DB::transaction(function () use ($data) {
            $servis = Servis::create([
                'id_cabang'         => $data['cabang']->id_cabang,
                'id_konsumen'       => $data['konsumen']->id_konsumen,
                'id_teknisi'        => $data['teknisi']->id_teknisi,
                'no_tiket'          => $this->buatNoTiket(),
                'tanggal_masuk'     => $data['tgl_masuk']->toDateString(),
                'diskon'            => 0,
                'total_bayar'       => 0,
                'status_pembayaran' => 'Belum Lunas',
                'jumlah_dp'         => 0,
                'jumlah_pelunasan'  => 0,
            ]);

            $this->simpan($servis, $data);

            return $servis->fresh();
        });

        $pesan = "Tiket {$servis->no_tiket} berhasil didaftarkan.";
        if ($servis->no_invoice) {
            $pesan .= " Invoice {$servis->no_invoice} otomatis dibuat karena semua unit berstatus Selesai.";
        }

        return redirect()->route('registrasi-servis.index')->with('success', $pesan);
    }

    public function update(Request $request, $id)
    {
        $servis = Servis::with('units')->findOrFail($id);

        try {
            $data = $this->validasi($request, $servis);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()->with('_modal', 'edit-' . $id);
        }

        DB::transaction(fn () => $this->simpan($servis, $data));

        $servis = $servis->fresh();
        $pesan  = "Tiket {$servis->no_tiket} berhasil diperbarui.";
        if ($servis->no_invoice) {
            $pesan .= " Invoice: {$servis->no_invoice}.";
        }

        return redirect()->route('registrasi-servis.index')->with('success', $pesan);
    }

    /**
     * Cetak tanda terima unit / SPK (tanpa biaya; nota invoice dicetak dari halaman Closing)
     */
    public function cetak($id)
    {
        $s = Servis::with(['units.unit', 'konsumen', 'teknisi'])->findOrFail($id);

        return view('registrasi.cetak', compact('s'));
    }

    public function destroy($id)
    {
        $servis = Servis::with('units')->findOrFail($id);

        if ($servis->no_invoice || $servis->status === 'Selesai') {
            return redirect()->route('registrasi-servis.index')
                ->with('error', "Tiket {$servis->no_tiket} sudah selesai/di-closing sehingga tidak bisa dihapus.");
        }

        $idServisUnit = $servis->units->pluck('id_servis_unit')->all();

        if (!empty($idServisUnit) && DB::table('tr_follow_up')->whereIn('id_servis_unit', $idServisUnit)->exists()) {
            return redirect()->route('registrasi-servis.index')
                ->with('error', "Tiket {$servis->no_tiket} tidak bisa dihapus karena sudah memiliki data follow-up.");
        }

        DB::transaction(function () use ($servis, $idServisUnit) {
            if (!empty($idServisUnit)) {
                DB::table('tr_riwayat_status')->whereIn('id_servis_unit', $idServisUnit)->delete();
            }

            $servis->delete(); // tr_servis_unit & tr_servis_detail ikut terhapus (cascade)
        });

        return redirect()->route('registrasi-servis.index')
            ->with('success', "Tiket {$servis->no_tiket} berhasil dihapus.");
    }

    // =====================================================================
    // VALIDASI
    // =====================================================================

    /**
     * Validasi form gabungan. Mengembalikan data yang sudah dinormalisasi
     * (objek Konsumen, Teknisi, Cabang, tanggal Carbon, daftar unit + rincian biaya).
     */
    private function validasi(Request $request, ?Servis $servis): array
    {
        $v = Validator::make($request->all(), $this->aturan(), $this->pesan(), $this->atribut())->validate();

        $err = [];

        $konsumen = Konsumen::findOrFail($v['konsumen_id']);
        $teknisi  = Teknisi::where('nama_teknisi', trim($v['teknisi']))->firstOrFail();
        $tglMasuk = Carbon::createFromFormat('d-m-Y', $v['tgl_masuk'])->startOfDay();

        // ---- Cabang: pilihan form, kalau kosong ikut akun login, lalu cabang pertama ----
        $cabang = !empty($v['id_cabang']) ? Cabang::find($v['id_cabang']) : null;
        if (!$cabang && auth()->user()->id_cabang) {
            $cabang = Cabang::find(auth()->user()->id_cabang);
        }
        if (!$cabang) {
            $cabang = Cabang::orderBy('id_cabang')->first();
        }

        $cabangLainnya = null;
        if (!$cabang) {
            $err['id_cabang'] = 'Data cabang belum ada. Isi tabel ms_cabang terlebih dahulu.';
        } elseif ($cabang->nama_cabang === 'Lainnya') {
            $cabangLainnya = trim((string) ($v['cabang_lainnya'] ?? ''));
            if ($cabangLainnya === '') {
                $err['cabang_lainnya'] = 'Nama cabang wajib diketik jika memilih Lainnya.';
            }
        }

        // ---- Unit & rincian biaya ----
        $units       = [];
        $dipakaiUnit = [];
        $subtotal    = 0;

        foreach (array_values($v['units']) as $i => $u) {
            $no     = 'Unit ' . ($i + 1);
            $status = $u['status'];

            $baru = null;
            if ((string) $u['id_unit'] === 'baru') {
                $jenis = $u['jenis_unit'] ?? null;
                $lain  = $jenis === 'Lainnya';

                if (!$jenis) {
                    $err["units.$i.jenis_unit"] = "$no: jenis unit wajib dipilih.";
                } elseif ($lain && trim((string) ($u['jenis_unit_lainnya'] ?? '')) === '') {
                    $err["units.$i.jenis_unit_lainnya"] = "$no: nama jenis unit wajib diketik jika memilih Lainnya.";
                } elseif (!$lain && ($u['interval_bulan'] ?? '') === '') {
                    $err["units.$i.interval_bulan"] = "$no: interval perawatan (bulan) wajib diisi.";
                }

                $baru = [
                    'jenis_unit'         => $jenis,
                    'jenis_unit_lainnya' => $lain ? trim((string) $u['jenis_unit_lainnya']) : null,
                    'merek'              => trim((string) ($u['merek'] ?? '')) ?: null,
                    'tipe_model'         => trim((string) ($u['tipe_model'] ?? '')) ?: null,
                    'garansi_brand'      => trim((string) ($u['garansi_brand'] ?? '')) ?: null,
                    'interval_bulan'     => $lain ? 0 : (int) ($u['interval_bulan'] ?? 0),   // Lainnya = 0
                ];
            } elseif (!ctype_digit((string) $u['id_unit'])) {
                $err["units.$i.id_unit"] = "$no: unit yang dipilih tidak valid.";
            } else {
                $unit = Unit::where('id_unit', (int) $u['id_unit'])
                    ->where('id_konsumen', $konsumen->id_konsumen)
                    ->first();

                if (!$unit) {
                    $err["units.$i.id_unit"] = "$no: unit yang dipilih bukan milik pelanggan tersebut.";
                } elseif (isset($dipakaiUnit[$unit->id_unit])) {
                    $err["units.$i.id_unit"] = "$no: unit yang sama dipilih lebih dari satu kali.";
                } else {
                    $dipakaiUnit[$unit->id_unit] = true;

                    if ($status === 'Pending') {
                        $sibuk = ServisUnit::where('id_unit', $unit->id_unit)
                            ->where('status', 'Pending')
                            ->when($servis, fn ($q) => $q->where('id_servis', '!=', $servis->id_servis))
                            ->exists();

                        if ($sibuk) {
                            $err["units.$i.id_unit"] = "$no: unit ini masih memiliki tiket servis lain yang belum selesai.";
                        }
                    }
                }
            }

            // Perkiraan selesai tidak boleh sebelum tanggal service
            $perkiraan = !empty($u['perkiraan_selesai'])
                ? Carbon::createFromFormat('d-m-Y', $u['perkiraan_selesai'])->startOfDay()
                : null;

            if ($perkiraan && $perkiraan->lt($tglMasuk)) {
                $err["units.$i.perkiraan_selesai"] = "$no: perkiraan selesai tidak boleh sebelum tanggal service.";
            }

            // Kelengkapan (kolom varchar(45))
            $pilih = array_values(array_intersect(self::KELENGKAPAN, (array) ($u['kelengkapan'] ?? [])));
            $kelengkapan = $pilih ? mb_substr(implode(', ', $pilih), 0, 45) : null;

            // Baris biaya: baris kosong dibuang
            $items = [];
            foreach ((array) ($u['items'] ?? []) as $it) {
                $uraian = trim((string) ($it['uraian'] ?? ''));
                $harga  = (int) ($it['harga'] ?? 0);
                $qty    = (int) ($it['qty'] ?? 1);
                $qty    = $qty > 0 ? $qty : 1;

                if ($uraian === '' && $harga <= 0) {
                    continue;
                }
                if ($uraian === '') {
                    $uraian = $it['jenis'] === 'Jasa' ? 'Jasa servis' : $it['jenis'];
                }

                $sub = $qty * $harga;
                if ($sub > self::BATAS_RUPIAH) {
                    $err["units.$i.items"] = "$no: nilai salah satu baris biaya terlalu besar.";
                }

                $items[]   = ['jenis' => $it['jenis'], 'uraian' => $uraian, 'qty' => $qty, 'harga' => $harga, 'subtotal' => $sub];
                $subtotal += $sub;
            }

            $units[] = [
                'id_servis_unit' => !empty($u['id_servis_unit']) ? (int) $u['id_servis_unit'] : null,
                'id_unit'        => (string) $u['id_unit'] === 'baru' ? 'baru' : (int) $u['id_unit'],
                'baru'           => $baru,
                'keluhan'        => trim($u['keluhan']),
                'kelengkapan'    => $kelengkapan,
                'perkiraan'      => $perkiraan,
                'status'         => $status,
                'garansi'        => (int) ($u['garansi_hari'] ?? 0),
                'items'          => $items,
            ];
        }

        // ---- Diskon, total, pembayaran ----
        $diskon = (int) ($v['diskon'] ?? 0);
        $total  = $subtotal - $diskon;

        if ($diskon > $subtotal) {
            $err['diskon'] = 'Diskon tidak boleh melebihi total biaya.';
            $total = 0;
        }
        if ($subtotal > self::BATAS_RUPIAH) {
            $err['units'] = 'Total biaya terlalu besar.';
        }

        $statusBayar = $v['status_pembayaran'];
        $dp          = (int) ($v['jumlah_dp'] ?? 0);

        if (in_array($statusBayar, ['DP', 'Lunas'], true) && empty($v['metode_pembayaran'])) {
            $err['metode_pembayaran'] = 'Metode bayar wajib dipilih jika status bayar DP atau Lunas.';
        }
        if ($statusBayar === 'DP' && ($dp < 1 || $dp >= $total)) {
            $err['jumlah_dp'] = 'Jumlah DP harus lebih dari 0 dan kurang dari grand total (Rp ' . number_format(max($total, 0), 0, ',', '.') . ').';
        }

        if ($err) {
            throw ValidationException::withMessages($err);
        }

        return [
            'konsumen'       => $konsumen,
            'teknisi'        => $teknisi,
            'cabang'         => $cabang,
            'cabang_lainnya' => $cabangLainnya,
            'tgl_masuk'      => $tglMasuk,
            'units'          => $units,
            'diskon'         => $diskon,
            'subtotal'       => $subtotal,
            'total'          => $total,
            'metode'         => $v['metode_pembayaran'] ?? null,
            'status_bayar'   => $statusBayar,
            'jumlah_dp'      => $dp,
        ];
    }

    // =====================================================================
    // PENYIMPANAN
    // =====================================================================

    /**
     * Simpan header, unit, rincian biaya, riwayat status, Happy Call, dan invoice.
     * Dipakai bersama oleh store() dan update(); harus dipanggil di dalam transaksi.
     */
    private function simpan(Servis $servis, array $d): void
    {
        $lama      = ServisUnit::where('id_servis', $servis->id_servis)->get()->keyBy('id_servis_unit');
        $dipakai   = [];
        $semuaSelesai = true;

        foreach ($d['units'] as $u) {
            // 1. Unit master (buat baru bila dipilih "Unit baru")
            if ($u['id_unit'] === 'baru') {
                $unit = Unit::create(array_merge($u['baru'], ['id_konsumen' => $d['konsumen']->id_konsumen]));
                $idUnit = $unit->id_unit;
            } else {
                $idUnit = $u['id_unit'];
            }

            // 2. Baris unit servis (ubah yang lama atau buat baru)
            $row        = ($u['id_servis_unit'] && $lama->has($u['id_servis_unit'])) ? $lama->get($u['id_servis_unit']) : null;
            $statusLama = $row?->status;
            $statusBaru = $u['status'];

            // Tanggal closing unit: tetap memakai yang lama kalau sudah Selesai sebelumnya
            $tglClosing = null;
            if ($statusBaru === 'Selesai') {
                $tglClosing = ($row && $statusLama === 'Selesai') ? $this->tanggalSelesai($row) : null;
                $tglClosing = $tglClosing ?: now();
            } else {
                $semuaSelesai = false;
            }

            $atribut = [
                'id_unit'                  => $idUnit,
                'keluhan'                  => $u['keluhan'],
                'kelengkapan'              => $u['kelengkapan'],
                'status'                   => $statusBaru,
                'tanggal_estimasi_selesai' => $u['perkiraan']?->toDateString(),
                'masa_garansi_hari'        => $u['garansi'],
                'garansi_berakhir'         => ($statusBaru === 'Selesai' && $u['garansi'] > 0)
                                                ? $tglClosing->copy()->addDays($u['garansi'])->toDateString()
                                                : null,
            ];

            if ($row) {
                $row->update($atribut);
            } else {
                $row = ServisUnit::create(array_merge($atribut, ['id_servis' => $servis->id_servis]));
            }

            // 3. Riwayat status (dipakai Laporan, Jadwal Perawatan, dan tanggal closing)
            if ($statusLama !== $statusBaru) {
                if ($statusLama === null) {
                    $catatan = $statusBaru === 'Selesai' ? 'Registrasi dan closing sekaligus' : 'Tiket registrasi dibuat';
                } else {
                    $catatan = $statusBaru === 'Selesai' ? 'Closing servis dari form registrasi' : 'Status dikembalikan ke Pending';
                }

                DB::table('tr_riwayat_status')->insert([
                    'id_servis_unit' => $row->id_servis_unit,
                    'id_pengguna'    => auth()->id(),
                    'status_lama'    => $statusLama,
                    'status_baru'    => $statusBaru,
                    'catatan'        => $catatan,
                    'created_at'     => $statusBaru === 'Selesai' ? $tglClosing : now(),
                ]);
            }

            // 4. Rincian biaya unit (diganti seluruhnya mengikuti isi form)
            DB::table('tr_servis_detail')->where('id_servis_unit', $row->id_servis_unit)->delete();

            if ($u['items']) {
                DB::table('tr_servis_detail')->insert(array_map(fn ($it) => [
                    'id_servis_unit' => $row->id_servis_unit,
                    'jenis'          => $it['jenis'],
                    'uraian'         => mb_substr($it['uraian'], 0, 60),
                    'qty'            => $it['qty'],
                    'harga_satuan'   => $it['harga'],
                    'subtotal'       => $it['subtotal'],
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ], $u['items']));
            }

            // 5. Happy Call H+3 setelah closing
            if ($statusBaru === 'Selesai') {
                $sudahAda = DB::table('tr_follow_up')
                    ->where('id_servis_unit', $row->id_servis_unit)
                    ->where('kategori', 'Happy Call')
                    ->exists();

                if (!$sudahAda) {
                    DB::table('tr_follow_up')->insert([
                        'id_unit'        => $idUnit,
                        'id_servis_unit' => $row->id_servis_unit,
                        'id_pengguna'    => null,
                        'kategori'       => 'Happy Call',
                        'tanggal_jadwal' => $tglClosing->copy()->addDays(3)->toDateString(),
                        'status'         => 'Belum Dihubungi',
                    ]);
                }
            }

            $dipakai[] = $row->id_servis_unit;
        }

        // 6. Unit yang dihapus dari form ikut dihapus (rincian & riwayatnya ikut cascade)
        $hapus = $lama->keys()->diff($dipakai)->all();
        if ($hapus) {
            ServisUnit::whereIn('id_servis_unit', $hapus)->delete();
        }

        // 7. Header: pelanggan, tanggal, diskon, grand total, pembayaran, invoice
        $noInvoice = $servis->no_invoice ?: ($semuaSelesai ? $this->buatNoInvoice(now()) : null);

        $servis->update(array_merge([
            'id_cabang'         => $d['cabang']->id_cabang,
            'id_konsumen'       => $d['konsumen']->id_konsumen,
            'id_teknisi'        => $d['teknisi']->id_teknisi,
            'tanggal_masuk'     => $d['tgl_masuk']->toDateString(),
            'cabang_lainnya'    => $d['cabang_lainnya'],
            'diskon'            => $d['diskon'],
            'total_bayar'       => $d['total'],
            'metode_pembayaran' => $d['metode'],
            'no_invoice'        => $noInvoice,
        ], $this->kolomPembayaran($d, $servis)));
    }

    // Kolom pembayaran sesuai status: Belum Lunas / DP / Lunas
    private function kolomPembayaran(array $d, Servis $s): array
    {
        $total = $d['total'];
        $hari  = now()->toDateString();

        if ($d['status_bayar'] === 'Lunas') {
            $dp         = min((int) $s->jumlah_dp, $total);
            $sudahLunas = $s->status_pembayaran === 'Lunas' && $s->tanggal_pelunasan;

            return [
                'status_pembayaran' => 'Lunas',
                'jumlah_dp'         => $dp,
                'tanggal_dp'        => ($dp > 0 && $s->tanggal_dp) ? $s->tanggal_dp->toDateString() : null,
                'tanggal_pelunasan' => $sudahLunas ? $s->tanggal_pelunasan->toDateString() : $hari,
                'jumlah_pelunasan'  => $total - $dp,
            ];
        }

        if ($d['status_bayar'] === 'DP') {
            $sudahDp = $s->status_pembayaran === 'DP' && $s->tanggal_dp;

            return [
                'status_pembayaran' => 'DP',
                'jumlah_dp'         => $d['jumlah_dp'],
                'tanggal_dp'        => $sudahDp ? $s->tanggal_dp->toDateString() : $hari,
                'tanggal_pelunasan' => null,
                'jumlah_pelunasan'  => 0,
            ];
        }

        return [
            'status_pembayaran' => 'Belum Lunas',
            'jumlah_dp'         => 0,
            'tanggal_dp'        => null,
            'tanggal_pelunasan' => null,
            'jumlah_pelunasan'  => 0,
        ];
    }

    // Tanggal unit ini terakhir berstatus Selesai (dari riwayat status)
    private function tanggalSelesai(ServisUnit $su): ?Carbon
    {
        $tgl = DB::table('tr_riwayat_status')
            ->where('id_servis_unit', $su->id_servis_unit)
            ->where('status_baru', 'Selesai')
            ->max('created_at');

        return $tgl ? Carbon::parse($tgl) : null;
    }

    private function buatNoTiket(): string
    {
        $prefix = 'SRV-' . now()->format('Ym') . '-';

        $terakhir = Servis::where('no_tiket', 'like', $prefix . '%')
            ->orderByRaw('CAST(SUBSTRING(no_tiket, ?) AS UNSIGNED) DESC', [strlen($prefix) + 1])
            ->value('no_tiket');

        $urut = $terakhir ? ((int) substr($terakhir, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad($urut, 3, '0', STR_PAD_LEFT);
    }

    private function buatNoInvoice(Carbon $tanggal): string
    {
        $prefix = 'INV-' . $tanggal->format('Ym') . '-';

        $terakhir = Servis::where('no_invoice', 'like', $prefix . '%')
            ->orderByRaw('CAST(SUBSTRING(no_invoice, ?) AS UNSIGNED) DESC', [strlen($prefix) + 1])
            ->value('no_invoice');

        $urut = $terakhir ? ((int) substr($terakhir, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad($urut, 3, '0', STR_PAD_LEFT);
    }

    // =====================================================================
    // ATURAN & PESAN
    // =====================================================================

    private function aturan(): array
    {
        return [
            'konsumen_id'       => 'required|exists:ms_konsumen,id_konsumen',
            'tgl_masuk'         => 'required|date_format:d-m-Y',
            'id_cabang'         => 'nullable|exists:ms_cabang,id_cabang',
            'cabang_lainnya'    => 'nullable|string|max:45',
            'teknisi'           => 'required|string|max:45|exists:ms_teknisi,nama_teknisi',
            'diskon'            => 'nullable|integer|min:0|max:999999999',
            'metode_pembayaran' => 'nullable|in:' . implode(',', self::METODE),
            'status_pembayaran' => 'required|in:' . implode(',', self::STATUS_BAYAR),
            'jumlah_dp'         => 'nullable|integer|min:0|max:999999999',

            'units'                       => 'required|array|min:1',
            'units.*.id_servis_unit'      => 'nullable|integer',
            'units.*.id_unit'             => 'required',
            'units.*.jenis_unit'          => 'nullable|in:' . implode(',', self::JENIS_UNIT),
            'units.*.jenis_unit_lainnya'  => 'nullable|string|max:45',
            'units.*.merek'               => 'nullable|string|max:45',
            'units.*.tipe_model'          => 'nullable|string|max:45',
            'units.*.garansi_brand'       => 'nullable|string|max:45',
            'units.*.interval_bulan'      => 'nullable|integer|min:0|max:60',
            'units.*.keluhan'             => 'required|string|max:1000',
            'units.*.perkiraan_selesai'   => 'nullable|date_format:d-m-Y',
            'units.*.status'              => 'required|in:Pending,Selesai',
            'units.*.garansi_hari'        => 'nullable|in:' . implode(',', self::GARANSI),
            'units.*.kelengkapan'         => 'nullable|array',
            'units.*.kelengkapan.*'       => 'in:' . implode(',', self::KELENGKAPAN),
            'units.*.items'               => 'nullable|array',
            'units.*.items.*.jenis'       => 'required|in:Jasa,Sparepart,Transport',
            'units.*.items.*.uraian'      => 'nullable|string|max:60',
            'units.*.items.*.qty'         => 'nullable|integer|min:1|max:9999',
            'units.*.items.*.harga'       => 'nullable|integer|min:0|max:999999999',
        ];
    }

    private function atribut(): array
    {
        return [
            'konsumen_id'                => 'Pelanggan',
            'tgl_masuk'                  => 'Tanggal service',
            'id_cabang'                  => 'Cabang',
            'cabang_lainnya'             => 'Nama cabang',
            'teknisi'                    => 'Teknisi',
            'diskon'                     => 'Diskon',
            'metode_pembayaran'          => 'Metode bayar',
            'status_pembayaran'          => 'Status bayar',
            'jumlah_dp'                  => 'Jumlah DP',
            'units'                      => 'Unit servis',
            'units.*.id_unit'            => 'Nama unit',
            'units.*.jenis_unit'         => 'Jenis unit',
            'units.*.jenis_unit_lainnya' => 'Nama jenis unit',
            'units.*.merek'              => 'Merek',
            'units.*.tipe_model'         => 'Model / tipe',
            'units.*.garansi_brand'      => 'Garansi brand',
            'units.*.interval_bulan'     => 'Interval perawatan',
            'units.*.keluhan'            => 'Keluhan unit',
            'units.*.perkiraan_selesai'  => 'Perkiraan selesai',
            'units.*.status'             => 'Status unit',
            'units.*.garansi_hari'       => 'Garansi servis',
            'units.*.items.*.uraian'     => 'Keterangan biaya',
            'units.*.items.*.qty'        => 'Qty',
            'units.*.items.*.harga'      => 'Harga',
        ];
    }

    private function pesan(): array
    {
        return [
            'required'    => ':attribute wajib diisi.',
            'date_format' => 'Format :attribute harus dd-mm-yyyy (contoh 05-12-2026).',
            'integer'     => ':attribute harus berupa angka bulat.',
            'exists'      => ':attribute tidak ditemukan.',
            'in'          => ':attribute tidak valid.',
            'array'       => ':attribute tidak valid.',
            'string'      => ':attribute tidak valid.',
            'min.array'   => 'Minimal satu unit servis harus diisi.',
            'min.numeric' => ':attribute minimal :min.',
            'max.numeric' => ':attribute terlalu besar (maksimal :max).',
            'max.string'  => ':attribute maksimal :max karakter.',
        ];
    }
}