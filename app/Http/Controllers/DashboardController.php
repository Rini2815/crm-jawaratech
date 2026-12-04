<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        $bulanIni = now()->month;
        $tahunIni = now()->year;

        // Admin cabang hanya melihat angka cabangnya. Owner & marketing (id_cabang kosong) melihat semua.
        $idCabang = auth()->user()->id_cabang;

        // Nama jenis unit: kalau "Lainnya", pakai nama yang diketik manual
        $namaJenis = "CASE WHEN ms_unit.jenis_unit = 'Lainnya' AND ms_unit.jenis_unit_lainnya IS NOT NULL AND ms_unit.jenis_unit_lainnya <> '' THEN ms_unit.jenis_unit_lainnya ELSE ms_unit.jenis_unit END";

        // Query dasar: unit servis -> header servis -> unit (sudah terfilter cabang)
        $unitServis = fn () => DB::table('tr_servis_unit')
            ->join('tr_servis', 'tr_servis_unit.id_servis', '=', 'tr_servis.id_servis')
            ->join('ms_unit', 'tr_servis_unit.id_unit', '=', 'ms_unit.id_unit')
            ->when($idCabang, fn ($q, $c) => $q->where('tr_servis.id_cabang', $c));

        // 1. Angka untuk Kartu Statistik (dihitung per unit)
        $totalKonsumen = DB::table('ms_konsumen')
            ->when($idCabang, fn ($q, $c) => $q->where('id_cabang', $c))
            ->count();
        $servisMasuk = $unitServis()->count();
        $servisSelesai = $unitServis()->where('tr_servis_unit.status', 'Selesai')->count();
        $jadwalPerawatan = DB::table('tr_follow_up')
            ->join('ms_unit', 'tr_follow_up.id_unit', '=', 'ms_unit.id_unit')
            ->join('ms_konsumen', 'ms_unit.id_konsumen', '=', 'ms_konsumen.id_konsumen')
            ->when($idCabang, fn ($q, $c) => $q->where('ms_konsumen.id_cabang', $c))
            ->where('tr_follow_up.status', 'Belum Dihubungi')
            ->count();

        // 2. Data Tabel Antrean (tr_servis_unit -> tr_servis -> ms_konsumen, dan -> ms_unit)
        $antreanTerbaru = DB::table('tr_servis_unit')
            ->join('tr_servis', 'tr_servis_unit.id_servis', '=', 'tr_servis.id_servis')
            ->join('ms_unit', 'tr_servis_unit.id_unit', '=', 'ms_unit.id_unit')
            ->join('ms_konsumen', 'tr_servis.id_konsumen', '=', 'ms_konsumen.id_konsumen')
            ->when($idCabang, fn ($q, $c) => $q->where('tr_servis.id_cabang', $c))
            ->select('ms_konsumen.nama', 'tr_servis_unit.status')
            ->selectRaw($namaJenis . ' AS jenis_unit')
            ->orderByDesc('tr_servis_unit.id_servis_unit')
            ->limit(5)
            ->get();

        // 3. Data Chart Bar (Kategori Unit Servis yang masuk) -> BULAN INI
        $dataUnitBulan = $unitServis()
            ->whereMonth('tr_servis.tanggal_masuk', $bulanIni)
            ->whereYear('tr_servis.tanggal_masuk', $tahunIni)
            ->select('ms_unit.jenis_unit', DB::raw('count(tr_servis_unit.id_servis_unit) as total'))
            ->groupBy('ms_unit.jenis_unit')
            ->pluck('total', 'jenis_unit')
            ->toArray();

        $chartKeluhan = [
            'AC' => $dataUnitBulan['AC'] ?? 0,
            'Mesin Cuci' => $dataUnitBulan['Mesin Cuci'] ?? 0,
            'Dispenser' => $dataUnitBulan['Dispenser'] ?? 0,
            'Water Heater' => $dataUnitBulan['Water Heater'] ?? 0,
        ];

        // 4. Data Chart Pie (Proporsi Status Servis)
        //    Status sekarang hanya 'Pending' dan 'Selesai'.
        //    'Pending' ditampilkan di bagian "Pengecekan", 'Menunggu' selalu 0.
        $statusSelesai = $unitServis()->where('tr_servis_unit.status', 'Selesai')->count();
        $statusPengecekan = $unitServis()->where('tr_servis_unit.status', 'Pending')->count();
        $statusMenunggu = 0;

        // 5. Data List Pengingat Servis Berkala (tr_follow_up -> ms_unit -> ms_konsumen)
        $listPengingat = DB::table('tr_follow_up')
            ->join('ms_unit', 'tr_follow_up.id_unit', '=', 'ms_unit.id_unit')
            ->join('ms_konsumen', 'ms_unit.id_konsumen', '=', 'ms_konsumen.id_konsumen')
            ->when($idCabang, fn ($q, $c) => $q->where('ms_konsumen.id_cabang', $c))
            ->where('tr_follow_up.status', 'Belum Dihubungi')
            ->select('ms_konsumen.nama', 'ms_konsumen.no_whatsapp', 'tr_follow_up.kategori')
            ->selectRaw($namaJenis . ' AS jenis_unit')
            ->orderBy('tr_follow_up.tanggal_jadwal', 'asc')
            ->limit(3)
            ->get();

        // 6. Persentase Informasi Layanan -> TAHUN INI
        $dataUnitTahun = $unitServis()
            ->whereYear('tr_servis.tanggal_masuk', $tahunIni)
            ->select('ms_unit.jenis_unit', DB::raw('count(tr_servis_unit.id_servis_unit) as total'))
            ->groupBy('ms_unit.jenis_unit')
            ->pluck('total', 'jenis_unit')
            ->toArray();

        $totalServisTahun = array_sum($dataUnitTahun);

        $hitungPersen = function ($jenis) use ($dataUnitTahun, $totalServisTahun) {
            return $totalServisTahun > 0
                ? round((($dataUnitTahun[$jenis] ?? 0) / $totalServisTahun) * 100)
                : 0;
        };

        $persenAC = $hitungPersen('AC');
        $persenMC = $hitungPersen('Mesin Cuci');
        $persenDS = $hitungPersen('Dispenser');
        $persenWH = $hitungPersen('Water Heater');

        // Menyiapkan raw data untuk ditampilkan di view (angka unit tahunan)
        $unitTahunan = [
            'AC' => $dataUnitTahun['AC'] ?? 0,
            'Mesin Cuci' => $dataUnitTahun['Mesin Cuci'] ?? 0,
            'Dispenser' => $dataUnitTahun['Dispenser'] ?? 0,
            'Water Heater' => $dataUnitTahun['Water Heater'] ?? 0,
        ];

        return view('service-jobs.dashboard', compact(
            'totalKonsumen',
            'servisMasuk',
            'servisSelesai',
            'jadwalPerawatan',
            'antreanTerbaru',
            'chartKeluhan',
            'statusSelesai',
            'statusPengecekan',
            'statusMenunggu',
            'listPengingat',
            'persenAC',
            'persenMC',
            'persenDS',
            'persenWH',
            'unitTahunan'
        ));
    }
}