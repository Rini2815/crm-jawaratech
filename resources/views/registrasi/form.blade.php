{{-- ============================================================ --}}
{{-- FORM GABUNGAN REGISTRASI + CLOSING (tambah & ubah) --}}
{{-- SIMPAN SEBAGAI: resources/views/registrasi/form.blade.php --}}
{{-- ============================================================ --}}
@php
    $edit     = ($mode ?? 'create') === 'edit';
    $formKey  = $edit ? 'edit-' . $t->id_servis : 'tambah';
    $modalId  = $edit ? 'modalEditRegistrasi' . $t->id_servis : 'modalTambahRegistrasi';
    $action   = $edit ? route('registrasi-servis.update', $t->id_servis) : route('registrasi-servis.store');
    $pakaiOld = old('_form') === $formKey;   // isian lama hanya dipulihkan di form yang barusan gagal disimpan

    $tglFmt   = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('Y-m-d') : '';   // format kalender (input type="date")
    $mapSelesai = $tglSelesai ?? [];   // tanggal closing tiap unit yang sudah Selesai (dari riwayat status)
    $cabangBawaan = auth()->user()->id_cabang ?? optional($cabang->first())->id_cabang;

    $unitKosong = [
        'id_servis_unit' => '', 'id_unit' => '', 'keluhan' => '', 'tgl_closing' => '',
        'status' => 'Pending', 'garansi_hari' => 0, 'nota' => 1, 'items' => [],
    ];

    if ($edit) {
        $def = [
            'konsumen_id'       => $t->id_konsumen,
            'tgl_masuk'         => $tglFmt($t->tanggal_masuk),
            'id_cabang'         => $t->id_cabang,
            'cabang_lainnya'    => $t->cabang_lainnya,
            'teknisi'           => $t->teknisi->nama_teknisi ?? '',
            // Semua unit tiket ini ada di Nota 1; pembayaran tiket ini menjadi pembayaran Nota 1
            'notas'             => [
                1 => [
                    'diskon'            => (int) $t->diskon,
                    'metode_pembayaran' => $t->metode_pembayaran,
                    'status_pembayaran' => $t->status_pembayaran,
                    'jumlah_dp'         => $t->jumlah_dp > 0 ? (int) $t->jumlah_dp : '',
                ],
            ],
            'units'             => $t->units->map(fn ($su) => [
                'id_servis_unit'    => $su->id_servis_unit,
                'id_unit'           => $su->id_unit,
                'keluhan'           => $su->keluhan,
                'tgl_closing'       => $tglFmt($su->status === 'Selesai' ? ($mapSelesai[$su->id_servis_unit] ?? $su->tanggal_estimasi_selesai) : $su->tanggal_estimasi_selesai),
                'status'            => $su->status,
                'garansi_hari'      => (int) $su->masa_garansi_hari,
                'nota'              => 1,
                'items'             => $su->details->map(fn ($dt) => [
                    'jenis'  => $dt->jenis,
                    'uraian' => $dt->uraian,
                    'qty'    => (int) $dt->qty,
                    'harga'  => (int) $dt->harga_satuan,
                ])->values()->all(),
            ])->values()->all(),
        ];
    } else {
        $def = [
            'konsumen_id' => '', 'tgl_masuk' => now()->format('Y-m-d'), 'id_cabang' => $cabangBawaan,
            'cabang_lainnya' => '', 'teknisi' => '',
            'notas' => [
                1 => ['diskon' => 0, 'metode_pembayaran' => '', 'status_pembayaran' => 'Belum Lunas', 'jumlah_dp' => ''],
            ],
            'units' => [$unitKosong],
        ];
    }

    // Tiket lain milik pelanggan yang sama yang boleh digabung ke tiket ini (hanya di form ubah)
    $kandidatGabung = ($edit && isset($gabungKandidat))
        ? collect($gabungKandidat->get($t->id_konsumen, []))->where('id_servis', '!=', $t->id_servis)
        : collect();
    $gabungDipilih  = $pakaiOld ? array_map('strval', (array) old('gabung_tiket', [])) : [];

    $v         = fn ($k) => $pakaiOld ? old($k, $def[$k] ?? '') : ($def[$k] ?? '');
    $initUnits = $pakaiOld ? old('units', $def['units']) : $def['units'];
    $initNotas = $pakaiOld ? old('notas', $def['notas']) : $def['notas'];
    $judul     = $edit ? 'Ubah Registrasi Servis — ' . $t->no_tiket : 'Form Registrasi Unit Servis Baru';
@endphp

