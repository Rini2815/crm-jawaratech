<?php
// FILE INI: app/Http/Controllers/ClosingController.php (menu Closing)

namespace App\Http\Controllers;

use App\Models\Servis;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Menu Closing hanya MENAMPILKAN hasil closing.
 * Closing dibuat otomatis oleh RegistrasiController (invoice terbit saat semua unit pada nota berstatus Selesai),
 * sehingga di sini tidak ada lagi tambah closing. Yang tersedia: lihat, ubah pembayaran, batalkan, dan cetak.
 */
class ClosingController extends Controller
{
    private const METODE       = ['Tunai', 'QRIS/Transfer'];
    private const STATUS_BAYAR = ['Belum Lunas', 'DP', 'Lunas'];

    // Tanggal closing = riwayat status "Selesai" terakhir pada unit-unit tiket ini
    private const TGL_CLOSING_SQL = "(SELECT MAX(r.created_at) FROM tr_riwayat_status r INNER JOIN tr_servis_unit su ON su.id_servis_unit = r.id_servis_unit WHERE su.id_servis = tr_servis.id_servis AND r.status_baru = 'Selesai')";

    public function index(Request $request)
    {
        // Tanggal closing ikut diambil sebagai kolom "tanggal_closing" (dipakai kolom TGL CLOSING di tabel)
        $query = Servis::selectRaw('tr_servis.*, ' . self::TGL_CLOSING_SQL . ' AS tanggal_closing')
            ->with(['units.unit', 'konsumen', 'teknisi'])
            ->whereNotNull('no_invoice')
            ->orderByRaw(self::TGL_CLOSING_SQL . ' DESC')
            ->orderByDesc('id_servis');

        if ($request->filled('status_pembayaran')) {
            $query->where('status_pembayaran', $request->status_pembayaran);
        }

        // Filter periode berdasarkan tanggal closing (hari ini, minggu ini, bulan ini, tahun ini)
        if ($request->filled('periode')) {
            $sekarang = now();
            $tgl      = 'DATE(' . self::TGL_CLOSING_SQL . ')';

            switch ($request->periode) {
                case 'hari_ini':
                    $query->whereRaw("{$tgl} = ?", [$sekarang->toDateString()]);
                    break;
                case 'minggu_ini':
                    $query->whereRaw("{$tgl} BETWEEN ? AND ?", [
                        $sekarang->copy()->startOfWeek()->toDateString(),
                        $sekarang->copy()->endOfWeek()->toDateString(),
                    ]);
                    break;
                case 'bulan_ini':
                    $query->whereRaw("YEAR({$tgl}) = ? AND MONTH({$tgl}) = ?", [$sekarang->year, $sekarang->month]);
                    break;
                case 'tahun_ini':
                    $query->whereRaw("YEAR({$tgl}) = ?", [$sekarang->year]);
                    break;
            }
        }

        if ($request->filled('search')) {
            $kata = trim($request->search);
            $query->where(function ($q) use ($kata) {
                $q->where('no_invoice', 'like', "%{$kata}%")
                  ->orWhere('no_tiket', 'like', "%{$kata}%")
                  ->orWhereHas('teknisi', fn ($t) => $t->where('nama_teknisi', 'like', "%{$kata}%"))
                  ->orWhereHas('konsumen', fn ($k) => $k->where('nama', 'like', "%{$kata}%"));
            });
        }

        $closing = $query->get();

        // Tanggal closing dari SQL berupa teks: jadikan Carbon supaya view bisa memakai ->format()
        $closing->each(function ($c) {
            $c->setAttribute('tanggal_closing', $c->tanggal_closing ? Carbon::parse($c->tanggal_closing) : null);
        });

        // Kartu statistik: dihitung dari seluruh data (tidak terpengaruh filter)
        $totalTransaksi = Servis::whereNotNull('no_invoice')->count();
        $totalOmset     = (int) Servis::whereNotNull('no_invoice')->sum('total_bayar');
        $totalLunas     = Servis::whereNotNull('no_invoice')->where('status_pembayaran', 'Lunas')->count();

        return view('closing.index', compact('closing', 'totalTransaksi', 'totalOmset', 'totalLunas'));
    }

    /**
     * Ubah pembayaran invoice (mis. DP dilunasi, atau ganti metode bayar).
     * Rincian biaya, unit, dan garansi diubah lewat form di menu Registrasi Servis.
     */
    public function update(Request $request, $id)
    {
        $servis = Servis::whereNotNull('no_invoice')->findOrFail($id);

        $request->validate([
            'metode_pembayaran' => 'nullable|in:' . implode(',', self::METODE) . '|required_if:status_pembayaran,DP,Lunas',
            'status_pembayaran' => 'required|in:' . implode(',', self::STATUS_BAYAR),
            'jumlah_dp'         => 'nullable|integer|min:1|required_if:status_pembayaran,DP',
        ], $this->pesan());

        $total = (int) $servis->total_bayar;

        if ($request->status_pembayaran === 'DP') {
            $dp = (int) $request->jumlah_dp;
            if ($dp < 1 || $dp >= $total) {
                return back()->withErrors([
                    'jumlah_dp' => 'Jumlah DP harus lebih dari 0 dan kurang dari total bayar (Rp ' . number_format($total, 0, ',', '.') . ').',
                ])->withInput();
            }
        }

        $servis->update(array_merge(
            ['metode_pembayaran' => $request->metode_pembayaran ?: null],
            $this->kolomPembayaran($request, $servis, $total, now())
        ));

        return redirect()->route('closing.index')
            ->with('success', "Pembayaran invoice {$servis->no_invoice} berhasil diperbarui.");
    }

