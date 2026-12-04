<?php
// FILE INI: app/Http/Controllers/RegistrasiController.php (menu Registrasi Servis)

namespace App\Http\Controllers;

use App\Models\Cabang;
use App\Models\Konsumen;
use App\Models\Servis;
use App\Models\ServisUnit;
use App\Models\Teknisi;
use App\Models\Unit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Registrasi + Closing dalam satu form (sesuai sketsa klien).
 * - tr_servis        : satu NOTA (pelanggan, tanggal, diskon, grand total, pembayaran, invoice)
 * - tr_servis_unit   : satu baris per unit (keluhan, status, garansi, perkiraan selesai)
 * - tr_servis_detail : baris Jasa / Sparepart / Transport per unit
 *
 * Satu pelanggan boleh membawa beberapa unit dalam satu form. Tiap unit memilih "Masuk Nota":
 * - nota SAMA   -> unit digabung dalam satu tiket/nota (invoice terbit saat semua unit di nota itu Selesai)
 * - nota BEDA   -> dipecah menjadi tiket/nota terpisah (invoice terbit sendiri-sendiri)
 * Closing bareng atau tidak diatur lewat status tiap unit (Pending / Selesai).
 *
 * Nota yang terlanjur dipisah bisa disatukan lagi lewat form Ubah ("Gabungkan Tiket / Nota Lain"):
 * unit milik tiket lain (pelanggan sama, belum ada pembayaran) dipindahkan ke tiket yang sedang diubah,
 * biaya & diskonnya dijumlahkan, lalu tiket lama yang kosong dihapus. Invoice tiket yang digabung ikut dihapus;
 * tiket ini memakai invoicenya sendiri, atau terbit invoice baru bila semua unit sudah Selesai.
 *
 * Cabang: admin cabang hanya melihat dan menyimpan data cabangnya sendiri (scope di model + dikunci di sini).
 */
class RegistrasiController extends Controller
{
    private const JENIS_UNIT   = ['AC', 'Dispenser', 'Water Heater', 'Mesin Cuci', 'Lainnya'];
    private const GARANSI      = [0, 3, 7, 14, 30, 60];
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

        // Status tiket tidak disimpan di database: dihitung dari unitnya.
        // Selesai bila semua unit Selesai, selain itu Pending (hanya di memori, dipakai kolom STATUS di tabel).
        $tiket->each(function ($t) {
            $t->setAttribute(
                'status',
                ($t->units->isNotEmpty() && $t->units->every(fn ($su) => $su->status === 'Selesai')) ? 'Selesai' : 'Pending'
            );
        });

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
            // Admin cabang hanya melihat cabangnya sendiri di dropdown
            'cabang'         => Cabang::when(auth()->user()->id_cabang, fn ($q, $id) => $q->where('id_cabang', $id))
                                    ->orderBy('id_cabang')->get(),
            'unitSibuk'      => ServisUnit::where('status', 'Pending')->pluck('id_unit')->all(),
            'jenisUnit'      => self::JENIS_UNIT,
            // tanggal closing tiap unit yang sudah Selesai (dipakai form ubah & daftar)
            'tglSelesai'     => DB::table('tr_riwayat_status')
                                    ->where('status_baru', 'Selesai')
                                    ->selectRaw('id_servis_unit, MAX(created_at) as tgl')
                                    ->groupBy('id_servis_unit')
                                    ->pluck('tgl', 'id_servis_unit')
                                    ->all(),
            // tiket yang boleh digabung ke tiket lain (form ubah): belum ada pembayaran (invoice boleh sudah terbit),
            // dikelompokkan per pelanggan
            'gabungKandidat' => Servis::with(['units.unit', 'units.details'])
                                    ->where('status_pembayaran', 'Belum Lunas')
                                    ->where(function ($q) {
                                        $q->whereNull('jumlah_dp')->orWhere('jumlah_dp', 0);
                                    })
                                    ->orderBy('id_servis')
                                    ->get()
                                    ->groupBy('id_konsumen'),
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

