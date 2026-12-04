<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;

class ReportController extends Controller
{
    /**
     * id_cabang akun yang sedang login.
     * Admin cabang = angka cabangnya (data dibatasi). Owner & marketing = null (semua cabang).
     */
    private function idCabangAkun()
    {
        return auth()->user()->id_cabang;
    }

    /**
     * Tentukan periode efektif laporan.
     * - Tidak ada parameter filter sama sekali -> default BULAN INI
 *   (kecuali cetak per konsumen: seluruh riwayatnya)
     * - Ada dari/sampai (interval)             -> pakai interval, bulan & tahun diabaikan
     * - Selain itu                             -> pakai bulan/tahun seperti sebelumnya
     *
     * Catatan: parameter lama "tanggal" tetap dikenali (dianggap dari = sampai = tanggal itu),
     * jadi link lama tidak rusak.
     */
    private function periodeFilter(Request $request): array
    {
        // "Ada filter" hanya kalau ada yang benar-benar terisi. Parameter kosong
        // (misal ?dari=&sampai=&bulan=&tahun=) tetap jatuh ke default BULAN INI.
        // Untuk menampilkan semua data, dipakai flag ?semua=1 (tombol "Semua Data").
        $adaFilter = $request->filled('tanggal') || $request->filled('dari') || $request->filled('sampai')
            || $request->filled('bulan') || $request->filled('tahun');
        $semua = $request->boolean('semua');

        $dari   = $request->input('dari')   ?: $request->input('tanggal');
        $sampai = $request->input('sampai') ?: $request->input('tanggal');
        $bulan  = $request->input('bulan');
        $tahun  = $request->input('tahun');

        // Pertama kali dibuka tanpa filter -> bulan ini
        if (!$adaFilter && !$semua && !$request->filled('id_konsumen')) {
            $dari   = Carbon::now()->startOfMonth()->toDateString();
            $sampai = Carbon::now()->endOfMonth()->toDateString();
        }

        // Kalau interval dipakai, bulan/tahun dikosongkan supaya tidak bentrok
        if ($dari || $sampai) {
            $bulan = $tahun = null;
        }

        // Kalau kebalik (dari > sampai), tukar
        if ($dari && $sampai && $dari > $sampai) {
            [$dari, $sampai] = [$sampai, $dari];
        }

        return [
            'dari'   => $dari ?: null,
            'sampai' => $sampai ?: null,
            'bulan'  => $bulan ?: null,
            'tahun'  => $tahun ?: null,
        ];
    }

    /**
     * Ekspresi SQL untuk kolom CABANG (alias "cabang").
     * Nama kolom di tabel tr_servis dicari otomatis supaya tidak error kalau namanya beda:
     *  - id_cabang + tabel ms_cabang -> ambil nama dari ms_cabang
     *  - cabang / nama_cabang / lokasi_cabang -> pakai langsung
     *  - kalau pilihannya "Lainnya" dan ada kolom cabang_lainnya -> tampilkan isian manual
     * Hasil null kalau kolom cabang belum ada sama sekali.
     */
    private function kolomCabang(): ?string
    {
        static $hasil = false;
        if ($hasil !== false) {
            return $hasil;
        }

        $kolom = null;
        if (Schema::hasColumn('tr_servis', 'id_cabang') && Schema::hasTable('ms_cabang')) {
            $kolom = 'ms_cabang.nama_cabang';
        } else {
            foreach (['cabang', 'nama_cabang', 'lokasi_cabang'] as $k) {
                if (Schema::hasColumn('tr_servis', $k)) {
                    $kolom = "tr_servis.$k";
                    break;
                }
            }
        }

        if ($kolom && Schema::hasColumn('tr_servis', 'cabang_lainnya')) {
            $kolom = "CASE WHEN $kolom = 'Lainnya' AND tr_servis.cabang_lainnya IS NOT NULL AND tr_servis.cabang_lainnya <> '' THEN tr_servis.cabang_lainnya ELSE $kolom END";
        }

        return $hasil = $kolom;
    }

