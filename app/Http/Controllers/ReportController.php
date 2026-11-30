<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ReportController extends Controller
{
    /**
     * Tentukan periode efektif laporan.
     * - Tidak ada parameter filter sama sekali -> default HARI INI
     * - Ada dari/sampai (interval)             -> pakai interval, bulan & tahun diabaikan
     * - Selain itu                             -> pakai bulan/tahun seperti sebelumnya
     *
     * Catatan: parameter lama "tanggal" tetap dikenali (dianggap dari = sampai = tanggal itu),
     * jadi link lama tidak rusak.
     */
    private function periodeFilter(Request $request, bool $defaultTahun = false): array
    {
        // "Ada filter" hanya kalau ada yang benar-benar terisi. Parameter kosong
        // (misal ?dari=&sampai=&bulan=&tahun=) tetap jatuh ke default HARI INI.
        // Untuk menampilkan semua data, dipakai flag ?semua=1 (tombol "Semua Data").
        $adaFilter = $request->filled('tanggal') || $request->filled('dari') || $request->filled('sampai')
            || $request->filled('bulan') || $request->filled('tahun');
        $semua = $request->boolean('semua');

        $dari   = $request->input('dari')   ?: $request->input('tanggal');
        $sampai = $request->input('sampai') ?: $request->input('tanggal');
        $bulan  = $request->input('bulan');
        $tahun  = $request->input('tahun');

        // Pertama kali dibuka tanpa filter -> hari ini
        if (!$adaFilter && !$semua) {
            $dari = $sampai = Carbon::today()->toDateString();
        }

        // Kalau interval dipakai, bulan/tahun dikosongkan supaya tidak bentrok
        if ($dari || $sampai) {
            $bulan = $tahun = null;
        } elseif ($defaultTahun && !$tahun && !$bulan && !$adaFilter && !$semua) {
            $tahun = date('Y');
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
     * Query dasar yang dipakai bersama oleh tampilan web, PDF, dan Excel.
     * Satu baris = satu unit servis, lengkap dengan konsumen, teknisi, rincian biaya,
     * dan follow-up terakhir untuk unit servis tersebut (tanpa membuat baris dobel).
     *
     * Mendukung:
     *  - filter periode : dari & sampai (interval), bulan, tahun
     *    (tanpa filter apa pun = hari ini)
     *  - filter konsumen: id_konsumen
     *  - pencarian      : cari
     *  - pengurutan     : urut = terbaru | terlama | az | za
     */
    private function buildQuery(Request $request, bool $defaultTahun = false)
    {
        ['dari' => $dari, 'sampai' => $sampai, 'bulan' => $filterBulan, 'tahun' => $filterTahun]
            = $this->periodeFilter($request, $defaultTahun);

        $idKonsumen = $request->input('id_konsumen');
        $cari       = trim((string) $request->input('cari'));
        $urut       = $request->input('urut', 'terbaru');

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
            ->addSelect(DB::raw("CASE WHEN tr_servis_unit.status = 'Selesai' THEN (SELECT MAX(r.created_at) FROM tr_riwayat_status r WHERE r.id_servis_unit = tr_servis_unit.id_servis_unit AND r.status_baru = 'Selesai') END AS tanggal_closing"))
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

        // ===== Filter =====
        if (!empty($idKonsumen)) {
            $query->where('ms_konsumen.id_konsumen', $idKonsumen);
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
            $query->where(function ($q) use ($cari) {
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
     * Ambil data closing/pembayaran (total bayar, status bayar, masa garansi, tgl closing)
     * dari kolom hasil query. Beberapa kemungkinan nama kolom dicoba berurutan.
     * Hasilnya disimpan di properti x_* supaya dipakai sama di web, PDF, dan Excel.
     */
    private function tambahDataClosing($item)
    {
        $keys = array_keys(get_object_vars($item));

        // Cari kolom: nama persis dulu, kalau tidak ada cari yang mengandung kata kunci.
        $find = function (array $exact, array $groups = [], array $exclude = []) use ($item, $keys) {
            foreach ($exact as $n) {
                if (isset($item->$n) && $item->$n !== '') {
                    return $item->$n;
                }
            }
            foreach ($groups as $words) {
                foreach ($keys as $k) {
                    $lk = strtolower($k);
                    if (in_array($lk, $exclude, true)) continue;
                    $ok = true;
                    foreach ($words as $w) {
                        if (strpos($lk, $w) === false) { $ok = false; break; }
                    }
                    if ($ok && isset($item->$k) && $item->$k !== '') {
                        return $item->$k;
                    }
                }
            }
            return null;
        };

        $skipGaransi = ['status_garansi', 'garansi_brand'];

        // Perkiraan selesai (bisa tanggal, bisa jumlah hari)
        $perkiraan = $find(
            ['perkiraan_selesai', 'estimasi_selesai', 'tanggal_estimasi', 'tanggal_estimasi_selesai', 'tgl_perkiraan_selesai'],
            [['perkiraan'], ['estimasi'], ['target', 'selesai']],
            ['status']
        );
        if ($perkiraan !== null && is_numeric($perkiraan) && (int) $perkiraan <= 365) {
            $basis = $item->tanggal_masuk ?? $item->created_at ?? null;
            $perkiraan = $basis ? Carbon::parse($basis)->addDays((int) $perkiraan)->toDateString() : null;
        }
        $item->x_perkiraan = $perkiraan;

        // Biaya
        $item->x_sparepart = $find(['biaya_sparepart', 'biaya_spare_part', 'sparepart', 'biaya_part'], [['sparepart'], ['spare'], ['part']]);
        $item->x_diskon    = $find(['diskon', 'potongan', 'discount'], [['diskon'], ['potongan'], ['discount']]);
        $total = $find(['total_bayar', 'total_biaya', 'grand_total', 'total_tagihan', 'total'], [['total', 'bayar'], ['total']]);
        if ($total === null && isset($item->biaya_jasa)) {
            $total = (float) $item->biaya_jasa + (float) ($item->x_sparepart ?? 0) - (float) ($item->x_diskon ?? 0);
        }
        $item->x_total_bayar  = $total;

        $item->x_status_bayar = $find(['status_pembayaran', 'status_bayar', 'payment_status'], [['status', 'bayar'], ['status', 'pembayaran'], ['payment']]);

        $item->x_tgl_closing = $find(['tanggal_closing', 'tgl_closing', 'closed_at', 'tanggal_selesai'], [['closing'], ['tgl', 'selesai']]);
        if ($item->x_tgl_closing === null && ($item->status ?? '') === 'Selesai') {
            $item->x_tgl_closing = $item->updated_at ?? null;
        }

        // Garansi
        $item->x_garansi_hari = $find(
            ['garansi_hari', 'masa_garansi', 'masa_garansi_hari', 'durasi_garansi', 'lama_garansi'],
            [['garansi', 'hari'], ['masa', 'garansi'], ['durasi', 'garansi'], ['lama', 'garansi'], ['garansi']],
            $skipGaransi
        );
        $item->x_garansi_sampai = $find(
            ['garansi_sampai', 'garansi_berlaku_hingga', 'tanggal_garansi_berakhir', 'tanggal_garansi_akhir', 'garansi_berakhir'],
            [['garansi', 'sampai'], ['garansi', 'berakhir'], ['garansi', 'hingga'], ['garansi', 'akhir'], ['garansi', 'tgl'], ['garansi', 'tanggal']],
            $skipGaransi
        );
        // Kalau yang ketemu di kolom "hari" ternyata berupa tanggal, pindahkan
        if ($item->x_garansi_sampai === null && $item->x_garansi_hari !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $item->x_garansi_hari)) {
            $item->x_garansi_sampai = $item->x_garansi_hari;
            $item->x_garansi_hari = null;
        }
        if ($item->x_garansi_sampai === null && $item->x_garansi_hari !== null && $item->x_tgl_closing !== null) {
            $hari = (int) preg_replace('/\D/', '', (string) $item->x_garansi_hari);
            if ($hari > 0) {
                $item->x_garansi_sampai = Carbon::parse($item->x_tgl_closing)->addDays($hari)->toDateString();
            }
        }
        return $item;
    }

    private function prosesRows($rows)
    {
        return collect($rows)->map(fn ($r) => $this->tambahDataClosing($r));
    }

    /**
     * Halaman utama Laporan & Riwayat Servis
     */
    public function index(Request $request)
    {
        // Periode efektif (default = hari ini kalau belum ada filter)
        ['dari' => $filterDari, 'sampai' => $filterSampai, 'bulan' => $filterBulan, 'tahun' => $filterTahun]
            = $this->periodeFilter($request, true);

        // Statistik
        $totalKonsumen = DB::table('ms_konsumen')->count();

        $closingBulanIni = DB::table('tr_servis_unit')
            ->join('tr_servis', 'tr_servis_unit.id_servis', '=', 'tr_servis.id_servis')
            ->where('tr_servis_unit.status', 'Selesai')
            ->whereMonth('tr_servis.created_at', date('m'))
            ->whereYear('tr_servis.created_at', date('Y'))
            ->count();

        // Garansi aktif = unit servis yang masa garansi servisnya belum berakhir
        $garansiAktif = DB::table('tr_servis_unit')
            ->whereNotNull('garansi_berakhir')
            ->whereDate('garansi_berakhir', '>=', Carbon::today()->toDateString())
            ->count();

        $antreanPerawatan = 0;
        $followUpTerkirim = 0;
        try {
            $antreanPerawatan = DB::table('tr_follow_up')->where('status', 'Belum Dihubungi')->count();
            $followUpTerkirim = DB::table('tr_follow_up')->where('status', '!=', 'Belum Dihubungi')->count();
        } catch (\Exception $e) {}

        $totalUnitTahunIni = DB::table('tr_servis_unit')
            ->join('tr_servis', 'tr_servis_unit.id_servis', '=', 'tr_servis.id_servis')
            ->whereYear('tr_servis.created_at', date('Y'))
            ->count();

        // Diagnosa: buka /report?debug=1 untuk melihat nama kolom yang tersedia
        if ($request->has('debug')) {
            $contoh = $this->buildQuery($request, true)->first();
            $tabel = [];
            try { $tabel = array_map(fn ($t) => array_values((array) $t)[0], DB::select('SHOW TABLES')); } catch (\Exception $e) {}
            dd([
                'kolom_baris_laporan' => $contoh ? array_keys(get_object_vars($contoh)) : [],
                'contoh_nilai'        => $contoh,
                'semua_tabel'         => $tabel,
            ]);
        }

        $riwayatServis = $this->buildQuery($request, true)->paginate(10)->appends($request->all());
        $riwayatServis->getCollection()->transform(fn ($r) => $this->tambahDataClosing($r));

        return view('report.index', compact(
            'totalKonsumen', 'closingBulanIni', 'garansiAktif',
            'antreanPerawatan', 'followUpTerkirim', 'totalUnitTahunIni',
            'riwayatServis', 'filterDari', 'filterSampai', 'filterBulan', 'filterTahun'
        ));
    }

    public function kronologis(Request $request)
    {
        return view('report.kronologis');
    }

    public function exportDailyPdf(Request $request, $label = null)
    {
        $id_konsumen = $request->input('id_konsumen');

        $konsumen = null;
        if ($id_konsumen) {
            $konsumen = DB::table('ms_konsumen')->where('id_konsumen', $id_konsumen)->first();
        }

        $riwayatServis = $this->prosesRows($this->buildQuery($request)->get());

        $periode = $this->periodeLaporan($riwayatServis);
        // Judul = nama file saat disimpan sebagai PDF (tanpa no tiket)
        $judulLaporan = $konsumen
            ? 'Laporan Servis ' . $konsumen->nama . ' - Registrasi ' . $periode
            : 'Laporan Rekapitulasi Servis - Registrasi ' . $periode;

        return view('report.pdf', compact('konsumen', 'riwayatServis', 'periode', 'judulLaporan'));
    }

    public function exportExcel(Request $request, $label = null)
    {
        $id_konsumen = $request->input('id_konsumen');

        $konsumen = null;
        if ($id_konsumen) {
            $konsumen = DB::table('ms_konsumen')->where('id_konsumen', $id_konsumen)->first();
        }

        $riwayatServis = $this->prosesRows($this->buildQuery($request)->get());
        $periode = $this->periodeLaporan($riwayatServis);

        // Nama file berdasarkan tanggal registrasi (bukan no tiket)
        $periodeFile = str_replace([' - ', ' '], ['_sd_', '-'], $periode);
        $fileName = 'Laporan_Servis_Jawaratech_Registrasi_' . $periodeFile . '.xls';

        // Tampilan Excel dirender dari view report/excel.blade.php (lengkap dengan warna, lebar kolom, dan format Rp)
        $html = view('report.excel', compact('konsumen', 'riwayatServis', 'periode'))->render();

        return response($html, 200, [
            'Content-Type'        => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ]);
    }
}