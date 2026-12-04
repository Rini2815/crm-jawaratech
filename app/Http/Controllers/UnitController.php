<?php

namespace App\Http\Controllers;

use App\Models\Konsumen;
use App\Models\Unit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UnitController extends Controller
{
    private const JENIS_UNIT = ['AC', 'Dispenser', 'Water Heater', 'Mesin Cuci', 'Lainnya'];

    public function index(Request $request)
    {
        $query = Unit::with('konsumen');

        // Pencarian: pemilik, no. WhatsApp, jenis, merek, dan tipe/model
        if ($request->filled('search')) {
            $kata = trim($request->search);
            $query->where(function ($q) use ($kata) {
                $q->where('merek', 'like', "%{$kata}%")
                  ->orWhere('jenis_unit', 'like', "%{$kata}%")
                  ->orWhere('jenis_unit_lainnya', 'like', "%{$kata}%")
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

        // Filter status garansi: "Aktif" = garansi brand terisi
        if ($request->filled('status_garansi') && in_array($request->status_garansi, ['Aktif', 'Tidak Bergaransi'], true)) {
            if ($request->status_garansi === 'Aktif') {
                $query->whereNotNull('garansi_brand')
                      ->where('garansi_brand', '!=', '')
                      ->where('garansi_brand', '!=', 'Tidak Bergaransi');
            } else {
                $query->where(function ($q) {
                    $q->whereNull('garansi_brand')
                      ->orWhere('garansi_brand', '')
                      ->orWhere('garansi_brand', 'Tidak Bergaransi');
                });
            }
        }

        // Filter periode berdasarkan tanggal masuk unit (hari ini, minggu ini, bulan ini, tahun ini)
        if ($request->filled('periode')) {
            $sekarang = now();

            switch ($request->periode) {
                case 'hari_ini':
                    $query->whereDate('created_at', $sekarang->toDateString());
                    break;
                case 'minggu_ini':
                    $query->whereBetween('created_at', [
                        $sekarang->copy()->startOfWeek()->toDateTimeString(),
                        $sekarang->copy()->endOfWeek()->toDateTimeString(),
                    ]);
                    break;
                case 'bulan_ini':
                    $query->whereYear('created_at', $sekarang->year)
                          ->whereMonth('created_at', $sekarang->month);
                    break;
                case 'tahun_ini':
                    $query->whereYear('created_at', $sekarang->year);
                    break;
            }
        }

        // Pilihan urutan: terbaru (default), terlama, abjad (A-Z), abjad_desc (Z-A)
        $urut = $request->query('urut', 'terbaru');
        if (!in_array($urut, ['terbaru', 'terlama', 'abjad', 'abjad_desc'], true)) {
            $urut = 'terbaru';
        }

        if ($urut === 'terlama') {
            $query->orderBy('created_at')->orderBy('id_unit');
        } else {
            // terbaru (juga dipakai sebagai urutan dasar untuk pilihan abjad)
            $query->orderByDesc('created_at')->orderByDesc('id_unit');
        }

        // Admin cabang hanya melihat unit milik konsumen cabangnya (diatur oleh scope di model Unit)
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
            // Pemilik unit dicek lewat model Konsumen (ikut scope cabang), bukan langsung ke tabel,
            // supaya admin cabang tidak bisa memakai id konsumen milik cabang lain
            'konsumen_id' => [
                'required',
                function ($atribut, $nilai, $gagal) {
                    if (!Konsumen::where('id_konsumen', $nilai)->exists()) {
                        $gagal('Konsumen yang dipilih tidak ditemukan.');
                    }
                },
            ],
        ], $this->aturan()), $this->pesan());

        $lainnya = $request->jenis_unit === 'Lainnya';

        $unit = new Unit([
            'id_konsumen'        => $request->konsumen_id,
            'jenis_unit'         => $request->jenis_unit,
            'jenis_unit_lainnya' => $lainnya ? trim((string) $request->jenis_unit_lainnya) : null,
            'merek'              => $request->merek,
            'tipe_model'         => $request->tipe,
            // Jenis "Lainnya": interval diisi manual oleh pengguna (0 = tanpa jadwal berkala)
            'interval_bulan'     => (int) $request->interval_bulan,
            'garansi_brand'      => $this->nilaiGaransi($request, null),
        ]);

        // Tanggal masuk servis mengikuti tanggal yang dipilih di form (bukan otomatis hari ini)
        if ($tanggal = $this->tanggalMasuk($request, now())) {
            $unit->created_at = $tanggal;
        }

        $unit->save();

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

        $lainnya = $request->jenis_unit === 'Lainnya';

        // Tanggal masuk servis mengikuti tanggal yang dipilih di form (jam aslinya dipertahankan)
        if ($tanggal = $this->tanggalMasuk($request, $unit->created_at)) {
            $unit->created_at = $tanggal;
        }

        // Pemilik unit tidak diubah (di form hanya tampil read-only)
        $unit->update([
            'jenis_unit'         => $request->jenis_unit,
            'jenis_unit_lainnya' => $lainnya ? trim((string) $request->jenis_unit_lainnya) : null,
            'merek'              => $request->merek,
            'tipe_model'         => $request->tipe,
            'interval_bulan'     => (int) $request->interval_bulan,
            'garansi_brand'      => $this->nilaiGaransi($request, $unit),
        ]);

        return redirect()->route('service-jobs.index')->with('success', 'Data unit servis berhasil diperbarui.');
    }

    public function destroy($id)
    {
        $unit = Unit::findOrFail($id);

        // tr_servis_unit & tr_follow_up mengacu ke ms_unit
        $adaServis   = DB::table('tr_servis_unit')->where('id_unit', $unit->id_unit)->exists();
        $adaFollowUp = DB::table('tr_follow_up')->where('id_unit', $unit->id_unit)->exists();

        if ($adaServis || $adaFollowUp) {
            return redirect()->route('service-jobs.index')
                ->with('error', 'Unit tidak bisa dihapus karena sudah memiliki riwayat servis atau follow-up.');
        }

        $unit->delete();

        return redirect()->route('service-jobs.index')->with('success', 'Data unit servis berhasil dihapus.');
    }

    /**
     * Tanggal masuk servis dari form (tgl_masuk), disimpan di kolom created_at.
     * Jam diambil dari $jam supaya urutan unit di hari yang sama tetap terjaga.
     * Mengembalikan null kalau tanggal tidak diisi (tanggal lama tidak diubah).
     */
    private function tanggalMasuk(Request $request, $jam): ?Carbon
    {
        if (!$request->filled('tgl_masuk')) {
            return null;
        }

        return Carbon::parse($request->tgl_masuk)->setTimeFrom(Carbon::parse($jam));
    }

    /**
     * Nilai kolom garansi_brand. Form lama mengirim "Aktif" / "Tidak Bergaransi" lewat status_garansi;
     * form baru boleh mengirim teks bebas lewat garansi_brand. Kalau "Aktif" dikirim dan unit sudah
     * punya isi garansi brand, isi lama dipertahankan (tidak tertimpa kata "Aktif").
     */
    private function nilaiGaransi(Request $request, ?Unit $unit): ?string
    {
        $nilai = trim((string) $request->input('garansi_brand', $request->input('status_garansi', '')));

        if ($nilai === 'Aktif' && $unit) {
            $lama = trim((string) $unit->garansi_brand);

            if ($lama !== '' && strcasecmp($lama, 'Tidak Bergaransi') !== 0) {
                return $lama;
            }
        }

        return $nilai !== '' ? $nilai : null;
    }

    private function aturan(): array
    {
        // Jenis selain "Lainnya" minimal 1 bulan; jenis "Lainnya" boleh 0 (tanpa jadwal berkala)
        $intervalMin = request('jenis_unit') === 'Lainnya' ? 0 : 1;

        return [
            'jenis_unit'         => 'required|in:' . implode(',', self::JENIS_UNIT),
            'jenis_unit_lainnya' => 'required_if:jenis_unit,Lainnya|nullable|string|max:45',
            'merek'              => 'nullable|string|max:45',
            'tipe'               => 'nullable|string|max:45',
            'tgl_masuk'          => 'nullable|date',
            'interval_bulan'     => 'required|integer|min:' . $intervalMin . '|max:60',
            'status_garansi'     => 'nullable|string|max:45',
            'garansi_brand'      => 'nullable|string|max:45',
        ];
    }

    private function pesan(): array
    {
        return [
            'konsumen_id.required'            => 'Pemilik unit wajib dipilih.',
            'jenis_unit.required'             => 'Jenis unit wajib dipilih.',
            'jenis_unit.in'                   => 'Jenis unit tidak valid.',
            'jenis_unit_lainnya.required_if'  => 'Nama jenis unit wajib diisi jika memilih Lainnya.',
            'jenis_unit_lainnya.max'          => 'Nama jenis unit maksimal 45 karakter.',
            'merek.max'                       => 'Merek maksimal 45 karakter.',
            'tipe.max'                        => 'Model / tipe maksimal 45 karakter.',
            'tgl_masuk.date'                  => 'Format tanggal tidak valid.',
            'interval_bulan.required'         => 'Interval perawatan wajib diisi.',
            'interval_bulan.integer'          => 'Interval perawatan harus berupa angka bulat.',
            'interval_bulan.min'              => 'Interval perawatan minimal 1 bulan (hanya jenis Lainnya yang boleh 0).',
            'interval_bulan.max'              => 'Interval perawatan maksimal 60 bulan.',
            'status_garansi.max'              => 'Garansi brand maksimal 45 karakter.',
            'garansi_brand.max'               => 'Garansi brand maksimal 45 karakter.',
        ];
    }
}