    /**
     * Query dasar yang dipakai bersama oleh tampilan web, PDF, dan Excel.
     * Satu baris = satu unit servis, lengkap dengan konsumen, teknisi, rincian biaya,
     * dan follow-up terakhir untuk unit servis tersebut (tanpa membuat baris dobel).
     *
     * Mendukung:
     *  - filter periode : dari & sampai (interval), bulan, tahun
     *    (tanpa filter apa pun = bulan ini)
     *  - filter konsumen: id_konsumen
     *  - pencarian      : cari
     *  - pengurutan     : urut = terbaru | terlama | az | za
     *  - batas cabang   : admin cabang hanya melihat data cabangnya
     */
    private function buildQuery(Request $request)
    {
        ['dari' => $dari, 'sampai' => $sampai, 'bulan' => $filterBulan, 'tahun' => $filterTahun]
            = $this->periodeFilter($request);

        $idKonsumen = $request->input('id_konsumen');
        $cari       = trim((string) $request->input('cari'));
        $urut       = $request->input('urut', 'terbaru');
        $filterCabang = trim((string) $request->input('cabang'));

        // Follow-up: ambil SATU record utuh (yang terbaru) per unit servis, supaya jadwal,
        // status dan catatan berasal dari record yang sama dengan halaman Follow-up.
        $terbaru = DB::table('tr_follow_up')
            ->whereNotNull('id_servis_unit')
            ->select(DB::raw('MAX(id_follow_up) as id_terbaru'))
            ->groupBy('id_servis_unit');

        $followUp = DB::table('tr_follow_up')
            ->whereIn('id_follow_up', $terbaru)
            ->select(
                'id_servis_unit',
                'tanggal_jadwal as tanggal_jadwal_fu',
                'status as status_follow_up',
                'catatan_hasil'
            );

        $query = DB::table('tr_servis_unit')
            ->join('tr_servis', 'tr_servis_unit.id_servis', '=', 'tr_servis.id_servis')
            ->join('ms_unit', 'tr_servis_unit.id_unit', '=', 'ms_unit.id_unit')
            ->join('ms_konsumen', 'tr_servis.id_konsumen', '=', 'ms_konsumen.id_konsumen')
            ->leftJoin('ms_teknisi', 'tr_servis.id_teknisi', '=', 'ms_teknisi.id_teknisi')
            ->leftJoinSub($followUp, 'fu', 'fu.id_servis_unit', '=', 'tr_servis_unit.id_servis_unit')
            ->select(
                'tr_servis.*',
                'tr_servis_unit.id_servis_unit',
                'tr_servis_unit.keluhan',
                'tr_servis_unit.kelengkapan',
                'tr_servis_unit.status',
                'tr_servis_unit.tanggal_estimasi_selesai',
                'tr_servis_unit.masa_garansi_hari',
                'tr_servis_unit.garansi_berakhir',
                'ms_unit.id_unit',
                'ms_unit.merek',
                'ms_unit.tipe_model',
                'ms_unit.garansi_brand',
                'ms_konsumen.id_konsumen',
                'ms_konsumen.nama',
                'ms_konsumen.no_whatsapp',
                'ms_konsumen.alamat',
                'ms_teknisi.nama_teknisi',
                'fu.tanggal_jadwal_fu',
                'fu.status_follow_up',
                'fu.catatan_hasil'
            )
            // Jenis unit: kalau "Lainnya", tampilkan nama yang diketik manual
            ->addSelect(DB::raw("CASE WHEN ms_unit.jenis_unit = 'Lainnya' AND ms_unit.jenis_unit_lainnya IS NOT NULL AND ms_unit.jenis_unit_lainnya <> '' THEN ms_unit.jenis_unit_lainnya ELSE ms_unit.jenis_unit END AS jenis_unit"))
            // Status garansi lama: "Aktif" jika garansi brand terisi
            ->addSelect(DB::raw("CASE WHEN ms_unit.garansi_brand IS NULL OR ms_unit.garansi_brand = '' OR ms_unit.garansi_brand = 'Tidak Bergaransi' THEN 'Tidak Bergaransi' ELSE 'Aktif' END AS status_garansi"))
            // Tanggal closing = riwayat status "Selesai" terakhir pada unit servis ini
            ->addSelect(DB::raw("CASE WHEN tr_servis_unit.status = 'Selesai' THEN (SELECT MAX(r.created_at) FROM tr_riwayat_status r WHERE r.id_servis_unit = tr_servis_unit.id_servis_unit AND r.status_baru = 'Selesai' AND (r.status_lama IS NULL OR r.status_lama <> 'Selesai')) END AS tanggal_closing"))
            // Penanda unit pertama dalam 1 nota (diskon nota hanya dihitung sekali)
            ->addSelect(DB::raw('(tr_servis_unit.id_servis_unit = (SELECT MIN(x.id_servis_unit) FROM tr_servis_unit x WHERE x.id_servis = tr_servis_unit.id_servis)) AS unit_pertama'))
            // Biaya per jenis dari rincian unit servis
            ->selectSub(
                fn ($q) => $q->from('tr_servis_detail')
                    ->whereColumn('tr_servis_detail.id_servis_unit', 'tr_servis_unit.id_servis_unit')
                    ->where('tr_servis_detail.jenis', 'Jasa')
                    ->selectRaw('COALESCE(SUM(tr_servis_detail.subtotal), 0)'),
                'biaya_jasa'
            )
            ->selectSub(
                fn ($q) => $q->from('tr_servis_detail')
                    ->whereColumn('tr_servis_detail.id_servis_unit', 'tr_servis_unit.id_servis_unit')
                    ->where('tr_servis_detail.jenis', 'Sparepart')
                    ->selectRaw('COALESCE(SUM(tr_servis_detail.subtotal), 0)'),
                'biaya_sparepart'
            )
            ->selectSub(
                fn ($q) => $q->from('tr_servis_detail')
                    ->whereColumn('tr_servis_detail.id_servis_unit', 'tr_servis_unit.id_servis_unit')
                    ->where('tr_servis_detail.jenis', 'Transport')
                    ->selectRaw('COALESCE(SUM(tr_servis_detail.subtotal), 0)'),
                'biaya_transport'
            );

        // Cabang (Magetan / Caruban / Lainnya)
        $cabang = $this->kolomCabang();
        if ($cabang && str_contains($cabang, 'ms_cabang.')) {
            $query->leftJoin('ms_cabang', 'tr_servis.id_cabang', '=', 'ms_cabang.id_cabang');
        }
        $query->addSelect(DB::raw(($cabang ?: 'NULL') . ' AS cabang'));

        // ===== Batas cabang akun: admin cabang hanya melihat cabangnya sendiri =====
        if ($idCabangAkun = $this->idCabangAkun()) {
            $query->where('tr_servis.id_cabang', $idCabangAkun);
        }

        // ===== Filter =====
        if (!empty($idKonsumen)) {
            $query->where('ms_konsumen.id_konsumen', $idKonsumen);
        }
        if ($filterCabang !== '' && $cabang) {
            $query->whereRaw("($cabang) = ?", [$filterCabang]);
        }
        if (!empty($dari)) {
            $query->whereDate('tr_servis.created_at', '>=', $dari);
        }
        if (!empty($sampai)) {
            $query->whereDate('tr_servis.created_at', '<=', $sampai);
        }
        if (!empty($filterBulan)) {
            $query->whereMonth('tr_servis.created_at', $filterBulan);
        }
        if (!empty($filterTahun)) {
            $query->whereYear('tr_servis.created_at', $filterTahun);
        }

        // ===== Pencarian =====
        if ($cari !== '') {
            $query->where(function ($q) use ($cari, $cabang) {
                $q->where('ms_konsumen.nama', 'like', "%{$cari}%")
                  ->orWhere('ms_konsumen.no_whatsapp', 'like', "%{$cari}%")
                  ->orWhere('ms_konsumen.alamat', 'like', "%{$cari}%")
                  ->orWhere('ms_unit.jenis_unit', 'like', "%{$cari}%")
                  ->orWhere('ms_unit.jenis_unit_lainnya', 'like', "%{$cari}%")
                  ->orWhere('ms_unit.merek', 'like', "%{$cari}%")
                  ->orWhere('ms_unit.tipe_model', 'like', "%{$cari}%")
                  ->orWhere('ms_teknisi.nama_teknisi', 'like', "%{$cari}%")
                  ->orWhere('tr_servis.no_tiket', 'like', "%{$cari}%")
                  ->orWhere('tr_servis.no_invoice', 'like', "%{$cari}%")
                  ->orWhere('tr_servis_unit.keluhan', 'like', "%{$cari}%");
                if ($cabang) {
                    $q->orWhereRaw("($cabang) LIKE ?", ["%{$cari}%"]);
                }
            });
        }

        // ===== Pengurutan =====
        switch ($urut) {
            case 'terlama':
                $query->orderBy('tr_servis.created_at', 'asc');
                break;
            case 'az':
                $query->orderBy('ms_konsumen.nama', 'asc')
                      ->orderBy('tr_servis.created_at', 'desc');
                break;
            case 'za':
                $query->orderBy('ms_konsumen.nama', 'desc')
                      ->orderBy('tr_servis.created_at', 'desc');
                break;
            default: // terbaru
                $query->orderBy('tr_servis.created_at', 'desc');
        }

        return $query;
    }



