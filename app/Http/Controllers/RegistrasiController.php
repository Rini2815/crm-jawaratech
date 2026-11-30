<?php

namespace App\Http\Controllers;

use App\Models\Konsumen;
use App\Models\Servis;
use App\Models\ServisUnit;
use App\Models\Teknisi;
use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RegistrasiController extends Controller
{
    // Pilihan status dari form lama; di database hanya disimpan 'Pending' atau 'Selesai'
    private const STATUS_AWAL  = ['Menunggu Konfirmasi', 'Sedang Dicek', 'Proses Servis', 'Pending'];
    private const STATUS_SEMUA = ['Menunggu Konfirmasi', 'Sedang Dicek', 'Proses Servis', 'Pending', 'Selesai'];
    private const KELENGKAPAN  = ['Unit Utama', 'Remote AC/TV', 'Kabel Power', 'Adaptor'];

    public function index(Request $request)
    {
        // Tiket terbaru di atas, tiket pertama (nomor 1) di paling bawah
        $query = Servis::with(['units', 'unit.konsumen', 'teknisi'])
            ->orderByDesc('id_servis');

        if ($request->filled('status')) {
            $status = $this->petaStatus($request->status);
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
                  ->orWhereHas('teknisi', fn ($t) => $t->where('nama_teknisi', 'like', "%{$kata}%"))
                  ->orWhereHas('konsumen', fn ($k) => $k->where('nama', 'like', "%{$kata}%")
                        ->orWhere('no_whatsapp', 'like', "%{$kata}%"))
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
        $tiketProses  = $tiketAktif;
        $tiketSelesai = Servis::whereHas('units')
            ->whereDoesntHave('units', fn ($q) => $q->where('status', 'Pending'))
            ->count();

        $konsumen       = Konsumen::with('unit')->orderBy('nama')->get();
        $teknisi        = Teknisi::orderBy('nama_teknisi')->pluck('nama_teknisi'); // dipakai dropdown teknisi
        $noTiketBerikut = $this->buatNoTiket();

        return view('registrasi.index', compact(
            'tiket', 'tiketAktif', 'tiketProses', 'tiketSelesai',
            'konsumen', 'teknisi', 'noTiketBerikut'
        ));
    }

    public function store(Request $request)
    {
        $request->validate(array_merge([
            'konsumen_id' => 'required|exists:ms_konsumen,id_konsumen',
            'unit_id'     => 'required|exists:ms_unit,id_unit',
            'status'      => 'required|in:' . implode(',', self::STATUS_AWAL),
        ], $this->aturanUmum()), $this->pesan());

        // Unit harus milik konsumen yang dipilih
        $unitSah = Unit::where('id_unit', $request->unit_id)
            ->where('id_konsumen', $request->konsumen_id)
            ->exists();

        if (!$unitSah) {
            return back()->withErrors(['unit_id' => 'Unit yang dipilih bukan milik konsumen tersebut.'])
                ->withInput()->with('_modal', 'tambah');
        }

        // Satu unit tidak boleh punya dua tiket aktif sekaligus
        $adaTiketAktif = ServisUnit::where('id_unit', $request->unit_id)->where('status', 'Pending')->exists();

        if ($adaTiketAktif) {
            return back()->withErrors(['unit_id' => 'Unit ini masih memiliki tiket servis yang belum selesai.'])
                ->withInput()->with('_modal', 'tambah');
        }

        $noTiket = null;

        DB::transaction(function () use ($request, &$noTiket) {
            // Teknisi dipilih dari dropdown (data master), bukan dibuat otomatis
            $teknisi  = Teknisi::where('nama_teknisi', trim($request->teknisi))->firstOrFail();
            $konsumen = Konsumen::findOrFail($request->konsumen_id);
            $noTiket  = $this->buatNoTiket();

            // Cabang: cabang akun yang login, kalau tidak ada pakai cabang konsumen, lalu cabang pertama
            $idCabang = auth()->user()->id_cabang
                ?? $konsumen->id_cabang
                ?? DB::table('ms_cabang')->orderBy('id_cabang')->value('id_cabang');

            $status = $this->petaStatus($request->status);

            $servis = Servis::create([
                'id_cabang'         => $idCabang,
                'id_konsumen'       => $request->konsumen_id,
                'id_teknisi'        => $teknisi->id_teknisi,
                'no_tiket'          => $noTiket,
                'tanggal_masuk'     => $request->tgl_masuk,
                'diskon'            => 0,
                'total_bayar'       => 0,
                'status_pembayaran' => 'Belum Lunas',
                'jumlah_dp'         => 0,
                'jumlah_pelunasan'  => 0,
            ]);

            $unitServis = ServisUnit::create([
                'id_servis'                => $servis->id_servis,
                'id_unit'                  => $request->unit_id,
                'keluhan'                  => $request->keluhan,
                'kelengkapan'              => $this->gabungKelengkapan($request),
                'status'                   => $status,
                'tanggal_estimasi_selesai' => $request->perkiraan_selesai,
                'masa_garansi_hari'        => 0,
            ]);

            DB::table('tr_riwayat_status')->insert([
                'id_servis_unit' => $unitServis->id_servis_unit,
                'id_pengguna'    => auth()->id(),
                'status_lama'    => null,
                'status_baru'    => $status,
                'catatan'        => 'Tiket registrasi dibuat',
                'created_at'     => now(),
            ]);
        });

        return redirect()->route('registrasi-servis.index')
            ->with('success', "Tiket {$noTiket} berhasil didaftarkan.");
    }

    public function update(Request $request, $id)
    {
        $servis = Servis::with('units')->findOrFail($id);

        if ($servis->no_invoice) {
            return redirect()->route('registrasi-servis.index')
                ->with('error', "Tiket {$servis->no_tiket} sudah di-closing (invoice {$servis->no_invoice}) dan tidak bisa diubah dari halaman ini.");
        }

        $request->validate(array_merge([
            'status' => 'required|in:' . implode(',', self::STATUS_SEMUA),
        ], $this->aturanUmum()), $this->pesan());

        DB::transaction(function () use ($request, $servis) {
            // Teknisi dipilih dari dropdown (data master), bukan dibuat otomatis
            $teknisi = Teknisi::where('nama_teknisi', trim($request->teknisi))->firstOrFail();

            $servis->update([
                'id_teknisi'    => $teknisi->id_teknisi,
                'tanggal_masuk' => $request->tgl_masuk,
            ]);

            // Form lama hanya mengelola satu unit: unit pertama pada tiket ini
            $unitServis = $servis->units->first();

            if ($unitServis) {
                $statusLama = $unitServis->status;
                $statusBaru = $this->petaStatus($request->status);

                $unitServis->update([
                    'tanggal_estimasi_selesai' => $request->perkiraan_selesai,
                    'keluhan'                  => $request->keluhan,
                    'kelengkapan'              => $this->gabungKelengkapan($request),
                    'status'                   => $statusBaru,
                ]);

                if ($statusLama !== $statusBaru) {
                    DB::table('tr_riwayat_status')->insert([
                        'id_servis_unit' => $unitServis->id_servis_unit,
                        'id_pengguna'    => auth()->id(),
                        'status_lama'    => $statusLama,
                        'status_baru'    => $statusBaru,
                        'catatan'        => 'Status diperbarui dari Registrasi Servis',
                        'created_at'     => now(),
                    ]);
                }
            }
        });

        return redirect()->route('registrasi-servis.index')
            ->with('success', "Tiket {$servis->no_tiket} berhasil diperbarui.");
    }

    /**
     * Cetak tanda terima unit / SPK (tanpa biaya; nota invoice dicetak dari halaman Closing)
     */
    public function cetak($id)
    {
        $s = Servis::with(['units', 'unit.konsumen', 'teknisi'])->findOrFail($id);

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

    // ---------------------------------------------------------------------

    // Semua status selain 'Selesai' disimpan sebagai 'Pending'
    private function petaStatus(?string $status): string
    {
        return $status === 'Selesai' ? 'Selesai' : 'Pending';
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

    private function gabungKelengkapan(Request $request): ?string
    {
        $pilihan = array_values(array_intersect(self::KELENGKAPAN, (array) $request->kelengkapan));

        return $pilihan ? implode(', ', $pilihan) : null; // maksimal 47 karakter, kolom varchar(45)
    }

    private function aturanUmum(): array
    {
        return [
            'tgl_masuk'         => 'required|date',
            'perkiraan_selesai' => 'nullable|date|after_or_equal:tgl_masuk',
            'keluhan'           => 'required|string|max:1000',
            'kelengkapan'       => 'nullable|array',
            'kelengkapan.*'     => 'in:' . implode(',', self::KELENGKAPAN),
            'teknisi'           => 'required|string|max:45|exists:ms_teknisi,nama_teknisi',
        ];
    }

    private function pesan(): array
    {
        return [
            'konsumen_id.required'            => 'Konsumen wajib dipilih.',
            'konsumen_id.exists'              => 'Konsumen yang dipilih tidak ditemukan.',
            'unit_id.required'                => 'Unit servis wajib dipilih.',
            'unit_id.exists'                  => 'Unit yang dipilih tidak ditemukan.',
            'tgl_masuk.required'              => 'Tanggal masuk wajib diisi.',
            'tgl_masuk.date'                  => 'Format tanggal masuk tidak valid.',
            'perkiraan_selesai.date'          => 'Format perkiraan selesai tidak valid.',
            'perkiraan_selesai.after_or_equal'=> 'Perkiraan selesai tidak boleh sebelum tanggal masuk.',
            'keluhan.required'                => 'Keluhan utama wajib diisi.',
            'keluhan.max'                     => 'Keluhan maksimal 1000 karakter.',
            'teknisi.required'                => 'Nama teknisi wajib dipilih.',
            'teknisi.max'                     => 'Nama teknisi maksimal 45 karakter.',
            'teknisi.exists'                  => 'Teknisi yang dipilih tidak terdaftar di Data Teknisi.',
            'status.required'                 => 'Status servis wajib dipilih.',
            'status.in'                       => 'Status servis tidak valid.',
        ];
    }
}