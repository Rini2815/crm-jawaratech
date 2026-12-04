<?php

namespace App\Http\Controllers;

use App\Models\Teknisi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TeknisiController extends Controller
{
    public function index()
    {
        // Admin cabang: teknisi cabangnya + teknisi bersama (diatur oleh scope di model)
        $teknisi = Teknisi::orderBy('nama_teknisi')->get();

        // Jumlah tiket per teknisi: total dan yang masih berjalan (ada unit berstatus Pending)
        // Admin cabang hanya menghitung tiket cabangnya sendiri
        $statistik = DB::table('tr_servis')
            ->leftJoin('tr_servis_unit', 'tr_servis_unit.id_servis', '=', 'tr_servis.id_servis')
            ->whereNotNull('tr_servis.id_teknisi')
            ->when(auth()->user()->id_cabang, fn ($q, $idCabang) => $q->where('tr_servis.id_cabang', $idCabang))
            ->select(
                'tr_servis.id_teknisi',
                DB::raw('COUNT(DISTINCT tr_servis.id_servis) as total'),
                DB::raw("COUNT(DISTINCT CASE WHEN tr_servis_unit.status = 'Pending' THEN tr_servis.id_servis END) as aktif")
            )
            ->groupBy('tr_servis.id_teknisi')
            ->get()
            ->keyBy('id_teknisi');

        $totalTeknisi    = $teknisi->count();
        $teknisiBertugas = $statistik->filter(fn ($s) => (int) $s->aktif > 0)->count();
        $totalServis     = (int) $statistik->sum('total');

        return view('data-teknisi.index', compact(
            'teknisi', 'statistik', 'totalTeknisi', 'teknisiBertugas', 'totalServis'
        ));
    }

    public function store(Request $request)
    {
        $request->merge(['nama_teknisi' => trim((string) $request->nama_teknisi)]);

        $request->validate([
            'nama_teknisi' => ['required', 'string', 'max:45', 'unique:ms_teknisi,nama_teknisi'],
        ], $this->pesan());

        // id_cabang diisi otomatis oleh model: admin cabang = cabangnya, owner = bersama (kosong)
        Teknisi::create(['nama_teknisi' => $request->nama_teknisi]);

        return redirect()->route('data-teknisi.index')
            ->with('success', "Teknisi {$request->nama_teknisi} berhasil ditambahkan.");
    }

    public function update(Request $request, $id)
    {
        $teknisi = Teknisi::findOrFail($id);

        if ($tolak = $this->tolakJikaTeknisiBersama($teknisi)) {
            return $tolak;
        }

        $request->merge(['nama_teknisi' => trim((string) $request->nama_teknisi)]);

        $request->validate([
            'nama_teknisi' => [
                'required', 'string', 'max:45',
                Rule::unique('ms_teknisi', 'nama_teknisi')->ignore($teknisi->id_teknisi, 'id_teknisi'),
            ],
        ], $this->pesan());

        $teknisi->update(['nama_teknisi' => $request->nama_teknisi]);

        return redirect()->route('data-teknisi.index')
            ->with('success', 'Data teknisi berhasil diperbarui.');
    }

    public function destroy($id)
    {
        $teknisi = Teknisi::findOrFail($id);

        if ($tolak = $this->tolakJikaTeknisiBersama($teknisi)) {
            return $tolak;
        }

        // Tiket servis merujuk ke teknisi, jadi tolak jika sudah punya riwayat
        if (DB::table('tr_servis')->where('id_teknisi', $teknisi->id_teknisi)->exists()) {
            return redirect()->route('data-teknisi.index')
                ->with('error', "Teknisi {$teknisi->nama_teknisi} tidak bisa dihapus karena sudah memiliki riwayat servis.");
        }

        $nama = $teknisi->nama_teknisi;
        $teknisi->delete();

        return redirect()->route('data-teknisi.index')
            ->with('success', "Teknisi {$nama} berhasil dihapus.");
    }

    /**
     * Teknisi bersama (id_cabang kosong) hanya boleh diubah/dihapus owner.
     * Admin cabang boleh memilihnya di dropdown, tapi tidak boleh mengubahnya.
     */
    private function tolakJikaTeknisiBersama(Teknisi $teknisi)
    {
        if (auth()->user()->id_cabang !== null && $teknisi->id_cabang === null) {
            return redirect()->route('data-teknisi.index')
                ->with('error', "Teknisi {$teknisi->nama_teknisi} dipakai bersama semua cabang, hanya owner yang bisa mengubah atau menghapusnya.");
        }

        return null;
    }

    private function pesan(): array
    {
        return [
            'nama_teknisi.required' => 'Nama teknisi wajib diisi.',
            'nama_teknisi.max'      => 'Nama teknisi maksimal 45 karakter.',
            'nama_teknisi.unique'   => 'Nama teknisi tersebut sudah terdaftar.',
        ];
    }
}