    /** Daftar nama cabang untuk dropdown filter (cabang master + yang pernah dipakai, termasuk isian "Lainnya"). */
    private function daftarCabang()
    {
        $kolom = $this->kolomCabang();
        if (!$kolom) {
            return collect();
        }

        $idCabangAkun = $this->idCabangAkun();

        $q = DB::table('tr_servis')
            ->when($idCabangAkun, fn ($x, $c) => $x->where('tr_servis.id_cabang', $c));
        if (str_contains($kolom, 'ms_cabang.')) {
            $q->leftJoin('ms_cabang', 'tr_servis.id_cabang', '=', 'ms_cabang.id_cabang');
        }
        $dariData = $q->selectRaw("DISTINCT ($kolom) AS cabang")->pluck('cabang');

        $master = (Schema::hasTable('ms_cabang') && Schema::hasColumn('ms_cabang', 'nama_cabang'))
            ? DB::table('ms_cabang')
                ->when($idCabangAkun, fn ($x, $c) => $x->where('id_cabang', $c))
                ->pluck('nama_cabang')
            : collect();

        $hasil = $master->merge($dariData)->filter(fn ($c) => trim((string) $c) !== '');
        if (Schema::hasColumn('tr_servis', 'cabang_lainnya')) {
            // "Lainnya" diganti nama aslinya yang diketik manual
            $hasil = $hasil->reject(fn ($c) => $c === 'Lainnya');
        }

        return $hasil->unique()->sort()->values();
    }