        $daftar = DB::transaction(fn () => $this->simpanSemua(null, $data));

        return redirect()->route('registrasi-servis.index')
            ->with('success', $this->pesanHasil($daftar, 'didaftarkan'));
    }

    public function update(Request $request, $id)
    {
        $servis = Servis::with('units')->findOrFail($id);

        try {
            $data = $this->validasi($request, $servis);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()->with('_modal', 'edit-' . $id);
        }

        $daftar = DB::transaction(fn () => $this->simpanSemua($servis, $data));

        $pesan = $this->pesanHasil($daftar, 'diperbarui');
        if ($data['gabung']->isNotEmpty()) {
            $pesan .= ' Tiket ' . $data['gabung']->pluck('no_tiket')->implode(', ') . ' digabung ke nota ini.';
        }

        return redirect()->route('registrasi-servis.index')
            ->with('success', $pesan);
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
     * (objek Konsumen, Teknisi, Cabang, tanggal Carbon, daftar unit, dan daftar NOTA
     * beserta diskon/total/pembayarannya masing-masing).
     */
    private function validasi(Request $request, ?Servis $servis): array
    {
        $v = Validator::make($request->all(), $this->aturan(), $this->pesan(), $this->atribut())->validate();

        $err = [];

        $konsumen = Konsumen::findOrFail($v['konsumen_id']);
        $teknisi  = Teknisi::where('nama_teknisi', trim($v['teknisi']))->firstOrFail();
        $tglMasuk = Carbon::createFromFormat('Y-m-d', $v['tgl_masuk'])->startOfDay();

        // ---- Cabang: admin cabang dikunci ke cabang akunnya; owner bebas memilih ----
        $idCabangAkun = auth()->user()->id_cabang;
        $cabang = $idCabangAkun
            ? Cabang::find($idCabangAkun)
            : (!empty($v['id_cabang']) ? Cabang::find($v['id_cabang']) : null);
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

            // Tanggal closing: tidak boleh sebelum tanggal service, dan unit Selesai tidak boleh closing di masa depan
            $tglClosingInput = !empty($u['tgl_closing'])
                ? Carbon::createFromFormat('Y-m-d', $u['tgl_closing'])->startOfDay()
                : null;

            if ($tglClosingInput && $tglClosingInput->lt($tglMasuk)) {
                $err["units.$i.tgl_closing"] = "$no: tanggal closing tidak boleh sebelum tanggal service.";
            } elseif ($tglClosingInput && $status === 'Selesai' && $tglClosingInput->gt(now()->endOfDay())) {
                $err["units.$i.tgl_closing"] = "$no: tanggal closing tidak boleh melebihi hari ini.";
            }

            // Baris biaya: baris kosong dibuang
            $items   = [];
            $subUnit = 0;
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

                $items[]  = ['jenis' => $it['jenis'], 'uraian' => $uraian, 'qty' => $qty, 'harga' => $harga, 'subtotal' => $sub];
                $subUnit += $sub;
            }

            $units[] = [
                'id_servis_unit' => !empty($u['id_servis_unit']) ? (int) $u['id_servis_unit'] : null,
                'id_unit'        => (string) $u['id_unit'] === 'baru' ? 'baru' : (int) $u['id_unit'],
                'baru'           => $baru,
                'keluhan'        => trim($u['keluhan']),
                'tgl_closing'    => $tglClosingInput,
                'status'         => $status,
                'garansi'        => (int) ($u['garansi_hari'] ?? 0),
                'nota'           => (int) $u['nota'],
                'items'          => $items,
                'subtotal'       => $subUnit,
            ];
        }

        // ---- Tiket lain yang digabungkan ke tiket ini (hanya saat ubah) ----
        $gabung   = collect();
        $idGabung = collect($v['gabung_tiket'] ?? [])->map(fn ($x) => (int) $x)->unique()->values();

        if ($servis && $idGabung->isNotEmpty()) {
            $gabung = Servis::with('units.details')->whereIn('id_servis', $idGabung->all())->get();

            if ($gabung->count() !== $idGabung->count()) {
                $err['gabung_tiket'] = 'Tiket yang akan digabung tidak ditemukan.';
            } else {
                foreach ($gabung as $g2) {
                    if ((int) $g2->id_servis === (int) $servis->id_servis) {
                        $err['gabung_tiket'] = 'Tiket tidak bisa digabung dengan dirinya sendiri.';
                    } elseif ((int) $g2->id_konsumen !== (int) $konsumen->id_konsumen) {
                        $err['gabung_tiket'] = "Tiket {$g2->no_tiket} milik pelanggan lain, jadi tidak bisa digabung.";
                    } elseif ($g2->status_pembayaran !== 'Belum Lunas' || (int) $g2->jumlah_dp > 0) {
                        $err['gabung_tiket'] = "Tiket {$g2->no_tiket} sudah ada pembayaran (DP/Lunas), jadi tidak bisa digabung.";
                    }
                }
            }
        }

        // Biaya, diskon, dan status unit dari tiket yang digabung (ikut dihitung di nota tiket ini)
        $ekstra = ['subtotal' => 0, 'diskon' => 0, 'pending' => false, 'tgl' => null];
        foreach ($gabung as $g2) {
            $ekstra['diskon'] += (int) $g2->diskon;

            foreach ($g2->units as $su2) {
                $ekstra['subtotal'] += (int) $su2->details->sum('subtotal');

                if ($su2->status !== 'Selesai') {
                    $ekstra['pending'] = true;
                } else {
                    $t2 = $this->tanggalSelesai($su2);
                    if ($t2 && (!$ekstra['tgl'] || $t2->gt($ekstra['tgl']))) {
                        $ekstra['tgl'] = $t2->copy();
                    }
                }
            }
        }

        // ---- Kelompokkan unit per NOTA, lalu cek diskon, total, dan pembayaran tiap nota ----
        $kelompok = [];
        foreach ($units as $un) {
            $kelompok[$un['nota']][] = $un;
        }
        ksort($kelompok);

        // Nota yang dipegang tiket ini (sama dengan aturan di simpanSemua): berisi unit lamanya, kalau tidak ada nota pertama
        $kunciUtamaV = array_key_first($kelompok);
        if ($servis) {
            $idLamaV = $servis->units->pluck('id_servis_unit')->all();
            foreach ($units as $un) {
                if ($un['id_servis_unit'] && in_array($un['id_servis_unit'], $idLamaV, true)) {
                    $kunciUtamaV = $un['nota'];
                    break;
                }
            }
        }

        $banyakNota = count($kelompok);
        $groups     = [];

        foreach ($kelompok as $k => $anggota) {
            $awal = $banyakNota > 1 ? "Nota $k: " : '';
            $cfg  = $v['notas'][$k] ?? null;

            if (!$cfg) {
                $err["notas.$k"] = "{$awal}data pembayaran belum lengkap.";
                continue;
            }

            $subtotal = array_sum(array_column($anggota, 'subtotal'));
            $diskon   = (int) ($cfg['diskon'] ?? 0);

            // Tiket yang digabung ikut masuk ke nota yang dipegang tiket ini
            $adaGabung = $gabung->isNotEmpty() && $k === $kunciUtamaV;
            if ($adaGabung) {
                $subtotal += $ekstra['subtotal'];
                $diskon   += $ekstra['diskon'];
            }

            $total = $subtotal - $diskon;

            if ($diskon > $subtotal) {
                $err["notas.$k.diskon"] = "{$awal}diskon tidak boleh melebihi total biaya.";
                $total = 0;
            }
            if ($subtotal > self::BATAS_RUPIAH) {
                $err["notas.$k.units"] = "{$awal}total biaya terlalu besar.";
            }

            $statusBayar = $cfg['status_pembayaran'];
            $dp          = (int) ($cfg['jumlah_dp'] ?? 0);
            $metode      = !empty($cfg['metode_pembayaran']) ? $cfg['metode_pembayaran'] : null;

            if ($adaGabung && $statusBayar === 'Lunas') {
                $err["notas.$k.status_pembayaran"] = "{$awal}status bayar tidak bisa Lunas saat menggabung tiket lain yang belum dibayar. Pilih Belum Lunas atau DP.";
            }
            if (in_array($statusBayar, ['DP', 'Lunas'], true) && !$metode) {
                $err["notas.$k.metode_pembayaran"] = "{$awal}metode bayar wajib dipilih jika status bayar DP atau Lunas.";
            }
            if ($statusBayar === 'DP' && ($dp < 1 || $dp >= $total)) {
                $err["notas.$k.jumlah_dp"] = "{$awal}jumlah DP harus lebih dari 0 dan kurang dari grand total (Rp " . number_format(max($total, 0), 0, ',', '.') . ').';
            }

            $groups[$k] = [
                'units'          => $anggota,
                'subtotal'       => $subtotal,
                'diskon'         => $diskon,
                'total'          => $total,
                'metode'         => $metode,
                'status_bayar'   => $statusBayar,
                'jumlah_dp'      => $dp,
                'ekstra_pending' => $adaGabung ? $ekstra['pending'] : false,
                'ekstra_tgl'     => $adaGabung ? $ekstra['tgl'] : null,
            ];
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
            'groups'         => $groups,
            'gabung'         => $gabung,
        ];
    }

    // =====================================================================
    // PENYIMPANAN
    // =====================================================================

    /**
     * Simpan semua nota dari satu form. Harus dipanggil di dalam transaksi.
     *
     * - Tambah baru : tiap nota menjadi satu tiket (tr_servis) sendiri.
     * - Ubah        : tiket yang sedang diedit memegang nota yang berisi unit-unit lamanya;
     *                 nota lain (hasil pemisahan) dibuatkan tiket baru dan unitnya dipindahkan.
     * - Gabung      : unit dari tiket lain yang dicentang dipindahkan ke tiket yang sedang diedit.
     *
     * @return Servis[] daftar tiket hasil simpan
     */
    private function simpanSemua(?Servis $servis, array $d): array
    {
        $lama = $servis
            ? ServisUnit::where('id_servis', $servis->id_servis)->get()->keyBy('id_servis_unit')
            : collect();

        $kunci      = array_keys($d['groups']);      // nomor nota, sudah terurut
        $kunciUtama = $kunci[0];

        // Tiket yang sedang diedit memegang nota yang berisi unit lamanya
        if ($servis) {
            foreach ($d['units'] as $u) {
                if ($u['id_servis_unit'] && $lama->has($u['id_servis_unit'])) {
                    $kunciUtama = $u['nota'];
                    break;
                }
            }
        }

        $urutan  = array_merge([$kunciUtama], array_values(array_diff($kunci, [$kunciUtama])));
        $dipakai = [];
        $hasil   = [];

        foreach ($urutan as $k) {
            if ($servis && $k === $kunciUtama) {
                $tiket = $servis;
            } else {
                $tiket = Servis::create([
                    'id_cabang'         => $d['cabang']->id_cabang,
                    'id_konsumen'       => $d['konsumen']->id_konsumen,
                    'id_teknisi'        => $d['teknisi']->id_teknisi,
                    'no_tiket'          => $this->buatNoTiket(),
                    'tanggal_masuk'     => $d['tgl_masuk']->toDateString(),
                    'diskon'            => 0,
                    'total_bayar'       => 0,
                    'status_pembayaran' => 'Belum Lunas',
                    'jumlah_dp'         => 0,
                    'jumlah_pelunasan'  => 0,
                ]);
            }

            $this->simpanNota($tiket, $d, $d['groups'][$k], $lama, $dipakai);

            // Gabungkan tiket lain (nota yang terlanjur dipisah) ke tiket yang sedang diedit
            if ($servis && $k === $kunciUtama && $d['gabung']->isNotEmpty()) {
                $this->gabungkanTiket($servis, $d['gabung']);
            }

            $hasil[] = $tiket->fresh();
        }

        // Unit yang dihapus dari form ikut dihapus (rincian & riwayatnya ikut cascade)
        $hapus = $lama->keys()->diff($dipakai)->all();
        if ($hapus) {
            ServisUnit::whereIn('id_servis_unit', $hapus)->delete();
        }

        return $hasil;
    }

    /**
     * Pindahkan semua unit dari tiket-tiket lain ke tiket utama, lalu hapus tiket lama yang sudah kosong.
     * Rincian biaya, riwayat status, dan follow-up menempel ke unit, jadi ikut pindah. Harus dipanggil di dalam transaksi.
     */
    private function gabungkanTiket(Servis $utama, Collection $daftar): void
    {
        $ids = $daftar->pluck('id_servis')->all();

        ServisUnit::whereIn('id_servis', $ids)->update(['id_servis' => $utama->id_servis]);
        Servis::whereIn('id_servis', $ids)->delete();   // tiket lama sudah tidak punya unit
    }

    /**
     * Simpan satu nota: unit, rincian biaya, riwayat status, Happy Call, header, dan invoice.
     */
    private function simpanNota(Servis $servis, array $d, array $g, Collection $lama, array &$dipakai): void
    {
        $semuaSelesai = true;
        $tglTerakhir  = null;   // tanggal closing paling akhir di nota ini (dipakai untuk nomor invoice)

        foreach ($g['units'] as $u) {
            // 1. Unit master (buat baru bila dipilih "Unit baru")
            if ($u['id_unit'] === 'baru') {
                $unit   = Unit::create(array_merge($u['baru'], ['id_konsumen' => $d['konsumen']->id_konsumen]));
                $idUnit = $unit->id_unit;
            } else {
                $idUnit = $u['id_unit'];
            }

            // 2. Baris unit servis (ubah yang lama / pindahkan ke tiket ini / buat baru)
            $row        = ($u['id_servis_unit'] && $lama->has($u['id_servis_unit'])) ? $lama->get($u['id_servis_unit']) : null;
            $statusLama = $row?->status;
            $statusBaru = $u['status'];

            // Tanggal closing unit: memakai tanggal yang dipilih di form; kosong = hari ini.
            // Unit yang sudah Selesai dan tanggalnya tidak diubah tetap memakai tanggal lama.
            $tglClosing = null;
            $tglDiubah  = false;
            if ($statusBaru === 'Selesai') {
                $tglPilih = $u['tgl_closing'];

                if ($row && $statusLama === 'Selesai') {
                    $tglClosing = $this->tanggalSelesai($row) ?: now();

                    if ($tglPilih && !$tglClosing->isSameDay($tglPilih)) {
                        $tglClosing = $tglPilih->copy()->setTimeFrom(now());
                        $tglDiubah  = true;
                    }
                } else {
                    $tglClosing = $tglPilih ? $tglPilih->copy()->setTimeFrom(now()) : now();
                }

                if (!$tglTerakhir || $tglClosing->gt($tglTerakhir)) {
                    $tglTerakhir = $tglClosing->copy();
                }
            } else {
                $semuaSelesai = false;
            }

            $atribut = [
                'id_servis'                => $servis->id_servis,
                'id_unit'                  => $idUnit,
                'keluhan'                  => $u['keluhan'],
                'status'                   => $statusBaru,
                // kolom ini menyimpan tanggal closing (unit Selesai) atau rencana closing (unit Pending)
                'tanggal_estimasi_selesai' => $statusBaru === 'Selesai' ? $tglClosing->toDateString() : $u['tgl_closing']?->toDateString(),
                'masa_garansi_hari'        => $u['garansi'],
                'garansi_berakhir'         => ($statusBaru === 'Selesai' && $u['garansi'] > 0)
                                                ? $tglClosing->copy()->addDays($u['garansi'])->toDateString()
                                                : null,
            ];

            if ($row) {
                $row->update($atribut);
            } else {
                $row = ServisUnit::create($atribut);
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

            // 3b. Tanggal closing diubah pada unit yang sudah Selesai: geser riwayat & jadwal Happy Call
            if ($tglDiubah) {
                DB::table('tr_riwayat_status')
                    ->where('id_servis_unit', $row->id_servis_unit)
                    ->where('status_baru', 'Selesai')
                    ->orderByDesc('created_at')
                    ->limit(1)
                    ->update(['created_at' => $tglClosing]);

                DB::table('tr_follow_up')
                    ->where('id_servis_unit', $row->id_servis_unit)
                    ->where('kategori', 'Happy Call')
                    ->where('status', 'Belum Dihubungi')
                    ->update(['tanggal_jadwal' => $tglClosing->copy()->addDays(3)->toDateString()]);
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

        // Unit dari tiket yang digabung ikut menentukan: invoice baru terbit kalau semuanya Selesai
        if (!empty($g['ekstra_pending'])) {
            $semuaSelesai = false;
        }
        if (!empty($g['ekstra_tgl']) && (!$tglTerakhir || $g['ekstra_tgl']->gt($tglTerakhir))) {
            $tglTerakhir = $g['ekstra_tgl']->copy();
        }

        // 6. Header nota: pelanggan, tanggal, diskon, grand total, pembayaran, invoice
        //    Invoice terbit otomatis saat SEMUA unit pada nota ini berstatus Selesai.
        $noInvoice = $servis->no_invoice ?: ($semuaSelesai ? $this->buatNoInvoice($tglTerakhir ?: now()) : null);

        // Bila tiket yang digabung membawa unit yang belum Selesai, invoice ditarik dulu sampai semua unit Selesai
        if (!empty($g['ekstra_pending'])) {
            $noInvoice = null;
        }

        $servis->update(array_merge([
            'id_cabang'         => $d['cabang']->id_cabang,
            'id_konsumen'       => $d['konsumen']->id_konsumen,
            'id_teknisi'        => $d['teknisi']->id_teknisi,
            'tanggal_masuk'     => $d['tgl_masuk']->toDateString(),
            'cabang_lainnya'    => $d['cabang_lainnya'],
            'diskon'            => $g['diskon'],
            'total_bayar'       => $g['total'],
            'metode_pembayaran' => $g['metode'],
            'no_invoice'        => $noInvoice,
        ], $this->kolomPembayaran($g, $servis)));
    }

    // Kolom pembayaran sesuai status: Belum Lunas / DP / Lunas
    private function kolomPembayaran(array $g, Servis $s): array
    {
        $total = $g['total'];
        $hari  = now()->toDateString();

        if ($g['status_bayar'] === 'Lunas') {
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

        if ($g['status_bayar'] === 'DP') {
            $sudahDp = $s->status_pembayaran === 'DP' && $s->tanggal_dp;

            return [
                'status_pembayaran' => 'DP',
                'jumlah_dp'         => $g['jumlah_dp'],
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

    // Pesan sukses setelah simpan (menyebut semua tiket bila nota dipisah)
    private function pesanHasil(array $daftar, string $kata): string
    {
        $tiket   = collect($daftar)->pluck('no_tiket')->implode(', ');
        $invoice = collect($daftar)->pluck('no_invoice')->filter()->implode(', ');

        $pesan = count($daftar) > 1
            ? "Tiket {$tiket} berhasil {$kata} (nota dipisah per unit)."
            : "Tiket {$tiket} berhasil {$kata}.";

        if ($invoice !== '') {
            $pesan .= " Invoice {$invoice} otomatis terbit karena semua unit pada nota tersebut berstatus Selesai.";
        }

        return $pesan;
    }

    // Penomoran dicari TANPA scope cabang, supaya nomor tidak dobel antar cabang
    private function buatNoTiket(): string
    {
        $prefix = 'SRV-' . now()->format('Ym') . '-';

        $terakhir = Servis::withoutGlobalScopes()->where('no_tiket', 'like', $prefix . '%')
            ->orderByRaw('CAST(SUBSTRING(no_tiket, ?) AS UNSIGNED) DESC', [strlen($prefix) + 1])
            ->value('no_tiket');

        $urut = $terakhir ? ((int) substr($terakhir, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad($urut, 3, '0', STR_PAD_LEFT);
    }

    private function buatNoInvoice(Carbon $tanggal): string
    {
        $prefix = 'INV-' . $tanggal->format('Ym') . '-';

        $terakhir = Servis::withoutGlobalScopes()->where('no_invoice', 'like', $prefix . '%')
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
            'tgl_masuk'         => 'required|date_format:Y-m-d',
            'id_cabang'         => 'nullable|exists:ms_cabang,id_cabang',
            'cabang_lainnya'    => 'nullable|string|max:45',
            'teknisi'           => 'required|string|max:45|exists:ms_teknisi,nama_teknisi',

            // Tiket lain yang digabung ke tiket ini (hanya dipakai di form ubah)
            'gabung_tiket'      => 'nullable|array',
            'gabung_tiket.*'    => 'integer',

            // Pembayaran per nota (kunci = nomor nota yang dipilih di tiap unit)
            'notas'                         => 'required|array|min:1',
            'notas.*.diskon'                => 'nullable|integer|min:0|max:999999999',
            'notas.*.metode_pembayaran'     => 'nullable|in:' . implode(',', self::METODE),
            'notas.*.status_pembayaran'     => 'required|in:' . implode(',', self::STATUS_BAYAR),
            'notas.*.jumlah_dp'             => 'nullable|integer|min:0|max:999999999',

            'units'                       => 'required|array|min:1',
            'units.*.id_servis_unit'      => 'nullable|integer',
            'units.*.id_unit'             => 'required',
            'units.*.nota'                => 'required|integer|min:1|max:50',
            'units.*.jenis_unit'          => 'nullable|in:' . implode(',', self::JENIS_UNIT),
            'units.*.jenis_unit_lainnya'  => 'nullable|string|max:45',
            'units.*.merek'               => 'nullable|string|max:45',
            'units.*.tipe_model'          => 'nullable|string|max:45',
            'units.*.garansi_brand'       => 'nullable|string|max:45',
            'units.*.interval_bulan'      => 'nullable|integer|min:0|max:60',
            'units.*.keluhan'             => 'required|string|max:1000',
            'units.*.tgl_closing'         => 'nullable|date_format:Y-m-d',
            'units.*.status'              => 'required|in:Pending,Selesai',
            'units.*.garansi_hari'        => 'nullable|in:' . implode(',', self::GARANSI),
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
            'gabung_tiket'               => 'Tiket yang digabung',
            'gabung_tiket.*'             => 'Tiket yang digabung',
            'notas'                      => 'Data pembayaran',
            'notas.*.diskon'             => 'Diskon',
            'notas.*.metode_pembayaran'  => 'Metode bayar',
            'notas.*.status_pembayaran'  => 'Status bayar',
            'notas.*.jumlah_dp'          => 'Jumlah DP',
            'units'                      => 'Unit servis',
            'units.*.id_unit'            => 'Nama unit',
            'units.*.nota'               => 'Masuk nota',
            'units.*.jenis_unit'         => 'Jenis unit',
            'units.*.jenis_unit_lainnya' => 'Nama jenis unit',
            'units.*.merek'              => 'Merek',
            'units.*.tipe_model'         => 'Model / tipe',
            'units.*.garansi_brand'      => 'Garansi brand',
            'units.*.interval_bulan'     => 'Interval perawatan',
            'units.*.keluhan'            => 'Keluhan unit',
            'units.*.tgl_closing'        => 'Tanggal closing',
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
            'date_format' => 'Format :attribute tidak valid.',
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