@once
<style>
    .reg-header { background:#1e293b; color:#fff; border-bottom:0; }
    .reg-header .modal-title { font-weight:700; font-size:1.05rem; }
    /* Tombol X: putih, tanpa kotak */
    .reg-header .close { color:#fff !important; opacity:1; text-shadow:none; background:transparent !important; border:0 !important; box-shadow:none !important; outline:none !important; padding:0; margin:0 0 0 auto; font-size:1.7rem; line-height:1; }
    .reg-header .close:hover, .reg-header .close:focus { color:#fff !important; opacity:.75; background:transparent !important; box-shadow:none !important; outline:none !important; }
    .reg-body { background:#f8fafc; padding:1.25rem 1.5rem; }
    .reg-judul { display:flex; align-items:center; justify-content:space-between; gap:8px; margin:.25rem 0 .9rem; padding-bottom:.45rem; border-bottom:2px solid #dbeafe; font-weight:800; font-size:.8rem; letter-spacing:.6px; text-transform:uppercase; color:#1e3a8a; }
    .reg-sub-judul { font-weight:700; font-size:.75rem; letter-spacing:.4px; text-transform:uppercase; color:#1d4ed8; margin-bottom:.6rem; }
    .reg-label { display:block; margin-bottom:.3rem; font-size:.72rem; font-weight:700; letter-spacing:.4px; text-transform:uppercase; color:#334155; }
    .reg-hint { font-size:.72rem; font-weight:500; text-transform:none; letter-spacing:0; color:#64748b; }
    .reg-unit { margin-bottom:16px; padding:16px 18px 10px; background:#fff; border:1.5px solid #cbd5e1; border-left:5px solid #1e3a8a; border-radius:10px; box-shadow:0 2px 6px rgba(30,58,138,.08); }
    .reg-unit-head { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:12px; padding-bottom:8px; border-bottom:1px solid #e2e8f0; }
    .reg-unit-judul { font-weight:800; color:#1e3a8a; font-size:.95rem; }
    .unit-baru { margin-bottom:12px; padding:12px 14px 2px; background:#eff6ff; border:1px dashed #93c5fd; border-radius:8px; }
    .reg-cek { display:inline-flex; align-items:center; gap:6px; margin:0 16px 4px 0; font-size:.85rem; font-weight:500; color:#0f172a; cursor:pointer; }
    .reg-sec { margin-bottom:10px; }
    .reg-sec-head { display:flex; align-items:center; justify-content:space-between; margin-bottom:6px; font-weight:700; font-size:.85rem; color:#1e293b; }
    .reg-row, .reg-row-head { display:grid; grid-template-columns:minmax(0,1fr) 80px 140px 140px 36px; gap:8px; align-items:center; margin-bottom:6px; }
    .reg-row-head { margin-top:4px; font-size:.68rem; font-weight:700; letter-spacing:.4px; text-transform:uppercase; color:#64748b; }
    .reg-row .btn { padding:.2rem .45rem; }
    .reg-total-baris { background:#f1f5f9 !important; font-weight:600; text-align:right; }
    .reg-unit-sub { font-weight:800; color:#1e3a8a; }
    .reg-ringkas { padding:16px 18px 6px; background:#fff; border:1.5px solid #cbd5e1; border-radius:10px; }
    .reg-nota { margin-bottom:14px; padding:14px 18px 4px; background:#fff; border:1.5px solid #cbd5e1; border-left:5px solid #b91c1c; border-radius:10px; box-shadow:0 2px 6px rgba(185,28,28,.07); }
    .reg-nota-head { display:flex; align-items:baseline; justify-content:space-between; gap:8px; flex-wrap:wrap; margin-bottom:10px; padding-bottom:8px; border-bottom:1px solid #e2e8f0; }
    .reg-nota-judul { font-weight:800; color:#b91c1c; font-size:.95rem; }
    .reg-nota-unit { font-size:.8rem; font-weight:600; color:#475569; }
    .reg-grand { font-size:1.4rem; font-weight:800; color:#1e3a8a; line-height:1.2; }
    .reg-subtotal { font-size:1.05rem; font-weight:700; color:#334155; }
    .reg-error { margin-bottom:14px; padding:10px 14px; background:#fee2e2; border:1px solid #fecaca; border-left:4px solid #dc2626; border-radius:8px; color:#991b1b; font-size:.85rem; }
    .reg-gabung { margin-bottom:16px; padding:14px 18px 8px; background:#fff; border:1.5px dashed #94a3b8; border-radius:10px; }
    .reg-gabung-item { display:flex; align-items:flex-start; gap:10px; margin:0 0 8px; padding:8px 12px; border:1px solid #e2e8f0; border-radius:8px; background:#f8fafc; cursor:pointer; font-size:.85rem; color:#0f172a; font-weight:500; }
    .reg-gabung-item input { margin-top:4px; flex-shrink:0; }
    .reg-gabung-item small { display:block; color:#64748b; }
    .reg-info { margin:-.4rem 0 .9rem; padding:8px 12px; background:#eff6ff; border:1px solid #bfdbfe; border-radius:8px; color:#1e3a8a; font-size:.8rem; }

    /* ===== Dialog konfirmasi (gaya sama dengan modal hapus) ===== */
    .kf-overlay { position:fixed; inset:0; z-index:10000; display:flex; align-items:center; justify-content:center; padding:16px; background:rgba(2,6,23,.65); backdrop-filter:blur(2px); }
    .kf-box { width:100%; max-width:500px; padding:24px 28px; text-align:center; color:#fff; background:#0f172a; border:1px solid #1e293b; border-radius:16px; box-shadow:0 25px 50px -12px rgba(0,0,0,.7); font-family:'Inter', system-ui, -apple-system, sans-serif; animation:kfMasuk .2s ease-out; }
    @keyframes kfMasuk { from { opacity:0; transform:scale(.92); } to { opacity:1; transform:scale(1); } }
    .kf-ikon { width:60px; height:60px; margin:0 auto 14px; display:flex; align-items:center; justify-content:center; font-size:1.3rem; color:#f43f5e; background:rgba(244,63,94,.15); border:1px solid rgba(244,63,94,.45); border-radius:50%; }
    .kf-ikon.kf-info { color:#fbbf24; background:rgba(251,191,36,.15); border-color:rgba(251,191,36,.45); }
    .kf-judul { margin:0 0 6px; font-size:1.15rem; font-weight:700; color:#fff; }
    .kf-pesan { margin:0 0 18px; font-size:.8rem; line-height:1.5; color:#e2e8f0; }
    .kf-aksi { display:flex; justify-content:center; gap:10px; }
    .kf-btn { padding:8px 20px; font-size:.85rem; font-weight:700; border-radius:999px; cursor:pointer; transition:filter .15s ease, background-color .15s ease; }
    .kf-btn-batal { color:#fff; background:transparent; border:1px solid #fff; }
    .kf-btn-batal:hover { background:rgba(255,255,255,.1); }
    .kf-btn-ya { color:#fff; background:#ef4444; border:1px solid #ef4444; }
    .kf-btn-ya:hover { filter:brightness(1.1); }

    /* ===== Dropdown dengan kolom pencarian ===== */
    .cs-wrap { position:relative; }
    .cs-native { position:absolute !important; left:0; bottom:0; width:1px !important; height:1px !important; padding:0 !important; border:0 !important; opacity:0 !important; pointer-events:none !important; }
    .cs-trigger { position:relative; display:block; background-color:#ffffff; cursor:pointer; user-select:none; }
    .cs-label { display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; padding-right:22px; }
    .cs-label.cs-placeholder { color:#64748b; font-weight:400; }
    .cs-caret { position:absolute; right:12px; top:50%; transform:translateY(-50%); font-size:.7rem; color:#64748b; pointer-events:none; }
    .cs-panel { display:none; position:absolute; left:0; right:0; top:calc(100% + 4px); z-index:1060; background:#ffffff; border:1px solid #cbd5e1; border-radius:6px; box-shadow:0 10px 25px -5px rgba(0,0,0,.2); padding:8px; }
    .cs-wrap.cs-open .cs-panel { display:block; }
    .cs-search { width:100%; border:1px solid #cbd5e1; border-radius:6px; padding:.4rem .65rem; font-size:.9rem; color:#0f172a; outline:none; margin-bottom:6px; }
    .cs-search:focus { border-color:#3b82f6; box-shadow:0 0 0 .15rem rgba(59,130,246,.2); }
    .cs-list { max-height:220px; overflow-y:auto; margin:0; padding:0; list-style:none; }
    .cs-item { padding:7px 10px; font-size:.92rem; font-weight:500; color:#0f172a; border-radius:4px; cursor:pointer; }
    .cs-item:hover, .cs-item.cs-active { background:#e0f2fe; }
    .cs-item.cs-selected { color:#1d4ed8; font-weight:700; }
    .cs-item.cs-disabled { color:#94a3b8; cursor:not-allowed; }
    .cs-item.cs-disabled:hover { background:transparent; }
    /* Pilihan "+ Unit baru": selalu tampil di bagian atas daftar, tidak ikut tersaring pencarian */
    .cs-item.cs-baru { color:#1d4ed8; font-weight:700; border-bottom:1px dashed #cbd5e1; border-radius:4px 4px 0 0; margin-bottom:2px; }
    .cs-empty { padding:8px 10px; font-size:.85rem; color:#64748b; }
    @media (max-width: 767px) {
        .reg-row, .reg-row-head { grid-template-columns:1fr 70px 1fr 36px; }
        .reg-row .reg-total-baris, .reg-row-head span:nth-child(4) { display:none; }
    }
</style>
@endonce

<div class="modal fade crm-wrapper" id="{{ $modalId }}" tabindex="-1" role="dialog" aria-labelledby="{{ $modalId }}Label" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" role="document">
        <form method="POST" action="{{ $action }}" class="modal-content reg-form" data-mode="{{ $edit ? 'edit' : 'create' }}" autocomplete="off" novalidate style="border-radius:10px; border:0;">
            @csrf
            @if($edit) @method('PUT') @endif
            <input type="hidden" name="_form" value="{{ $formKey }}">

            <div class="modal-header reg-header">
                <h5 class="modal-title" id="{{ $modalId }}Label"><i class="fas fa-clipboard-check mr-2"></i> {{ $judul }}</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
            </div>

            <div class="modal-body reg-body">

                @if($pakaiOld && $errors->any())
                    <div class="reg-error">
                        <strong><i class="fas fa-exclamation-triangle mr-1"></i> Data belum bisa disimpan:</strong>
                        <ul class="mb-0 mt-1 pl-4">
                            @foreach($errors->all() as $pesanError)
                                <li>{{ $pesanError }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- ============ 1. NAMA, TANGGAL, CABANG ============ --}}
                <div class="reg-judul"><span><i class="fas fa-info-circle mr-2"></i>Informasi Tiket &amp; Pelanggan</span></div>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="reg-label">No. Tiket / SPK</label>
                        <input type="text" class="form-control crm-form-control" value="{{ $edit ? $t->no_tiket : $noTiketBerikut }}" readonly style="background:#e2e8f0;">
                        @unless($edit)<small class="reg-hint">*Nomor SPK tergenerasi otomatis saat data disimpan</small>@endunless
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="reg-label">Cabang <span class="text-danger">*</span></label>
                        <select name="id_cabang" class="form-control crm-form-control">
                            @foreach($cabang as $c)
                                <option value="{{ $c->id_cabang }}" data-nama="{{ $c->nama_cabang }}" @selected((string) $v('id_cabang') === (string) $c->id_cabang)>{{ $c->nama_cabang }}</option>
                            @endforeach
                        </select>
                        <input type="text" name="cabang_lainnya" class="form-control crm-form-control mt-2 cabang-lain" style="display:none;" maxlength="45" placeholder="Ketik nama cabang" value="{{ $v('cabang_lainnya') }}">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="reg-label">Tanggal Service <span class="text-danger">*</span></label>
                        <input type="date" name="tgl_masuk" class="form-control crm-form-control" value="{{ $v('tgl_masuk') }}">
                    </div>
                    <div class="col-12 mb-3">
                        <label class="reg-label">Nama Pelanggan <span class="text-danger">*</span></label>
                        {{-- data-cari = dropdown dengan kolom pencarian. Teks pilihan memuat KODE, nama, dan no. WhatsApp --}}
                        <select name="konsumen_id" class="form-control crm-form-control" data-cari="Cari kode / nama / no. WhatsApp pelanggan...">
                            <option value="">-- Pilih Konsumen --</option>
                            @foreach($konsumen as $k)
                                <option value="{{ $k->id_konsumen }}" @selected((string) $v('konsumen_id') === (string) $k->id_konsumen)>{{ $k->kode_konsumen ? $k->kode_konsumen . ' — ' : '' }}{{ $k->nama }} — {{ $k->no_whatsapp }}</option>
                            @endforeach
                        </select>
                        <small class="reg-hint">*Cari dengan kode, nama, atau no. WhatsApp. Konsumen belum ada? Tambahkan dulu di menu Data Konsumen</small>
                    </div>
                </div>

                {{-- ============ 2. UNIT (bisa ditambah) ============ --}}
                <div class="reg-judul mt-2">
                    <span><i class="fas fa-box-open mr-2"></i>Unit Servis</span>
                    <button type="button" class="btn btn-sm btn-primary rounded-pill px-3" data-act="tambah-unit"><i class="fas fa-plus mr-1"></i> Tambah Unit</button>
                </div>
                <div class="reg-units"></div>
                <div class="text-center mb-3">
                    <button type="button" class="btn btn-outline-primary rounded-pill px-4" data-act="tambah-unit">
                        <i class="fas fa-plus mr-1"></i> Tambah Unit Lagi
                    </button>
                </div>

                {{-- ============ 2b. GABUNGKAN TIKET / NOTA LAIN (hanya form ubah) ============ --}}
                @if($edit)
                    <div class="reg-gabung">
                        <div class="reg-sub-judul"><i class="fas fa-object-group mr-1"></i> Gabungkan Tiket / Nota Lain</div>

                        @if($kandidatGabung->isEmpty())
                            <small class="reg-hint d-block mb-2">
                                *Belum ada tiket lain milik pelanggan ini yang bisa digabung. Syaratnya: pelanggan sama dan belum ada pembayaran (Belum Lunas, tanpa DP).
                            </small>
                        @else
                            <small class="reg-hint d-block mb-2">
                                *Nota sudah terlanjur dipisah? Centang tiket di bawah untuk disatukan ke tiket ini. Unit, biaya, dan diskonnya ikut dijumlahkan ke total tiket ini saat disimpan,
                                lalu nomor tiket dan invoice tiket yang digabung dihapus. Teknisi dan tanggal service mengikuti tiket ini. Hanya tiket pelanggan ini yang belum ada pembayaran (Belum Lunas, tanpa DP) yang bisa digabung.
                            </small>
                            @foreach($kandidatGabung as $kd)
                                <label class="reg-gabung-item">
                                    <input type="checkbox" name="gabung_tiket[]" value="{{ $kd->id_servis }}" @checked(in_array((string) $kd->id_servis, $gabungDipilih, true))>
                                    <span>
                                        <strong>{{ $kd->no_tiket }}</strong>
                                        &mdash; {{ $kd->units->count() }} unit, biaya Rp {{ number_format((int) $kd->units->sum(fn ($su) => $su->details->sum('subtotal')), 0, ',', '.') }}
                                        <small>{{ $kd->units->map(fn ($su) => $su->label_unit)->implode(', ') }}</small>
                                    </span>
                                </label>
                            @endforeach
                        @endif
                    </div>
                @endif

                {{-- ============ 3. TEKNISI & PEMBAYARAN PER NOTA ============ --}}
                <div class="reg-judul mt-4"><span><i class="fas fa-wallet mr-2"></i>Penugasan &amp; Pembayaran</span></div>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="reg-label">Teknisi <span class="text-danger">*</span></label>
                        <select name="teknisi" class="form-control crm-form-control" data-cari="Cari nama teknisi...">
                            <option value="">-- Pilih Teknisi --</option>
                            @foreach($teknisi as $nama)
                                <option value="{{ $nama }}" @selected((string) $v('teknisi') === (string) $nama)>{{ $nama }}</option>
                            @endforeach
                        </select>
                        <small class="reg-hint">*Teknisi belum ada? Tambahkan dulu di menu Data Teknisi</small>
                    </div>
                </div>

                {{-- Kartu pembayaran dibuat otomatis oleh JavaScript: satu kartu untuk tiap nota --}}
                <div class="reg-notas"></div>

                <script type="application/json" class="reg-init">{!! json_encode(['units' => $initUnits, 'notas' => $initNotas], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
            </div>

            <div class="modal-footer bg-white">
                <button type="button" class="btn btn-light px-4 border" data-dismiss="modal">Batalkan</button>
                <button type="submit" class="btn btn-primary px-4 fw-bold"><i class="fas fa-check-circle mr-1"></i> Simpan Data Registrasi</button>
            </div>
        </form>
    </div>
</div>

@once
    @php
        $regData = [
            'konsumen' => $konsumen->map(fn ($k) => [
                'id'    => $k->id_konsumen,
                'nama'  => $k->nama,
                'units' => $k->unit->map(fn ($u) => [
                    'id'    => $u->id_unit,
                    'label' => trim($u->nama_jenis . ' ' . $u->merek) . ($u->tipe_model ? ' (' . $u->tipe_model . ')' : ''),
                    'busy'  => in_array($u->id_unit, $unitSibuk),
                ])->values()->all(),
            ])->values()->all(),
            'jenis'       => $jenisUnit,
            'garansi'     => $garansiList,
        ];
    @endphp
    <script>
        window.REG_DATA = {!! json_encode($regData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!};
    </script>
    @verbatim
    <script>
    (function () {
        'use strict';

        var D = window.REG_DATA || { konsumen: [], jenis: [], garansi: [] };
        var JENIS_BIAYA = [['Jasa', 'Jasa Service'], ['Sparepart', 'Sparepart'], ['Transport', 'Transport']];

        // ---------- helper ----------
        function esc(s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }
        function rp(n) { return 'Rp ' + String(Math.round(n) || 0).replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
        function num(v) { var n = parseInt(v, 10); return isNaN(n) ? 0 : n; }
        function daftar(x) {
            if (!x) return [];
            if (Array.isArray(x)) return x;
            return Object.keys(x).map(function (k) { return x[k]; });
        }
        function opsi(items, nilai, kosong) {
            var h = kosong ? '<option value="">' + esc(kosong) + '</option>' : '';
            items.forEach(function (it) {
                var v = Array.isArray(it) ? it[0] : it;
                var l = Array.isArray(it) ? it[1] : it;
                h += '<option value="' + esc(v) + '"' + (String(v) === String(nilai) ? ' selected' : '') + '>' + esc(l) + '</option>';
            });
            return h;
        }
        function unitsOf(kid) {
            for (var i = 0; i < D.konsumen.length; i++) {
                if (String(D.konsumen[i].id) === String(kid)) return D.konsumen[i].units;
            }
            return [];
        }

        // ---------- tanggal hari ini (format kalender yyyy-mm-dd) ----------
        function hariIni() {
            var t = new Date();
            var b = String(t.getMonth() + 1); if (b.length < 2) b = '0' + b;
            var h = String(t.getDate());      if (h.length < 2) h = '0' + h;
            return t.getFullYear() + '-' + b + '-' + h;
        }

        // ---------- dropdown dengan kolom pencarian (untuk <select data-cari="...">) ----------
        // <select> aslinya tetap dipakai untuk kirim data, jadi validasi & controller tidak berubah.
        function buatCari(sel) {
            if (sel.getAttribute('data-cs-siap')) return;
            sel.setAttribute('data-cs-siap', '1');

            var wrap = document.createElement('div');
            wrap.className = 'cs-wrap';
            sel.parentNode.insertBefore(wrap, sel);
            wrap.appendChild(sel);
            sel.classList.add('cs-native');
            sel.tabIndex = -1;

            var trigger = document.createElement('div');
            trigger.className = 'form-control crm-form-control cs-trigger';
            trigger.tabIndex = 0;
            var label = document.createElement('span');
            label.className = 'cs-label';
            var caret = document.createElement('i');
            caret.className = 'fas fa-chevron-down cs-caret';
            trigger.appendChild(label);
            trigger.appendChild(caret);

            var panel = document.createElement('div');
            panel.className = 'cs-panel';
            var cari = document.createElement('input');
            cari.type = 'text';
            cari.className = 'cs-search';
            cari.autocomplete = 'off';
            cari.placeholder = sel.getAttribute('data-cari') || 'Cari...';
            var list = document.createElement('ul');
            list.className = 'cs-list';
            panel.appendChild(cari);
            panel.appendChild(list);

            wrap.appendChild(trigger);
            wrap.appendChild(panel);

            var tampil = [];   // opsi yang sedang tampil
            var aktif = -1;    // indeks yang disorot

            function teks(o) { return (o.text || '').replace(/\s+/g, ' ').trim(); }

            function segarkanLabel() {
                var o = sel.options[sel.selectedIndex];
                label.textContent = o ? teks(o) : '';
                label.classList.toggle('cs-placeholder', !sel.value);
            }

            function gambar(kata) {
                kata = (kata || '').toLowerCase();
                list.innerHTML = '';
                tampil = [];
                Array.prototype.forEach.call(sel.options, function (o) {
                    if (!o.value) return; // lewati opsi placeholder
                    // Pilihan "+ Unit baru" selalu tampil, tidak ikut tersaring oleh kata pencarian
                    if (o.value !== 'baru' && kata && teks(o).toLowerCase().indexOf(kata) === -1) return;
                    tampil.push(o);
                });

                if (!tampil.length) {
                    var kosong = document.createElement('li');
                    kosong.className = 'cs-empty';
                    kosong.textContent = 'Tidak ditemukan.';
                    list.appendChild(kosong);
                    aktif = -1;
                    return;
                }

                tampil.forEach(function (o, i) {
                    var li = document.createElement('li');
                    li.className = 'cs-item' + (o.value === sel.value ? ' cs-selected' : '') + (o.disabled ? ' cs-disabled' : '') + (o.value === 'baru' ? ' cs-baru' : '');
                    li.textContent = teks(o);
                    li.addEventListener('mousedown', function (e) { e.preventDefault(); pilih(o); });
                    li.addEventListener('mouseenter', function () { sorot(i); });
                    list.appendChild(li);
                });
                sorot(0);
            }

            function sorot(i) {
                var items = list.querySelectorAll('.cs-item');
                if (!items.length) return;
                if (i < 0) i = items.length - 1;
                if (i >= items.length) i = 0;
                Array.prototype.forEach.call(items, function (el) { el.classList.remove('cs-active'); });
                items[i].classList.add('cs-active');
                items[i].scrollIntoView({ block: 'nearest' });
                aktif = i;
            }

            function pilih(o) {
                if (o.disabled) return;   // pilihan yang terkunci tidak bisa dipilih
                sel.value = o.value;
                sel.dispatchEvent(new Event('change', { bubbles: true }));
                tutup();
            }

            function buka() {
                wrap.classList.add('cs-open');
                cari.value = '';
                gambar('');
                setTimeout(function () { cari.focus(); }, 0);
            }

            function tutup() {
                wrap.classList.remove('cs-open');
            }

            trigger.addEventListener('click', function () {
                wrap.classList.contains('cs-open') ? tutup() : buka();
            });
            trigger.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') {
                    e.preventDefault();
                    buka();
                }
            });

            cari.addEventListener('input', function () { gambar(cari.value); });
            cari.addEventListener('keydown', function (e) {
                if (e.key === 'ArrowDown') { e.preventDefault(); sorot(aktif + 1); }
                else if (e.key === 'ArrowUp') { e.preventDefault(); sorot(aktif - 1); }
                else if (e.key === 'Enter') {
                    e.preventDefault(); // jangan ikut mengirim form
                    if (aktif > -1 && tampil[aktif]) pilih(tampil[aktif]);
                }
                else if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation(); // jangan ikut menutup modal
                    tutup();
                    trigger.focus();
                }
            });

            // Klik di luar = tutup
            document.addEventListener('mousedown', function (e) {
                if (!wrap.contains(e.target)) tutup();
            });

            // Jika nilai select berubah dari luar, tampilan ikut menyesuaikan
            sel.addEventListener('change', segarkanLabel);
            sel._csRefresh = segarkanLabel;   // dipanggil setelah isi pilihan dibuat ulang

            // Modal ditutup = tutup juga daftar pilihannya
            var modal = sel.closest('.modal');
            if (modal && window.jQuery) window.jQuery(modal).on('hidden.bs.modal', tutup);

            segarkanLabel();
        }

        function aktifkanCari(root) {
            Array.prototype.forEach.call(root.querySelectorAll('select[data-cari]'), buatCari);
        }

        // ---------- daftar id unit yang sudah dipilih di blok unit LAIN (supaya tidak dobel) ----------
        function idTerpakai(form, kecuali) {
            var hasil = [];
            form.querySelectorAll('.reg-unit').forEach(function (b) {
                if (b === kecuali) return;
                var s = b.querySelector('[data-role="pilih-unit"]');
                var v = s ? s.value : '';
                if (v && v !== 'baru') hasil.push(String(v));
            });
            return hasil;
        }

        // ---------- isi dropdown "Nama Unit" sesuai pelanggan ----------
        function isiPilihUnit(form, blok, pilih) {
            var sel  = blok.querySelector('[data-role="pilih-unit"]');
            var kid  = form.querySelector('[name="konsumen_id"]').value;
            var awal = blok.getAttribute('data-awal');
            var terpakai = idTerpakai(form, blok);   // unit yang sudah dipilih di blok unit lain
            var h = '<option value="">' + (kid ? '-- Pilih unit milik pelanggan --' : '-- Pilih pelanggan dulu --') + '</option>';

            // "+ Unit baru" ditaruh paling atas supaya mudah ditemukan tanpa perlu menggulir daftar
            h += '<option value="baru"' + (pilih === 'baru' ? ' selected' : '') + (kid ? '' : ' disabled') + '>+ Unit baru (belum terdaftar)</option>';

            unitsOf(kid).forEach(function (u) {
                // Unit yang sudah dipilih di unit lain tidak ditampilkan lagi (kecuali pilihan blok ini sendiri)
                if (terpakai.indexOf(String(u.id)) !== -1 && String(u.id) !== String(pilih)) return;

                var terkunci = u.busy && String(u.id) !== String(awal);
                h += '<option value="' + esc(u.id) + '"' + (String(u.id) === String(pilih) ? ' selected' : '') + (terkunci ? ' disabled' : '') + '>'
                   + esc(u.label + (u.busy ? ' (sedang diservis)' : '')) + '</option>';
            });
            sel.innerHTML = h;
            if (sel._csRefresh) sel._csRefresh();   // perbarui tulisan di dropdown pencarian
        }

        // ---------- bangun ulang dropdown "Nama Unit" di semua blok (pilihan masing-masing dipertahankan) ----------
        function segarkanPilihan(form, kecuali) {
            form.querySelectorAll('.reg-unit').forEach(function (b) {
                if (b === kecuali) return;
                var cur = b.querySelector('[data-role="pilih-unit"]').value;
                isiPilihUnit(form, b, cur);
            });
        }

        // ---------- tampilkan/sembunyikan bagian unit baru & jenis "Lainnya" ----------
        function aturUnit(blok) {
            var pilih = blok.querySelector('[data-role="pilih-unit"]').value;
            var baru  = pilih === 'baru';
            blok.querySelector('.unit-baru').style.display = baru ? '' : 'none';

            var lain = blok.querySelector('[data-role="jenis-unit"]').value === 'Lainnya';
            blok.querySelector('.jenis-lain-wrap').style.display = (baru && lain) ? '' : 'none';

            var iv = blok.querySelector('[data-role="interval"]');
            if (lain) { iv.value = 0; iv.readOnly = true; } else { iv.readOnly = false; }
        }

        // ---------- template satu unit ----------
        function htmlUnit(i, d) {
            var p   = 'units[' + i + ']';

            var sec = JENIS_BIAYA.map(function (j) {
                return '<div class="reg-sec" data-jenis="' + j[0] + '">'
                     + '<div class="reg-sec-head"><span>' + j[1] + '</span>'
                     + '<button type="button" class="btn btn-sm btn-outline-primary" data-act="tambah-item" data-jenis="' + j[0] + '" title="Tambah baris ' + j[1] + '"><i class="fas fa-plus"></i></button></div>'
                     + '<div class="reg-rows"></div></div>';
            }).join('');

            var garansiOps = D.garansi.map(function (g) { return [g, g > 0 ? g + ' Hari' : 'Tanpa Garansi']; });
            var statusOps  = ['Pending', 'Selesai'];

            return ''
              + '<div class="reg-unit-head"><span class="reg-unit-judul"><i class="fas fa-box-open mr-2"></i>Unit <span class="reg-unit-no"></span></span>'
              + '<button type="button" class="btn btn-sm btn-outline-danger" data-act="hapus-unit"><i class="fas fa-trash mr-1"></i> Hapus Unit</button></div>'
              + '<input type="hidden" name="' + p + '[id_servis_unit]" value="' + esc(d.id_servis_unit || '') + '">'

              + '<div class="row">'
              +   '<div class="col-md-7 mb-3"><label class="reg-label">Nama Unit <span class="text-danger">*</span></label>'
              +     '<select class="form-control crm-form-control" name="' + p + '[id_unit]" data-role="pilih-unit" data-cari="Cari unit milik pelanggan..."></select></div>'
              +   '<div class="col-md-5 mb-3"><label class="reg-label">Tanggal Closing</label>'
              +     '<input type="date" class="form-control crm-form-control" name="' + p + '[tgl_closing]" data-role="tgl-closing" value="' + esc(d.tgl_closing || '') + '"></div>'
              + '</div>'

              + '<div class="unit-baru" style="display:none;">'
              +   '<div class="reg-sub-judul">Data Unit Baru</div>'
              +   '<div class="row">'
              +     '<div class="col-md-4 mb-3"><label class="reg-label">Jenis Unit <span class="text-danger">*</span></label>'
              +       '<select class="form-control crm-form-control" name="' + p + '[jenis_unit]" data-role="jenis-unit">' + opsi(D.jenis, d.jenis_unit || D.jenis[0]) + '</select></div>'
              +     '<div class="col-md-4 mb-3 jenis-lain-wrap" style="display:none;"><label class="reg-label">Ketik Jenis Unit <span class="text-danger">*</span></label>'
              +       '<input type="text" class="form-control crm-form-control" name="' + p + '[jenis_unit_lainnya]" maxlength="45" value="' + esc(d.jenis_unit_lainnya || '') + '" placeholder="mis. Kulkas"></div>'
              +     '<div class="col-md-4 mb-3"><label class="reg-label">Merek</label>'
              +       '<input type="text" class="form-control crm-form-control" name="' + p + '[merek]" maxlength="45" value="' + esc(d.merek || '') + '" placeholder="Ketik merek"></div>'
              +     '<div class="col-md-4 mb-3"><label class="reg-label">Model / Tipe</label>'
              +       '<input type="text" class="form-control crm-form-control" name="' + p + '[tipe_model]" maxlength="45" value="' + esc(d.tipe_model || '') + '" placeholder="mis. Inverter 1 PK"></div>'
              +     '<div class="col-md-4 mb-3"><label class="reg-label">Garansi Brand</label>'
              +       '<input type="text" class="form-control crm-form-control" name="' + p + '[garansi_brand]" maxlength="45" value="' + esc(d.garansi_brand || '') + '" placeholder="Kosongkan jika tidak ada"></div>'
              +     '<div class="col-md-4 mb-3"><label class="reg-label">Interval Perawatan (bulan)</label>'
              +       '<input type="number" min="0" max="60" class="form-control crm-form-control" name="' + p + '[interval_bulan]" data-role="interval" value="' + esc(d.interval_bulan == null ? '' : d.interval_bulan) + '" placeholder="mis. 3"></div>'
              +   '</div>'
              + '</div>'

              + '<div class="mb-3"><label class="reg-label">Keluhan / Kendala Utama <span class="text-danger">*</span> <span class="reg-hint">(tidak ikut tercetak di invoice)</span></label>'
              +   '<textarea class="form-control crm-form-control" rows="2" name="' + p + '[keluhan]" maxlength="1000" placeholder="Catat keluhan perbaikan dari pelanggan...">' + esc(d.keluhan || '') + '</textarea></div>'

              + '<div class="reg-row-head"><span>Keterangan</span><span>Qty</span><span>Harga</span><span>Total</span><span></span></div>'
              + sec

              + '<div class="row mt-3">'
              +   '<div class="col-md-3 mb-3"><label class="reg-label">Garansi Servis</label>'
              +     '<select class="form-control crm-form-control" name="' + p + '[garansi_hari]">' + opsi(garansiOps, d.garansi_hari == null ? 0 : d.garansi_hari) + '</select></div>'
              +   '<div class="col-md-3 mb-3"><label class="reg-label">Status</label>'
              +     '<select class="form-control crm-form-control" name="' + p + '[status]" data-role="status-unit">' + opsi(statusOps, d.status || 'Pending') + '</select></div>'
              +   '<div class="col-md-3 mb-3 nota-col"><label class="reg-label">Masuk Nota</label>'
              +     '<select class="form-control crm-form-control" name="' + p + '[nota]" data-role="nota" data-nilai="' + esc(d.nota || 1) + '"></select></div>'
              +   '<div class="col-md-3 mb-3 text-md-right"><label class="reg-label">Subtotal Unit Ini</label><div class="reg-unit-sub">Rp 0</div></div>'
              + '</div>';
        }

        // ---------- satu baris biaya ----------
        function barisItem(form, blok, jenis, d) {
            d = d || {};
            var i  = blok.getAttribute('data-i');
            var n  = ++form._r;
            var nm = 'units[' + i + '][items][' + n + ']';
            var div = document.createElement('div');
            div.className = 'reg-row';
            div.innerHTML =
                '<input type="hidden" name="' + nm + '[jenis]" value="' + esc(jenis) + '">'
              + '<input type="text" class="form-control crm-form-control" name="' + nm + '[uraian]" maxlength="60" placeholder="Ket." value="' + esc(d.uraian || '') + '">'
              + '<input type="number" min="1" class="form-control crm-form-control" data-role="qty" name="' + nm + '[qty]" value="' + esc(d.qty || 1) + '">'
              + '<input type="number" min="0" class="form-control crm-form-control" data-role="harga" name="' + nm + '[harga]" value="' + esc(d.harga == null ? '' : d.harga) + '" placeholder="0">'
              + '<input type="text" class="form-control crm-form-control reg-total-baris" data-role="total" readonly value="Rp 0">'
              + '<button type="button" class="btn btn-sm btn-outline-danger" data-act="hapus-item" title="Hapus baris"><i class="fas fa-times"></i></button>';
            blok.querySelector('.reg-sec[data-jenis="' + jenis + '"] .reg-rows').appendChild(div);
        }

        // ---------- tambah satu unit ----------
        function tambahUnit(form, d) {
            d = d || {};
            var i = ++form._u;
            var blok = document.createElement('div');
            blok.className = 'reg-unit';
            blok.setAttribute('data-i', i);
            blok.setAttribute('data-awal', d.id_servis_unit ? String(d.id_unit || '') : '');
            blok.innerHTML = htmlUnit(i, d);
            form.querySelector('.reg-units').appendChild(blok);

            var pilih = String(d.id_unit) === 'baru' ? 'baru' : (d.id_unit ? String(d.id_unit) : '');
            isiPilihUnit(form, blok, pilih);

            var items = daftar(d.items);
            JENIS_BIAYA.forEach(function (j) {
                var list = items.filter(function (x) { return x && x.jenis === j[0]; });
                if (!list.length) list = [{}];
                list.forEach(function (x) { barisItem(form, blok, j[0], x); });
            });

            aturUnit(blok);
            aktifkanCari(blok);   // kolom pencarian untuk dropdown "Nama Unit"
            return blok;
        }

        function nomorUnit(form) {
            form.querySelectorAll('.reg-unit-no').forEach(function (s, idx) { s.textContent = idx + 1; });
        }

        // ---------- pilihan "Masuk Nota": Nota 1 .. Nota N (N = jumlah unit) ----------
        function isiOpsiNota(form) {
            var n = Math.max(form.querySelectorAll('.reg-unit').length, 1);

            form.querySelectorAll('[data-role="nota"]').forEach(function (sel) {
                var cur = parseInt(sel.value, 10) || parseInt(sel.getAttribute('data-nilai'), 10) || 1;
                if (cur > n) cur = n;

                var h = '';
                for (var k = 1; k <= n; k++) {
                    h += '<option value="' + k + '"' + (k === cur ? ' selected' : '') + '>Nota ' + k + '</option>';
                }
                sel.innerHTML = h;
                sel.setAttribute('data-nilai', cur);
            });

            // Pilihan nota hanya perlu tampil kalau unitnya lebih dari satu
            form.querySelectorAll('.nota-col').forEach(function (c) { c.style.display = n > 1 ? '' : 'none'; });
        }

        // ---------- kartu pembayaran untuk satu nota ----------
        function buatKartuNota(form, k) {
            var s  = (form._notaInit && form._notaInit[k]) || {};
            var nm = 'notas[' + k + ']';
            var div = document.createElement('div');
            div.className = 'reg-nota';
            div.setAttribute('data-k', k);
            div.innerHTML =
                '<div class="reg-nota-head"><span class="reg-nota-judul"></span><span class="reg-nota-unit"></span></div>'
              + '<div class="row">'
              +   '<div class="col-md-4 mb-3"><label class="reg-label">Diskon (Rp)</label>'
              +     '<input type="number" min="0" class="form-control crm-form-control" name="' + nm + '[diskon]" data-role="diskon" value="' + esc(s.diskon == null ? 0 : s.diskon) + '" placeholder="0">'
              +     '<small class="text-danger nota-warn" style="display:none;">Diskon melebihi total biaya.</small></div>'
              +   '<div class="col-md-4 mb-3"><label class="reg-label">Subtotal</label><div class="reg-subtotal nota-sub">Rp 0</div></div>'
              +   '<div class="col-md-4 mb-3 text-md-right"><label class="reg-label">Grand Total</label><div class="reg-grand nota-grand">Rp 0</div></div>'
              + '</div>'
              + '<hr class="mt-0">'
              + '<div class="row">'
              +   '<div class="col-md-4 mb-3"><label class="reg-label">Metode Bayar</label>'
              +     '<select class="form-control crm-form-control" name="' + nm + '[metode_pembayaran]" data-role="metode">'
              +       opsi([['', '-- Pilih --'], ['Tunai', 'Tunai'], ['QRIS/Transfer', 'TF/QR']], s.metode_pembayaran || '') + '</select></div>'
              +   '<div class="col-md-4 mb-3"><label class="reg-label">Status Bayar <span class="text-danger">*</span></label>'
              +     '<select class="form-control crm-form-control" name="' + nm + '[status_pembayaran]" data-role="status-bayar">'
              +       opsi(['Belum Lunas', 'DP', 'Lunas'], s.status_pembayaran || 'Belum Lunas') + '</select></div>'
              +   '<div class="col-md-4 mb-3 dp-wrap" style="display:none;"><label class="reg-label">Jumlah DP (Rp)</label>'
              +     '<input type="number" min="0" class="form-control crm-form-control" name="' + nm + '[jumlah_dp]" data-role="dp" value="' + esc(s.jumlah_dp == null ? '' : s.jumlah_dp) + '" placeholder="0"></div>'
              + '</div>';
            return div;
        }

        // Samakan kartu pembayaran dengan nota yang dipakai unit-unit (1 kartu per nota)
        function sinkronNota(form) {
            var dipakai = {};
            var anggota = {};

            form.querySelectorAll('.reg-unit').forEach(function (b, idx) {
                var k = parseInt(b.querySelector('[data-role="nota"]').value, 10) || 1;
                dipakai[k] = true;
                (anggota[k] = anggota[k] || []).push('Unit ' + (idx + 1));
            });

            var kunci  = Object.keys(dipakai).map(Number).sort(function (a, b) { return a - b; });
            var wadah  = form.querySelector('.reg-notas');
            var banyak = kunci.length > 1;

            Array.prototype.slice.call(wadah.querySelectorAll('.reg-nota')).forEach(function (c) {
                if (!dipakai[parseInt(c.getAttribute('data-k'), 10)]) c.remove();
            });

            kunci.forEach(function (k) {
                var c = wadah.querySelector('.reg-nota[data-k="' + k + '"]');
                if (!c) c = buatKartuNota(form, k);
                wadah.appendChild(c);   // memindahkan kartu sesuai urutan nomor nota

                c.querySelector('.reg-nota-judul').textContent = banyak ? 'Nota ' + k : 'Pembayaran (satu nota)';
                c.querySelector('.reg-nota-unit').textContent  = banyak ? anggota[k].join(', ') : '';
            });
        }

        // ---------- hitung total ----------
        function hitung(form) {
            var perNota = {};

            form.querySelectorAll('.reg-unit').forEach(function (blok) {
                var sub = 0;
                blok.querySelectorAll('.reg-row').forEach(function (r) {
                    var t = num(r.querySelector('[data-role="qty"]').value) * num(r.querySelector('[data-role="harga"]').value);
                    r.querySelector('[data-role="total"]').value = rp(t);
                    sub += t;
                });
                blok.querySelector('.reg-unit-sub').textContent = rp(sub);

                var k = parseInt(blok.querySelector('[data-role="nota"]').value, 10) || 1;
                perNota[k] = (perNota[k] || 0) + sub;
            });

            form.querySelectorAll('.reg-nota').forEach(function (c) {
                var k      = parseInt(c.getAttribute('data-k'), 10);
                var sub    = perNota[k] || 0;
                var diskon = num(c.querySelector('[data-role="diskon"]').value);

                c.querySelector('.nota-sub').textContent   = rp(sub);
                c.querySelector('.nota-grand').textContent = rp(Math.max(0, sub - diskon));
                c.querySelector('.nota-warn').style.display = diskon > sub ? '' : 'none';
                c.querySelector('.dp-wrap').style.display   = c.querySelector('[data-role="status-bayar"]').value === 'DP' ? '' : 'none';
            });
        }

        function aturCabang(form) {
            var sel = form.querySelector('[name="id_cabang"]');
            if (!sel) return;
            var o = sel.options[sel.selectedIndex];
            form.querySelector('.cabang-lain').style.display = (o && o.getAttribute('data-nama') === 'Lainnya') ? '' : 'none';
        }

        // ---------- dialog konfirmasi bergaya modal hapus (pengganti confirm/alert bawaan browser) ----------
        // opt: { judul, pesan, info (true = hanya tombol "Mengerti"), tombolYa, ikon }
        function dialog(form, opt, ya) {
            var induk = form.closest('.modal') || document.body;   // di dalam modal supaya tidak ditahan fokusnya oleh Bootstrap
            var ov = document.createElement('div');
            ov.className = 'kf-overlay';
            ov.innerHTML =
                '<div class="kf-box" role="alertdialog" aria-modal="true">'
              +   '<div class="kf-ikon' + (opt.info ? ' kf-info' : '') + '"><i class="fas ' + esc(opt.ikon || 'fa-trash') + '"></i></div>'
              +   '<h5 class="kf-judul">' + esc(opt.judul) + '</h5>'
              +   '<p class="kf-pesan">' + esc(opt.pesan) + '</p>'
              +   '<div class="kf-aksi">'
              +     (opt.info
                        ? '<button type="button" class="kf-btn kf-btn-batal" data-kf="batal">Mengerti</button>'
                        : '<button type="button" class="kf-btn kf-btn-batal" data-kf="batal">Batal</button>'
                        + '<button type="button" class="kf-btn kf-btn-ya" data-kf="ya"><i class="fas fa-trash mr-1"></i> ' + esc(opt.tombolYa || 'Ya, Hapus') + '</button>')
              +   '</div>'
              + '</div>';
            induk.appendChild(ov);

            function tutup() {
                document.removeEventListener('keydown', tombol, true);
                if (ov.parentNode) ov.parentNode.removeChild(ov);
            }
            function tombol(e) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();   // jangan ikut menutup modal form
                    tutup();
                }
            }
            document.addEventListener('keydown', tombol, true);

            ov.addEventListener('click', function (e) {
                if (e.target === ov) { tutup(); return; }   // klik area gelap = batal
                var b = e.target.closest('[data-kf]');
                if (!b) return;
                var aksi = b.getAttribute('data-kf');
                tutup();
                if (aksi === 'ya' && ya) ya();
            });
        }

        // ---------- inisialisasi satu form ----------
        function init(form) {
            if (form._ok) return;
            form._ok = true;
            form._u = 0;
            form._r = 0;

            var data = { units: [], notas: {} };
            try { data = JSON.parse(form.querySelector('.reg-init').textContent) || data; } catch (e) {}

            form._notaInit = data.notas || {};

            var units = daftar(data.units);
            if (!units.length) units = [{}];
            units.forEach(function (d) { tambahUnit(form, d || {}); });
            segarkanPilihan(form);   // setelah semua unit terbentuk, sembunyikan unit yang sudah dipilih di blok lain
            aktifkanCari(form);   // kolom pencarian untuk dropdown pelanggan & teknisi

            nomorUnit(form);
            isiOpsiNota(form);
            aturCabang(form);
            sinkronNota(form);
            hitung(form);

            // Ketik: hitung ulang total
            form.addEventListener('input', function (e) {
                hitung(form);
            });

            // Ganti pilihan
            form.addEventListener('change', function (e) {
                var el = e.target;

                if (el.name === 'konsumen_id') {
                    form.querySelectorAll('.reg-unit').forEach(function (b) {
                        var cur = b.querySelector('[data-role="pilih-unit"]').value;
                        isiPilihUnit(form, b, cur === 'baru' ? 'baru' : '');
                        aturUnit(b);
                    });
                } else if (el.matches && el.matches('[data-role="pilih-unit"], [data-role="jenis-unit"]')) {
                    var blokUbah = el.closest('.reg-unit');
                    aturUnit(blokUbah);
                    // Unit yang baru dipilih tidak boleh muncul lagi di dropdown unit lain
                    if (el.matches('[data-role="pilih-unit"]')) segarkanPilihan(form, blokUbah);
                } else if (el.matches && el.matches('[data-role="nota"]')) {
                    el.setAttribute('data-nilai', el.value);
                    sinkronNota(form);
                } else if (el.matches && el.matches('[data-role="status-unit"]')) {
                    // Status jadi Selesai dan tanggal closing masih kosong: isi otomatis hari ini
                    if (el.value === 'Selesai') {
                        var tc = el.closest('.reg-unit').querySelector('[data-role="tgl-closing"]');
                        if (tc && !tc.value) tc.value = hariIni();
                    }
                } else if (el.name === 'id_cabang') {
                    aturCabang(form);
                }
                hitung(form);
            });

            // Klik tombol
            form.addEventListener('click', function (e) {
                var tbl = e.target.closest('[data-act]');
                if (!tbl) {
                    // Klik di kolom tanggal mana pun langsung membuka kalender (tanpa harus klik ikonnya)
                    if (e.target.matches && e.target.matches('input[type="date"]') && e.target.showPicker) {
                        try { e.target.showPicker(); } catch (x) {}
                    }
                    return;
                }
                var act = tbl.getAttribute('data-act');

                if (act === 'tambah-unit') {
                    tambahUnit(form, {});
                    nomorUnit(form);
                    isiOpsiNota(form);
                    sinkronNota(form);
                } else if (act === 'hapus-unit') {
                    var semua   = form.querySelectorAll('.reg-unit');
                    var blokDel = tbl.closest('.reg-unit');
                    if (semua.length <= 1) {
                        dialog(form, {
                            info: true, ikon: 'fa-exclamation',
                            judul: 'Unit tidak bisa dihapus',
                            pesan: 'Minimal harus ada satu unit pada tiket.'
                        });
                    } else {
                        dialog(form, {
                            judul: 'Yakin ingin menghapus?',
                            pesan: 'Unit ini akan dihapus dari tiket.',
                            tombolYa: 'Ya, Hapus'
                        }, function () {
                            blokDel.remove();
                            segarkanPilihan(form);   // unit milik blok yang dihapus kembali muncul di dropdown unit lain
                            nomorUnit(form);
                            isiOpsiNota(form);
                            sinkronNota(form);
                            hitung(form);
                        });
                    }
                } else if (act === 'tambah-item') {
                    barisItem(form, tbl.closest('.reg-unit'), tbl.getAttribute('data-jenis'), {});
                } else if (act === 'hapus-item') {
                    var baris = tbl.closest('.reg-row');
                    var sec   = baris.closest('.reg-sec');
                    var blok  = baris.closest('.reg-unit');
                    baris.remove();
                    if (!sec.querySelector('.reg-row')) barisItem(form, blok, sec.getAttribute('data-jenis'), {});
                }
                hitung(form);
            });

            // Cegah klik ganda saat menyimpan
            form.addEventListener('submit', function () {
                var btn = form.querySelector('button[type="submit"]');
                if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Menyimpan...'; }
            });
        }

        function mulai() { document.querySelectorAll('.reg-form').forEach(init); }
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mulai); else mulai();
    })();
    </script>
    @endverbatim
@endonce