    /**
     * Singkatan 3 huruf untuk kode laporan.
     * Magetan = MGT, Caruban = CRB. Cabang lain yang ditambahkan (termasuk "Lainnya")
     * otomatis diambil dari 3 huruf pertama namanya, mis. "Ngawi" = NGW.
     * Kalau tabel ms_cabang punya kolom kode_cabang, kolom itu dipakai lebih dulu.
     */
    private function singkatCabang(string $nama): string
    {
        $peta = ['magetan' => 'MGT', 'caruban' => 'CRB', 'madiun' => 'MDN'];
        $kunci = strtolower(trim($nama));
        if (isset($peta[$kunci])) {
            return $peta[$kunci];
        }
        if (Schema::hasTable('ms_cabang') && Schema::hasColumn('ms_cabang', 'kode_cabang')) {
            $kode = DB::table('ms_cabang')->where('nama_cabang', $nama)->value('kode_cabang');
            if (!empty($kode)) {
                return strtoupper($kode);
            }
        }
        $huruf = preg_replace('/[^A-Za-z]/', '', $nama);
        return $huruf !== '' ? strtoupper(substr($huruf, 0, 3)) : 'XXX';
    }

    /**
     * Kode laporan, contoh: LAP-MGT-20261203 (satu cabang),
     * LAP-MGT-CRB-20261203 (dua cabang), LAP-ALL-20261203 (3 cabang atau lebih / tanpa data).
     */
    private function kodeLaporan($rows): array
    {
        $cabang = collect($rows)->pluck('cabang')->filter()->unique()->values();
        $singkatan = $cabang->map(fn ($c) => $this->singkatCabang($c))->unique()->values();

        $bagian = $singkatan->isEmpty() || $singkatan->count() > 2 ? 'ALL' : $singkatan->implode('-');
        $kode = 'LAP-' . $bagian . '-' . Carbon::now()->format('Ymd');
        $namaCabang = $cabang->isEmpty() ? 'Semua Cabang' : $cabang->implode(', ');

        return [$kode, $namaCabang];
    }

    /**
     * Teks periode berdasarkan TANGGAL REGISTRASI servis (bukan no tiket),
     * contoh: "30 Okt 2026 - 31 Okt 2026" atau "31 Okt 2026".
     */
    private function periodeLaporan($rows): string
    {
        $tgl = collect($rows)->pluck('created_at')->filter();
        if ($tgl->isEmpty()) {
            return Carbon::now()->translatedFormat('d M Y');
        }
        $min = Carbon::parse($tgl->min())->translatedFormat('d M Y');
        $max = Carbon::parse($tgl->max())->translatedFormat('d M Y');
        return $min === $max ? $min : "$min - $max";
    }