    // Menghapus = membatalkan closing: nomor invoice dilepas dan unit kembali ke Pending.
    // Rincian biaya dan data pembayaran tetap tersimpan di tiket (bisa dilihat/diubah lewat menu Registrasi).
    public function destroy($id)
    {
        $servis = Servis::with('units')->whereNotNull('no_invoice')->findOrFail($id);

        $idServisUnit = $servis->units->pluck('id_servis_unit')->all();

        $sudahDihubungi = !empty($idServisUnit) && DB::table('tr_follow_up')
            ->whereIn('id_servis_unit', $idServisUnit)
            ->where('kategori', 'Happy Call')
            ->where('status', '!=', 'Belum Dihubungi')
            ->exists();

        if ($sudahDihubungi) {
            return redirect()->route('closing.index')
                ->with('error', "Closing {$servis->no_invoice} tidak bisa dibatalkan karena Happy Call-nya sudah dihubungi.");
        }

        $noInvoice = $servis->no_invoice;

        DB::transaction(function () use ($servis, $noInvoice, $idServisUnit) {
            if (!empty($idServisUnit)) {
                DB::table('tr_follow_up')
                    ->whereIn('id_servis_unit', $idServisUnit)
                    ->where('kategori', 'Happy Call')
                    ->where('status', 'Belum Dihubungi')
                    ->delete();
            }

            $servis->update(['no_invoice' => null]);

            foreach ($servis->units as $unitServis) {
                $statusLama = $unitServis->status;

                $unitServis->update([
                    'status'           => 'Pending',
                    'garansi_berakhir' => null,
                ]);

                DB::table('tr_riwayat_status')->insert([
                    'id_servis_unit' => $unitServis->id_servis_unit,
                    'id_pengguna'    => auth()->id(),
                    'status_lama'    => $statusLama,
                    'status_baru'    => 'Pending',
                    'catatan'        => 'Closing dibatalkan, invoice ' . $noInvoice,
                    'created_at'     => now(),
                ]);
            }
        });

        return redirect()->route('closing.index')
            ->with('success', "Closing {$noInvoice} dibatalkan. Tiket {$servis->no_tiket} kembali ke Pending (rincian biaya dan pembayaran tetap tersimpan).");
    }

    public function cetak(Request $request, $id)
    {
        // Rincian biaya ada per unit (units.details); konsumen langsung di tiket
        $s    = Servis::with(['units.unit', 'units.details', 'konsumen', 'cabang', 'teknisi'])->whereNotNull('no_invoice')->findOrFail($id);
        $auto = $request->boolean('auto');

        return view('closing.cetak', compact('s', 'auto'));
    }

    // ---------------------------------------------------------------------

    // Kolom pembayaran sesuai status: Belum Lunas / DP / Lunas
    private function kolomPembayaran(Request $r, Servis $s, int $total, Carbon $tglBayar): array
    {
        $status = $r->status_pembayaran;

        if ($status === 'Lunas') {
            $dp         = min((int) $s->jumlah_dp, $total);
            $sudahLunas = $s->status_pembayaran === 'Lunas' && $s->tanggal_pelunasan;

            return [
                'status_pembayaran' => 'Lunas',
                'jumlah_dp'         => $dp,
                'tanggal_dp'        => ($dp > 0 && $s->tanggal_dp) ? $s->tanggal_dp->toDateString() : null,
                'tanggal_pelunasan' => $sudahLunas ? $s->tanggal_pelunasan->toDateString() : $tglBayar->toDateString(),
                'jumlah_pelunasan'  => $total - $dp,
            ];
        }

        if ($status === 'DP') {
            $sudahDp = $s->status_pembayaran === 'DP' && $s->tanggal_dp;

            return [
                'status_pembayaran' => 'DP',
                'jumlah_dp'         => (int) $r->jumlah_dp,
                'tanggal_dp'        => $sudahDp ? $s->tanggal_dp->toDateString() : $tglBayar->toDateString(),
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

    private function pesan(): array
    {
        return [
            'metode_pembayaran.in'          => 'Metode pembayaran tidak valid.',
            'metode_pembayaran.required_if' => 'Metode pembayaran wajib dipilih jika status pembayaran DP atau Lunas.',
            'status_pembayaran.required'    => 'Status pembayaran wajib dipilih.',
            'status_pembayaran.in'          => 'Status pembayaran tidak valid.',
            'jumlah_dp.required_if'         => 'Jumlah DP wajib diisi jika status pembayaran DP.',
            'jumlah_dp.integer'             => 'Jumlah DP harus berupa angka bulat.',
            'jumlah_dp.min'                 => 'Jumlah DP minimal Rp 1.',
        ];
    }
}