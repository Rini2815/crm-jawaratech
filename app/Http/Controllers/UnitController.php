<?php

namespace App\Http\Controllers;

use App\Models\Konsumen;
use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UnitController extends Controller
{
    private const JENIS_UNIT = ['AC', 'Dispenser', 'Water Heater', 'Mesin Cuci'];

    public function index(Request $request)
    {
        $query = Unit::with('konsumen');

        // Pencarian: pemilik, no. WhatsApp, jenis, merek, dan tipe/model
        if ($request->filled('search')) {
            $kata = trim($request->search);
            $query->where(function ($q) use ($kata) {
                $q->where('merek', 'like', "%{$kata}%")
                  ->orWhere('jenis_unit', 'like', "%{$kata}%")
                  ->orWhere('tipe_model', 'like', "%{$kata}%")
                  ->orWhereHas('konsumen', function ($k) use ($kata) {
                      $k->where('nama', 'like', "%{$kata}%")
                        ->orWhere('no_whatsapp', 'like', "%{$kata}%");
                  });
            });
        }

        // Filter jenis unit
        if ($request->filled('jenis_unit') && in_array($request->jenis_unit, self::JENIS_UNIT, true)) {
            $query->where('jenis_unit', $request->jenis_unit);
        }

        // Filter status garansi
        if ($request->filled('status_garansi') && in_array($request->status_garansi, ['Aktif', 'Tidak Bergaransi'], true)) {
            $query->where('status_garansi', $request->status_garansi);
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

        // Pilihan urutan: terbaru (default), terlama, abjad (A-Z), abjad_desc (Z-A)
        $urut = $request->query('urut', 'terbaru');
        if (!in_array($urut, ['terbaru', 'terlama', 'abjad', 'abjad_desc'], true)) {
            $urut = 'terbaru';
        }

        if ($urut === 'terlama') {
            $query->orderBy('tanggal_masuk')->orderBy('id_unit');
        } else {
            // terbaru (juga dipakai sebagai urutan dasar untuk pilihan abjad)
            $query->orderByDesc('tanggal_masuk')->orderByDesc('id_unit');
        }

        $unit = $query->get();

        // Urut abjad berdasarkan nama pemilik (nama berasal dari relasi, jadi diurutkan di sini)
        if ($urut === 'abjad') {
            $unit = $unit->sortBy(fn ($u) => mb_strtolower($u->konsumen->nama ?? ''))->values();
        } elseif ($urut === 'abjad_desc') {
            $unit = $unit->sortByDesc(fn ($u) => mb_strtolower($u->konsumen->nama ?? ''))->values();
        }

        $konsumen = Konsumen::orderBy('nama')->get();

        // Kartu statistik: dihitung dari seluruh unit (tidak terpengaruh pencarian/filter)
        $perJenis        = Unit::select('jenis_unit', DB::raw('COUNT(*) as total'))
                               ->groupBy('jenis_unit')
                               ->pluck('total', 'jenis_unit');
        $totalUnit       = (int) $perJenis->sum();
        $unitAC          = (int) ($perJenis['AC'] ?? 0);
        $unitDispenser   = (int) ($perJenis['Dispenser'] ?? 0);
        $unitWaterHeater = (int) ($perJenis['Water Heater'] ?? 0);
        $unitMesinCuci   = (int) ($perJenis['Mesin Cuci'] ?? 0);

        return view('service-jobs.index', compact(
            'unit', 'konsumen', 'totalUnit', 'unitAC', 'unitDispenser', 'unitWaterHeater', 'unitMesinCuci', 'urut'
        ));
    }

    public function create()
    {
        $konsumen = Konsumen::orderBy('nama')->get();

        return view('service-jobs.create', compact('konsumen'));
    }

    public function store(Request $request)
    {
        $request->validate(array_merge([
            'konsumen_id' => 'required|exists:ms_konsumen,id_konsumen',
        ], $this->aturan()), $this->pesan());

        Unit::create([
            'id_konsumen'    => $request->konsumen_id,
            'jenis_unit'     => $request->jenis_unit,
            'merek'          => $request->merek,
            'tipe_model'     => $request->tipe,
            'tanggal_masuk'  => $request->tgl_masuk,
            'interval_bulan' => $request->interval_bulan,
            'status_garansi' => $request->status_garansi,
        ]);

        return redirect()->route('service-jobs.index')->with('success', 'Data unit servis berhasil ditambahkan.');
    }

    public function edit($id)
    {
        $unit = Unit::with('konsumen')->findOrFail($id);

        return view('service-jobs.edit', compact('unit'));
    }

    public function update(Request $request, $id)
    {
        $unit = Unit::findOrFail($id);

        $request->validate($this->aturan(), $this->pesan());

        // Pemilik unit tidak diubah (di form hanya tampil read-only)
        $unit->update([
            'jenis_unit'     => $request->jenis_unit,
            'merek'          => $request->merek,
            'tipe_model'     => $request->tipe,
            'tanggal_masuk'  => $request->tgl_masuk,
            'interval_bulan' => $request->interval_bulan,
            'status_garansi' => $request->status_garansi,
        ]);

        return redirect()->route('service-jobs.index')->with('success', 'Data unit servis berhasil diperbarui.');
    }

    public function destroy($id)
    {
        $unit = Unit::findOrFail($id);

        // tr_servis & tr_follow_up mengacu ke ms_unit tanpa cascade
        $adaServis   = DB::table('tr_servis')->where('id_unit', $unit->id_unit)->exists();
        $adaFollowUp = DB::table('tr_follow_up')->where('id_unit', $unit->id_unit)->exists();

        if ($adaServis || $adaFollowUp) {
            return redirect()->route('service-jobs.index')
                ->with('error', 'Unit tidak bisa dihapus karena sudah memiliki riwayat servis atau follow-up.');
        }

        $unit->delete();

        return redirect()->route('service-jobs.index')->with('success', 'Data unit servis berhasil dihapus.');
    }

    private function aturan(): array
    {
        return [
            'jenis_unit'     => 'required|in:AC,Dispenser,Water Heater,Mesin Cuci',
            'merek'          => 'required|string|max:20',
            'tipe'           => 'required|string|max:45',
            'tgl_masuk'      => 'required|date',
            'interval_bulan' => 'required|integer|min:1|max:60',
            'status_garansi' => 'required|in:Aktif,Tidak Bergaransi',
        ];
    }

    private function pesan(): array
    {
        return [
            'konsumen_id.required'    => 'Pemilik unit wajib dipilih.',
            'konsumen_id.exists'      => 'Konsumen yang dipilih tidak ditemukan.',
            'jenis_unit.required'     => 'Jenis unit wajib dipilih.',
            'jenis_unit.in'           => 'Jenis unit tidak valid.',
            'merek.required'          => 'Merek unit wajib diisi.',
            'merek.max'               => 'Merek maksimal 20 karakter.',
            'tipe.required'           => 'Model / tipe wajib diisi.',
            'tipe.max'                => 'Model / tipe maksimal 45 karakter.',
            'tgl_masuk.required'      => 'Tanggal wajib diisi.',
            'tgl_masuk.date'          => 'Format tanggal tidak valid.',
            'interval_bulan.required' => 'Interval perawatan wajib diisi.',
            'interval_bulan.integer'  => 'Interval perawatan harus berupa angka bulat.',
            'interval_bulan.min'      => 'Interval perawatan minimal 1 bulan.',
            'interval_bulan.max'      => 'Interval perawatan maksimal 60 bulan.',
            'status_garansi.required' => 'Status garansi wajib dipilih.',
            'status_garansi.in'       => 'Status garansi tidak valid.',
        ];
    }
}