    /**
     * Data closing/pembayaran per unit servis.
     * Hasilnya disimpan di properti x_* supaya dipakai sama di web, PDF, dan Excel.
     * Diskon & total bayar di tr_servis berlaku per nota, jadi dipecah per unit
     * supaya nota berisi 2 unit atau lebih tidak terhitung dobel.
     */
    private function tambahDataClosing($item)
    {
        $item->x_perkiraan    = $item->tanggal_estimasi_selesai;
        $item->x_sparepart    = (float) $item->biaya_sparepart;
        $item->x_diskon       = $item->unit_pertama ? (float) $item->diskon : 0;
        $item->x_total_bayar  = (float) $item->biaya_jasa + (float) $item->biaya_sparepart
                              + (float) $item->biaya_transport - $item->x_diskon;
        $item->x_status_bayar = $item->status_pembayaran;
        $item->x_tgl_closing  = $item->tanggal_closing
            ?? ($item->status === 'Selesai' ? $item->updated_at : null);
        $item->x_garansi_hari   = $item->masa_garansi_hari;
        $item->x_garansi_sampai = $item->garansi_berakhir;

        return $item;
    }

    /** Rincian biaya (Keterangan, Qty, Harga, Total) tiap unit, urut Jasa - Sparepart - Transport */
    private function tambahRincian($rows)
    {
        $detail = DB::table('tr_servis_detail')
            ->whereIn('id_servis_unit', collect($rows)->pluck('id_servis_unit'))
            ->orderByRaw("FIELD(jenis, 'Jasa', 'Sparepart', 'Transport')")
            ->orderBy('id_detail')
            ->get()
            ->groupBy('id_servis_unit');

        foreach ($rows as $r) {
            $r->rincian = $detail->get($r->id_servis_unit, collect());
        }

        return $rows;
    }

    private function prosesRows($rows)
    {
        return $this->tambahRincian(collect($rows)->map(fn ($r) => $this->tambahDataClosing($r)));
    }

