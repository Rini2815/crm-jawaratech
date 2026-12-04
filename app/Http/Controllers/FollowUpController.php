<?php

namespace App\Http\Controllers;

use App\Models\Cabang;
use App\Models\FollowUp;
use App\Models\ServisUnit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FollowUpController extends Controller
{
    public function index(Request $request)
    {
        // Pastikan setiap unit yang sudah closing punya agenda Happy Call (H+3)
        $this->sinkronHappyCall();

        // Pilihan urutan: terbaru (default), terlama, abjad (A-Z), abjad_desc (Z-A)
        $urut = $request->query('urut', 'terbaru');
        if (!in_array($urut, ['terbaru', 'terlama', 'abjad', 'abjad_desc'], true)) {
            $urut = 'terbaru';
        }

        // Admin cabang hanya melihat follow-up konsumen cabangnya (diatur oleh scope di model FollowUp).
        // Owner & Digital Marketing (id_cabang kosong) melihat semua dan boleh memilih filter cabang sendiri.
        $bolehFilterCabang = auth()->user()->id_cabang === null;
        $filterCabang      = $bolehFilterCabang ? (string) $request->query('id_cabang', '') : '';
        $daftarCabang      = $bolehFilterCabang ? Cabang::orderBy('id_cabang')->get() : collect();

        $query = FollowUp::with(['unit.konsumen'])
            ->where('kategori', 'Happy Call');

        if ($filterCabang !== '') {
            $query->whereHas('unit.konsumen', fn ($k) => $k->where('id_cabang', (int) $filterCabang));
        }

        if ($urut === 'terlama') {
            $query->orderBy('tanggal_jadwal')->orderBy('id_follow_up');
        } else {
            // terbaru (juga dipakai sebagai urutan dasar untuk pilihan abjad)
            $query->orderByDesc('tanggal_jadwal')->orderByDesc('id_follow_up');
        }

        $agenda = $query->get();

        // Data unit servis + header servis untuk tiap agenda
        $idServisUnit = $agenda->pluck('id_servis_unit')->filter()->unique()->values()->all();
        $unitServis   = ServisUnit::with('servis')->whereIn('id_servis_unit', $idServisUnit)->get()->keyBy('id_servis_unit');
        $tglClosing   = $this->tanggalClosingPerUnit($idServisUnit);

        $agenda->each(function ($f) use ($unitServis, $tglClosing) {
            $su       = $unitServis->get($f->id_servis_unit);
            $servis   = $su?->servis;
            $konsumen = $f->unit->konsumen ?? null;

            $f->setRelation('servis', $servis);

            $f->nama_konsumen = $konsumen->nama ?? '-';
            $f->no_wa         = $konsumen->no_whatsapp ?? '';
            $f->label_unit    = $this->labelUnit($f->unit);

            // Layanan diambil dari keluhan unit, bukan dari catatan.
            $f->layanan = Str::limit($su?->keluhan ?? $servis?->catatan ?? '-', 60);

            $tglRaw    = $tglClosing[$f->id_servis_unit] ?? $servis?->tanggal_masuk;
            $tglServis = $tglRaw ? Carbon::parse($tglRaw)->translatedFormat('j F Y') : null;

            $f->draft_wa = "Halo Bapak/Ibu {$f->nama_konsumen}, kami dari Jawaratech ingin mengonfirmasi hasil servis {$f->label_unit} Anda"
                . ($tglServis ? " pada tanggal {$tglServis}" : '')
                . '. Apakah unit sudah berfungsi dengan baik dan tidak ada kendala? Terima kasih.';

            $f->wa_nomor = FollowUp::nomorWa($f->no_wa);
            $f->wa_link  = FollowUp::linkWa($f->no_wa, $f->draft_wa);
        });

        // Urut abjad berdasarkan nama konsumen (nama berasal dari relasi, jadi diurutkan di sini)
        if ($urut === 'abjad') {
            $agenda = $agenda->sortBy(fn ($f) => mb_strtolower($f->nama_konsumen))->values();
        } elseif ($urut === 'abjad_desc') {
            $agenda = $agenda->sortByDesc(fn ($f) => mb_strtolower($f->nama_konsumen))->values();
        }

        $totalAgenda     = $agenda->count();
        $belumDihubungi  = $agenda->where('status', 'Belum Dihubungi')->count();
        $sudahDihubungi  = $agenda->where('status', 'Sudah Dihubungi')->count();
        $jadwalUlang     = $agenda->where('status', 'Perlu Jadwal Ulang')->count();

        return view('followup.index', compact(
            'agenda', 'totalAgenda', 'belumDihubungi', 'sudahDihubungi', 'jadwalUlang', 'urut',
            'bolehFilterCabang', 'daftarCabang', 'filterCabang'
        ));
    }

    public function update(Request $request, $id)
    {
        $f = FollowUp::findOrFail($id);

        $request->validate([
            'status'               => 'required|in:Belum Dihubungi,Sudah Dihubungi,Perlu Jadwal Ulang',
            'catatan'              => 'nullable|string|max:1000',
            'tanggal_jadwal_ulang' => 'required_if:status,Perlu Jadwal Ulang|nullable|date|after_or_equal:today',
        ], [
            'status.required'                      => 'Status follow-up wajib dipilih.',
            'status.in'                            => 'Status follow-up tidak valid.',
            'catatan.max'                          => 'Catatan maksimal 1000 karakter.',
            'tanggal_jadwal_ulang.required_if'     => 'Tanggal jadwal ulang wajib diisi jika status Perlu Jadwal Ulang.',
            'tanggal_jadwal_ulang.date'            => 'Format tanggal jadwal ulang tidak valid.',
            'tanggal_jadwal_ulang.after_or_equal'  => 'Tanggal jadwal ulang tidak boleh sebelum hari ini.',
        ]);

        $f->status               = $request->status;
        $f->catatan_hasil        = $request->catatan;
        $f->tanggal_jadwal_ulang = $request->status === 'Perlu Jadwal Ulang' ? $request->tanggal_jadwal_ulang : null;
        $f->id_pengguna          = auth()->id();

        if ($request->status === 'Belum Dihubungi') {
            $f->waktu_kontak = null;
        } elseif (!$f->waktu_kontak) {
            $f->waktu_kontak = now();
        }

        $f->save();

        return redirect()->route('followup.index')
            ->with('success', 'Hasil follow-up berhasil disimpan.');
    }

    /**
     * Dipanggil saat tombol Chat / "Buka WhatsApp dengan Draft Ini" diklik.
     * Hanya mengubah status jika masih "Belum Dihubungi"; status lain tidak ditimpa.
     */
    public function tandaiDihubungi($id)
    {
        $f = FollowUp::findOrFail($id);

        if ($f->status === 'Belum Dihubungi') {
            $f->status       = 'Sudah Dihubungi';
            $f->waktu_kontak = now();
            $f->id_pengguna  = auth()->id();
            $f->save();
        }

        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------------

    /**
     * Tanggal closing per unit servis, diambil dari riwayat status "Selesai" terakhir.
     */
    private function tanggalClosingPerUnit(array $idServisUnit): array
    {
        if (empty($idServisUnit)) {
            return [];
        }

        return DB::table('tr_riwayat_status')
            ->whereIn('id_servis_unit', $idServisUnit)
            ->where('status_baru', 'Selesai')
            ->select('id_servis_unit', DB::raw('MAX(created_at) as terakhir'))
            ->groupBy('id_servis_unit')
            ->pluck('terakhir', 'id_servis_unit')
            ->all();
    }

    /**
     * Buat agenda Happy Call (H+3 setelah closing) untuk unit Selesai yang belum punya agenda.
     * Aman dijalankan berulang: unit yang sudah punya agenda dilewati.
     * Admin cabang hanya menyinkronkan unit cabangnya (scope di model ServisUnit).
     */
    private function sinkronHappyCall(): void
    {
        $belum = ServisUnit::where('status', 'Selesai')
            ->whereNotIn('id_servis_unit', function ($q) {
                $q->select('id_servis_unit')
                  ->from('tr_follow_up')
                  ->where('kategori', 'Happy Call')
                  ->whereNotNull('id_servis_unit');
            })
            ->get(['id_servis_unit', 'id_unit', 'updated_at']);

        if ($belum->isEmpty()) {
            return;
        }

        $tglClosing = $this->tanggalClosingPerUnit($belum->pluck('id_servis_unit')->all());

        $baris = $belum->map(function ($su) use ($tglClosing) {
            $tgl = Carbon::parse($tglClosing[$su->id_servis_unit] ?? $su->updated_at ?? now());

            return [
                'id_unit'        => $su->id_unit,
                'id_servis_unit' => $su->id_servis_unit,
                'kategori'       => 'Happy Call',
                'tanggal_jadwal' => $tgl->copy()->addDays(3)->toDateString(),
                'status'         => 'Belum Dihubungi',
            ];
        })->all();

        DB::table('tr_follow_up')->insert($baris);
    }

    private function labelUnit($u): string
    {
        if (!$u) {
            return '-';
        }

        return trim($u->nama_jenis . ' ' . $u->merek) . ($u->tipe_model ? ' (' . $u->tipe_model . ')' : '');
    }
}