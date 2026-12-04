<?php

namespace App\Http\Controllers;

use App\Models\Konsumen;
use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class KonsumenController extends Controller
{
    public function index()
    {
        // Konsumen terbaru di paling atas (ikut membawa nama cabang)
        // Admin cabang hanya melihat konsumen cabangnya (diatur oleh scope di model)
        $konsumen = Konsumen::select('ms_konsumen.*', 'ms_cabang.nama_cabang')
            ->withCount('unit')
            ->leftJoin('ms_cabang', 'ms_cabang.id_cabang', '=', 'ms_konsumen.id_cabang')
            ->orderByDesc('ms_konsumen.id_konsumen')
            ->get();

        // Admin cabang hanya melihat cabangnya sendiri di dropdown
        $cabang = DB::table('ms_cabang')
            ->when(auth()->user()->id_cabang, fn ($q, $id) => $q->where('id_cabang', $id))
            ->orderBy('id_cabang')
            ->get();

        $totalKonsumen = $konsumen->count();
        $totalUnit     = Unit::count();

        // Unit bergaransi = garansi brand terisi
        $unitGaransi = Unit::whereNotNull('garansi_brand')
            ->where('garansi_brand', '!=', '')
            ->where('garansi_brand', '!=', 'Tidak Bergaransi')
            ->count();

        return view('data-konsumen.index', compact('konsumen', 'cabang', 'totalKonsumen', 'totalUnit', 'unitGaransi'));
    }

    public function store(Request $request)
    {
        $request->merge(['no_wa' => preg_replace('/\D/', '', (string) $request->no_wa)]);

        // Admin cabang dikunci ke cabang akunnya; owner bebas memilih
        $request->merge(['id_cabang' => auth()->user()->id_cabang ?? $request->id_cabang]);

        $request->validate([
            'id_cabang'      => 'required|exists:ms_cabang,id_cabang',
            'cabang_lainnya' => [Rule::requiredIf(fn () => $this->isLainnya($request->id_cabang)), 'nullable', 'string', 'max:45'],
            'nama'      => 'required|string|max:45',
            'no_wa'     => 'required|digits_between:8,15|unique:ms_konsumen,no_whatsapp',
            'alamat'    => 'required|string|max:100',
        ], $this->pesan());

        // Kode dibuat otomatis per cabang, dalam transaksi supaya tidak bentrok
        DB::transaction(function () use ($request) {
            Konsumen::create([
                'kode_konsumen' => $this->buatKode((int) $request->id_cabang),
                'id_cabang'     => $request->id_cabang,
                'cabang_lainnya' => $this->isLainnya($request->id_cabang) ? trim($request->cabang_lainnya) : null,
                'nama'          => $request->nama,
                'no_whatsapp'   => $request->no_wa,
                'alamat'        => $request->alamat,
            ]);
        });

        return redirect()->route('data-konsumen')->with('success', 'Data konsumen berhasil ditambahkan.');
    }

    public function update(Request $request, $id)
    {
        $konsumen = Konsumen::findOrFail($id);

        $request->merge(['no_wa' => preg_replace('/\D/', '', (string) $request->no_wa)]);

        // Admin cabang dikunci ke cabang akunnya; owner bebas memilih
        $request->merge(['id_cabang' => auth()->user()->id_cabang ?? $request->id_cabang]);

        $request->validate([
            'id_cabang' => 'required|exists:ms_cabang,id_cabang',
            'cabang_lainnya' => [Rule::requiredIf(fn () => $this->isLainnya($request->id_cabang)), 'nullable', 'string', 'max:45'],
            'nama'      => 'required|string|max:45',
            'no_wa'     => [
                'required', 'digits_between:8,15',
                Rule::unique('ms_konsumen', 'no_whatsapp')->ignore($konsumen->id_konsumen, 'id_konsumen'),
            ],
            'alamat'    => 'required|string|max:100',
        ], $this->pesan());

        // Kode konsumen tidak diubah saat edit (tetap permanen sebagai identitas).
        // Khusus konsumen lama yang kodenya masih kosong, kode dibuat sekarang.
        DB::transaction(function () use ($request, $konsumen) {
            $data = [
                'id_cabang'   => $request->id_cabang,
                'cabang_lainnya' => $this->isLainnya($request->id_cabang) ? trim($request->cabang_lainnya) : null,
                'nama'        => $request->nama,
                'no_whatsapp' => $request->no_wa,
                'alamat'      => $request->alamat,
            ];

            if (empty($konsumen->kode_konsumen)) {
                $data['kode_konsumen'] = $this->buatKode((int) $request->id_cabang);
            }

            $konsumen->update($data);
        });

        return redirect()->route('data-konsumen')->with('success', 'Data konsumen berhasil diperbarui.');
    }

    public function destroy($id)
    {
        $konsumen = Konsumen::withCount('unit')->findOrFail($id);

        // Relasi ke ms_unit tidak cascade, jadi tolak jika konsumen masih punya unit
        if ($konsumen->unit_count > 0) {
            return redirect()->route('data-konsumen')
                ->with('error', "Konsumen {$konsumen->nama} tidak bisa dihapus karena masih memiliki {$konsumen->unit_count} unit terdaftar.");
        }

        $konsumen->delete();

        return redirect()->route('data-konsumen')->with('success', 'Data konsumen berhasil dihapus.');
    }

    /**
     * Cek apakah cabang yang dipilih adalah "Lainnya".
     */
    private function isLainnya($idCabang): bool
    {
        return strtolower((string) DB::table('ms_cabang')->where('id_cabang', $idCabang)->value('nama_cabang')) === 'lainnya';
    }

    /**
     * Buat kode konsumen otomatis per cabang, contoh: MGT-0001, CRB-0001.
     */
    private function buatKode(int $idCabang): string
    {
        $namaCabang = strtoupper((string) DB::table('ms_cabang')->where('id_cabang', $idCabang)->value('nama_cabang'));

        $prefix = match ($namaCabang) {
            'MAGETAN' => 'MGT',
            'CARUBAN' => 'CRB',
            'LAINNYA' => 'LNY',
            default   => strtoupper(substr(preg_replace('/[^A-Z]/', '', $namaCabang) ?: 'XXX', 0, 3)),
        };

        $mulai = strlen($prefix) + 2; // posisi angka setelah "PREFIX-"

        // Tanpa scope cabang, supaya nomor urut tidak bentrok antar cabang
        $terakhir = Konsumen::withoutGlobalScopes()->where('kode_konsumen', 'like', $prefix . '-%')
            ->lockForUpdate()
            ->orderByRaw('CAST(SUBSTRING(kode_konsumen, ?) AS UNSIGNED) DESC', [$mulai])
            ->value('kode_konsumen');

        $urutan = $terakhir ? ((int) substr($terakhir, $mulai - 1)) + 1 : 1;

        return sprintf('%s-%04d', $prefix, $urutan);
    }

    private function pesan(): array
    {
        return [
            'id_cabang.required'     => 'Cabang wajib dipilih.',
            'id_cabang.exists'       => 'Cabang yang dipilih tidak valid.',
            'cabang_lainnya.required' => 'Nama cabang lainnya wajib diisi.',
            'cabang_lainnya.max'     => 'Nama cabang lainnya maksimal 45 karakter.',
            'nama.required'          => 'Nama lengkap wajib diisi.',
            'nama.max'               => 'Nama maksimal 45 karakter.',
            'no_wa.required'         => 'Nomor WhatsApp wajib diisi.',
            'no_wa.digits_between'   => 'Nomor WhatsApp harus berupa angka 8 sampai 15 digit.',
            'no_wa.unique'           => 'Nomor WhatsApp sudah terdaftar pada konsumen lain.',
            'alamat.required'        => 'Alamat domisili wajib diisi.',
            'alamat.max'             => 'Alamat maksimal 100 karakter.',
        ];
    }
}