    /**
     * Halaman utama Laporan & Riwayat Servis
     */
    public function index(Request $request)
    {
        // Periode efektif (default = bulan ini kalau belum ada filter)
        ['dari' => $filterDari, 'sampai' => $filterSampai, 'bulan' => $filterBulan, 'tahun' => $filterTahun]
            = $this->periodeFilter($request);

        $idCabangAkun = $this->idCabangAkun();

        // Statistik (admin cabang hanya menghitung cabangnya)
        $totalKonsumen = DB::table('ms_konsumen')
            ->when($idCabangAkun, fn ($q, $c) => $q->where('id_cabang', $c))
            ->count();

        // Closing dihitung dari tanggal selesai, bukan tanggal registrasi
        $closingBulanIni = DB::table('tr_riwayat_status')
            ->where('status_baru', 'Selesai')
            ->where(fn ($q) => $q->whereNull('status_lama')->orWhere('status_lama', '<>', 'Selesai'))
            ->whereBetween('created_at', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
            ->when($idCabangAkun, function ($q, $c) {
                $q->whereIn('id_servis_unit', function ($s) use ($c) {
                    $s->select('tr_servis_unit.id_servis_unit')
                      ->from('tr_servis_unit')
                      ->join('tr_servis', 'tr_servis_unit.id_servis', '=', 'tr_servis.id_servis')
                      ->where('tr_servis.id_cabang', $c);
                });
            })
            ->distinct()
            ->count('id_servis_unit');

        // Garansi aktif = unit servis yang masa garansi servisnya belum berakhir
        $garansiAktif = DB::table('tr_servis_unit')
            ->whereNotNull('garansi_berakhir')
            ->whereDate('garansi_berakhir', '>=', Carbon::today()->toDateString())
            ->when($idCabangAkun, function ($q, $c) {
                $q->whereIn('id_servis', fn ($s) => $s->select('id_servis')->from('tr_servis')->where('id_cabang', $c));
            })
            ->count();

        $antreanPerawatan = 0;
        $followUpTerkirim = 0;
        try {
            // Lewat model FollowUp supaya ikut terfilter cabang
            $antreanPerawatan = \App\Models\FollowUp::where('status', 'Belum Dihubungi')->count();
            $followUpTerkirim = \App\Models\FollowUp::where('status', '!=', 'Belum Dihubungi')->count();
        } catch (\Exception $e) {}

        $totalUnitTahunIni = DB::table('tr_servis_unit')
            ->join('tr_servis', 'tr_servis_unit.id_servis', '=', 'tr_servis.id_servis')
            ->when($idCabangAkun, fn ($q, $c) => $q->where('tr_servis.id_cabang', $c))
            ->whereYear('tr_servis.created_at', date('Y'))
            ->count();

        // Pilihan tahun pada filter mengikuti data
        $daftarTahun = DB::table('tr_servis')
            ->when($idCabangAkun, fn ($q, $c) => $q->where('id_cabang', $c))
            ->selectRaw('YEAR(created_at) as th')->distinct()->pluck('th')
            ->push((int) date('Y'))->unique()->sortDesc()->values();

        $daftarCabang = $this->daftarCabang();
        $filterCabang = trim((string) $request->input('cabang'));

        $riwayatServis = $this->buildQuery($request)->paginate(10)->appends($request->all());
        $riwayatServis->getCollection()->transform(fn ($r) => $this->tambahDataClosing($r));
        $this->tambahRincian($riwayatServis->getCollection());

        return view('report.index', compact(
            'totalKonsumen', 'closingBulanIni', 'garansiAktif',
            'antreanPerawatan', 'followUpTerkirim', 'totalUnitTahunIni',
            'riwayatServis', 'filterDari', 'filterSampai', 'filterBulan', 'filterTahun', 'daftarTahun',
            'daftarCabang', 'filterCabang'
        ));
    }

    /** Query dasar log: riwayat status + servis + konsumen + unit + teknisi (terfilter cabang akun) */
    private function queryLog()
    {
        return DB::table('tr_riwayat_status as r')
            ->join('tr_servis_unit as su', 'su.id_servis_unit', '=', 'r.id_servis_unit')
            ->join('tr_servis as s', 's.id_servis', '=', 'su.id_servis')
            ->join('ms_konsumen as k', 'k.id_konsumen', '=', 's.id_konsumen')
            ->join('ms_unit as u', 'u.id_unit', '=', 'su.id_unit')
            ->leftJoin('ms_teknisi as t', 't.id_teknisi', '=', 's.id_teknisi')
            ->leftJoin('ms_pengguna as p', 'p.id_pengguna', '=', 'r.id_pengguna')
            ->when($this->idCabangAkun(), fn ($q, $c) => $q->where('s.id_cabang', $c))
            ->select(
                'r.id_riwayat', 'r.status_lama', 'r.status_baru', 'r.catatan', 'r.created_at',
                's.no_tiket', 's.no_invoice',
                'k.nama', 'k.no_whatsapp',
                'u.jenis_unit', 'u.jenis_unit_lainnya', 'u.merek',
                'su.keluhan',
                't.nama_teknisi',
                'p.nama as nama_petugas'
            );
    }

    /** Cek apakah satu baris log milik cabang akun (owner & marketing boleh semua) */
    private function bolehAksesRiwayat($idRiwayat): bool
    {
        return DB::table('tr_riwayat_status as r')
            ->join('tr_servis_unit as su', 'su.id_servis_unit', '=', 'r.id_servis_unit')
            ->join('tr_servis as s', 's.id_servis', '=', 'su.id_servis')
            ->where('r.id_riwayat', $idRiwayat)
            ->when($this->idCabangAkun(), fn ($q, $c) => $q->where('s.id_cabang', $c))
            ->exists();
    }

    public function kronologis(Request $request)
    {
        $keyword = trim((string) $request->query('keyword', ''));
        $status  = (string) $request->query('status', '');
        // Default: bulan berjalan. "semua" = tanpa filter bulan.
        $bulan   = (string) $request->query('bulan', now()->format('Y-m'));
        if ($bulan !== 'semua' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
            $bulan = now()->format('Y-m');
        }

        $rentang = null;
        if ($bulan !== 'semua') {
            $awal    = Carbon::createFromFormat('Y-m-d', $bulan . '-01')->startOfDay();
            $rentang = [$awal, $awal->copy()->endOfMonth()];
        }

        $query = $this->queryLog()
            ->when($rentang, fn ($q) => $q->whereBetween('r.created_at', $rentang))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $q->where(function ($w) use ($keyword) {
                    $w->where('k.nama', 'like', "%{$keyword}%")
                      ->orWhere('t.nama_teknisi', 'like', "%{$keyword}%")
                      ->orWhere('s.no_tiket', 'like', "%{$keyword}%");
                });
            })
            ->when($status === 'registrasi', fn ($q) => $q->whereNull('r.status_lama')->where('r.status_baru', 'Pending'))
            ->when($status === 'closing', function ($q) {
                $q->where('r.status_baru', 'Selesai')
                  ->where(fn ($w) => $w->whereNull('r.status_lama')->orWhere('r.status_lama', '<>', 'Selesai'));
            })
            ->when($status === 'proses', function ($q) {
                $q->whereNotNull('r.status_lama')
                  ->where(fn ($w) => $w->whereColumn('r.status_lama', 'r.status_baru')->orWhere('r.status_baru', 'Pending'));
            })
            ->orderByDesc('r.created_at')
            ->orderByDesc('r.id_riwayat');

        // Export PDF / Excel mengikuti filter yang sedang aktif
        $export = $request->query('export');
        if (in_array($export, ['pdf', 'excel'], true)) {
            $data = [
                'logs'    => $query->get(),
                'periode' => $rentang ? $rentang[0]->translatedFormat('F Y') : 'Semua Data',
                'mode'    => $export,
            ];

            if ($export === 'excel') {
                return response()
                    ->view('report.kronologis-export', $data)
                    ->header('Content-Type', 'application/vnd.ms-excel; charset=UTF-8')
                    ->header('Content-Disposition', 'attachment; filename="log-kronologis-' . $bulan . '.xls"');
            }

            return view('report.kronologis-export', $data);
        }

        $logs = $query->paginate(10)->withQueryString();

        // Angka timeline: dihitung per unit, berdasarkan tanggal masuk servis
        $unit = fn () => DB::table('tr_servis_unit as su')
            ->join('tr_servis as s', 's.id_servis', '=', 'su.id_servis')
            ->when($this->idCabangAkun(), fn ($q, $c) => $q->where('s.id_cabang', $c))
            ->when($rentang, fn ($q) => $q->whereBetween('s.tanggal_masuk', [
                $rentang[0]->toDateString(), $rentang[1]->toDateString(),
            ]));

        $ringkasan = [
            'registrasi' => $unit()->count(),
            'pengecekan' => $unit()->where('su.status', 'Pending')->count(),
            'tindakan'   => $unit()->whereExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('tr_servis_detail as d')
                  ->whereColumn('d.id_servis_unit', 'su.id_servis_unit');
            })->count(),
            'nota'       => $unit()->where('su.status', 'Selesai')
                ->whereNotNull('s.no_invoice')
                ->distinct()->count('s.id_servis'),
        ];

        // Pilihan bulan diambil dari data yang ada + bulan berjalan
        $daftarBulan = DB::table('tr_riwayat_status as r')
            ->join('tr_servis_unit as su', 'su.id_servis_unit', '=', 'r.id_servis_unit')
            ->join('tr_servis as s', 's.id_servis', '=', 'su.id_servis')
            ->when($this->idCabangAkun(), fn ($q, $c) => $q->where('s.id_cabang', $c))
            ->selectRaw("DATE_FORMAT(r.created_at, '%Y-%m') as ym")
            ->distinct()
            ->pluck('ym')
            ->push(now()->format('Y-m'))
            ->when($bulan !== 'semua', fn ($c) => $c->push($bulan))
            ->unique()
            ->sortDesc()
            ->values();

        // Pilihan tiket untuk form "Tambah Log"
        $daftarUnit = DB::table('tr_servis_unit as su')
            ->join('tr_servis as s', 's.id_servis', '=', 'su.id_servis')
            ->join('ms_konsumen as k', 'k.id_konsumen', '=', 's.id_konsumen')
            ->join('ms_unit as u', 'u.id_unit', '=', 'su.id_unit')
            ->when($this->idCabangAkun(), fn ($q, $c) => $q->where('s.id_cabang', $c))
            ->select('su.id_servis_unit', 'su.status', 's.no_tiket', 'k.nama', 'u.jenis_unit', 'u.jenis_unit_lainnya', 'u.merek')
            ->orderByDesc('su.id_servis_unit')
            ->limit(200)
            ->get();

        return view('report.kronologis', compact(
            'logs', 'ringkasan', 'daftarBulan', 'daftarUnit', 'keyword', 'status', 'bulan'
        ));
    }

    /** Tambah catatan manual. Status unit TIDAK diubah. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'id_servis_unit' => 'required|integer|exists:tr_servis_unit,id_servis_unit',
            'catatan'        => 'required|string|max:100',
        ]);

        // Admin cabang hanya boleh menambah log pada unit servis cabangnya
        $milikAkun = DB::table('tr_servis_unit as su')
            ->join('tr_servis as s', 's.id_servis', '=', 'su.id_servis')
            ->where('su.id_servis_unit', $data['id_servis_unit'])
            ->when($this->idCabangAkun(), fn ($q, $c) => $q->where('s.id_cabang', $c))
            ->exists();
        abort_unless($milikAkun, 404);

        $statusUnit = DB::table('tr_servis_unit')
            ->where('id_servis_unit', $data['id_servis_unit'])
            ->value('status');

        DB::table('tr_riwayat_status')->insert([
            'id_pengguna'    => auth()->id(),
            'id_servis_unit' => $data['id_servis_unit'],
            'status_lama'    => $statusUnit,
            'status_baru'    => $statusUnit,
            'catatan'        => $data['catatan'],
            'created_at'     => now(),
        ]);

        return back()->with('sukses_log', 'Log baru berhasil disimpan.');
    }

    public function update(Request $request, $id)
    {
        abort_unless($this->bolehAksesRiwayat($id), 404);

        $data = $request->validate(['catatan' => 'required|string|max:100']);

        DB::table('tr_riwayat_status')->where('id_riwayat', $id)->update($data);

        return back()->with('sukses_log', 'Log berhasil diperbarui.');
    }

    public function destroy($id)
    {
        abort_unless($this->bolehAksesRiwayat($id), 404);

        DB::table('tr_riwayat_status')->where('id_riwayat', $id)->delete();

        return back()->with('sukses_log', 'Log berhasil dihapus.');
    }

    public function exportDailyPdf(Request $request, $label = null)
    {
        $id_konsumen = $request->input('id_konsumen');

        $konsumen = null;
        if ($id_konsumen) {
            $konsumen = DB::table('ms_konsumen')
                ->where('id_konsumen', $id_konsumen)
                ->when($this->idCabangAkun(), fn ($q, $c) => $q->where('id_cabang', $c))
                ->first();
        }

        $riwayatServis = $this->prosesRows($this->buildQuery($request)->get());

        $periode = $this->periodeLaporan($riwayatServis);
        [$kodeLaporan, $namaCabang] = $this->kodeLaporan($riwayatServis);
        // Judul = nama file saat disimpan sebagai PDF (tanpa no tiket)
        $judulLaporan = $konsumen
            ? 'Laporan Servis ' . $konsumen->nama . ' - Registrasi ' . $periode
            : 'Laporan Rekapitulasi Servis - Registrasi ' . $periode;

        return view('report.pdf', compact('konsumen', 'riwayatServis', 'periode', 'judulLaporan', 'kodeLaporan', 'namaCabang'));
    }

    public function exportExcel(Request $request, $label = null)
    {
        $id_konsumen = $request->input('id_konsumen');

        $konsumen = null;
        if ($id_konsumen) {
            $konsumen = DB::table('ms_konsumen')
                ->where('id_konsumen', $id_konsumen)
                ->when($this->idCabangAkun(), fn ($q, $c) => $q->where('id_cabang', $c))
                ->first();
        }

        $riwayatServis = $this->prosesRows($this->buildQuery($request)->get());
        $periode = $this->periodeLaporan($riwayatServis);
        [$kodeLaporan, $namaCabang] = $this->kodeLaporan($riwayatServis);

        // Nama file berdasarkan tanggal registrasi (bukan no tiket)
        $periodeFile = str_replace([' - ', ' '], ['_sd_', '-'], $periode);
        $fileName = 'Laporan_Servis_Jawaratech_Registrasi_' . $periodeFile . '.xls';

        // Tampilan Excel dirender dari view report/excel.blade.php (lengkap dengan warna, lebar kolom, dan format Rp)
        $html = view('report.excel', compact('konsumen', 'riwayatServis', 'periode', 'kodeLaporan', 'namaCabang'))->render();

        return response($html, 200, [
            'Content-Type'        => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ]);
    }
}