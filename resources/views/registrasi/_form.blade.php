@php
    $edit     = ($mode ?? 'create') === 'edit';
    $formKey  = $edit ? 'edit-' . $t->id_servis : 'tambah';
    $modalId  = $edit ? 'modalEditRegistrasi' . $t->id_servis : 'modalTambahRegistrasi';
    $action   = $edit ? route('registrasi-servis.update', $t->id_servis) : route('registrasi-servis.store');
    $pakaiOld = old('_form') === $formKey;   // isian lama hanya dipulihkan di form yang barusan gagal disimpan

    $tglFmt   = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d-m-Y') : '';
    $cabangBawaan = auth()->user()->id_cabang ?? optional($cabang->first())->id_cabang;

    $unitKosong = [
        'id_servis_unit' => '', 'id_unit' => '', 'keluhan' => '', 'perkiraan_selesai' => '',
        'status' => 'Pending', 'garansi_hari' => 0, 'kelengkapan' => [], 'items' => [],
    ];

    if ($edit) {
        $def = [
            'konsumen_id'       => $t->id_konsumen,
            'tgl_masuk'         => $tglFmt($t->tanggal_masuk),
            'id_cabang'         => $t->id_cabang,
            'cabang_lainnya'    => $t->cabang_lainnya,
            'teknisi'           => $t->teknisi->nama_teknisi ?? '',
            'diskon'            => (int) $t->diskon,
            'metode_pembayaran' => $t->metode_pembayaran,
            'status_pembayaran' => $t->status_pembayaran,
            'jumlah_dp'         => (int) $t->jumlah_dp,
            'units'             => $t->units->map(fn ($su) => [
                'id_servis_unit'    => $su->id_servis_unit,
                'id_unit'           => $su->id_unit,
                'keluhan'           => $su->keluhan,
                'perkiraan_selesai' => $tglFmt($su->tanggal_estimasi_selesai),
                'status'            => $su->status,
                'garansi_hari'      => (int) $su->masa_garansi_hari,
                'kelengkapan'       => $su->kelengkapan ? array_map('trim', explode(',', $su->kelengkapan)) : [],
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
            'konsumen_id' => '', 'tgl_masuk' => now()->format('d-m-Y'), 'id_cabang' => $cabangBawaan,
            'cabang_lainnya' => '', 'teknisi' => '', 'diskon' => 0, 'metode_pembayaran' => '',
            'status_pembayaran' => 'Belum Lunas', 'jumlah_dp' => '',
            'units' => [$unitKosong],
        ];
    }

    $v         = fn ($k) => $pakaiOld ? old($k, $def[$k] ?? '') : ($def[$k] ?? '');
    $initUnits = $pakaiOld ? old('units', $def['units']) : $def['units'];
    $judul     = $edit ? 'Ubah Registrasi Servis — ' . $t->no_tiket : 'Form Registrasi Unit Servis Baru';
@endphp

@once
    @push('styles')
    <style>
        .reg-header { background:#1e293b; color:#fff; border-bottom:0; }
        .reg-header .modal-title { font-weight:700; font-size:1.05rem; }
        .reg-header .close { color:#fff; opacity:.9; text-shadow:none; }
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
        .reg-grand { font-size:1.4rem; font-weight:800; color:#1e3a8a; line-height:1.2; }
        .reg-subtotal { font-size:1.05rem; font-weight:700; color:#334155; }
        .reg-error { margin-bottom:14px; padding:10px 14px; background:#fee2e2; border:1px solid #fecaca; border-left:4px solid #dc2626; border-radius:8px; color:#991b1b; font-size:.85rem; }
        @media (max-width: 767px) {
            .reg-row, .reg-row-head { grid-template-columns:1fr 70px 1fr 36px; }
            .reg-row .reg-total-baris, .reg-row-head span:nth-child(4) { display:none; }
        }
    </style>
    @endpush
@endonce

<div class="modal fade" id="{{ $modalId }}" tabindex="-1" role="dialog" aria-labelledby="{{ $modalId }}Label" aria-hidden="true">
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
                        <input type="text" name="tgl_masuk" class="form-control crm-form-control tgl-mask" value="{{ $v('tgl_masuk') }}" placeholder="dd-mm-yyyy" maxlength="10" inputmode="numeric">
                    </div>
                    <div class="col-12 mb-3">
                        <label class="reg-label">Nama Pelanggan <span class="text-danger">*</span></label>
                        <select name="konsumen_id" class="form-control crm-form-control">
                            <option value="">-- Pilih Konsumen --</option>
                            @foreach($konsumen as $k)
                                <option value="{{ $k->id_konsumen }}" @selected((string) $v('konsumen_id') === (string) $k->id_konsumen)>{{ $k->nama }} — {{ $k->no_whatsapp }}</option>
                            @endforeach
                        </select>
                        <small class="reg-hint">*Konsumen belum ada? Tambahkan dulu di menu Data Konsumen</small>
                    </div>
                </div>

                {{-- ============ 2. UNIT (bisa ditambah) ============ --}}
                <div class="reg-judul mt-2">
                    <span><i class="fas fa-box-open mr-2"></i>Unit Servis</span>
                    <button type="button" class="btn btn-sm btn-primary rounded-pill px-3" data-act="tambah-unit"><i class="fas fa-plus mr-1"></i> Tambah Unit</button>
                </div>
                <div class="reg-units"></div>

                {{-- ============ 3. DISKON, GRAND TOTAL, TEKNISI, PEMBAYARAN ============ --}}
                <div class="reg-judul mt-4"><span><i class="fas fa-wallet mr-2"></i>Pembayaran &amp; Penugasan</span></div>
                <div class="reg-ringkas">
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="reg-label">Diskon (Rp)</label>
                            <input type="number" name="diskon" min="0" class="form-control crm-form-control" value="{{ $v('diskon') }}" placeholder="0">
                            <small class="text-danger reg-warn-diskon" style="display:none;">Diskon melebihi total biaya.</small>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="reg-label">Subtotal Semua Unit</label>
                            <div class="reg-subtotal">Rp 0</div>
                        </div>
                        <div class="col-md-4 mb-3 text-md-right">
                            <label class="reg-label">Grand Total</label>
                            <div class="reg-grand">Rp 0</div>
                        </div>
                    </div>
                    <hr class="mt-0">
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="reg-label">Teknisi <span class="text-danger">*</span></label>
                            <select name="teknisi" class="form-control crm-form-control">
                                <option value="">-- Pilih Teknisi --</option>
                                @foreach($teknisi as $nama)
                                    <option value="{{ $nama }}" @selected((string) $v('teknisi') === (string) $nama)>{{ $nama }}</option>
                                @endforeach
                            </select>
                            <small class="reg-hint">*Teknisi belum ada? Tambahkan dulu di menu Data Teknisi</small>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="reg-label">Metode Bayar</label>
                            <select name="metode_pembayaran" class="form-control crm-form-control">
                                <option value="">-- Pilih --</option>
                                <option value="Tunai" @selected((string) $v('metode_pembayaran') === 'Tunai')>Tunai</option>
                                <option value="QRIS/Transfer" @selected((string) $v('metode_pembayaran') === 'QRIS/Transfer')>TF/QR</option>
                            </select>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="reg-label">Status Bayar <span class="text-danger">*</span></label>
                            <select name="status_pembayaran" class="form-control crm-form-control">
                                @foreach(['Belum Lunas', 'DP', 'Lunas'] as $sb)
                                    <option value="{{ $sb }}" @selected((string) $v('status_pembayaran') === $sb)>{{ $sb }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="row dp-wrap" style="display:none;">
                        <div class="col-md-4 mb-3">
                            <label class="reg-label">Jumlah DP (Rp)</label>
                            <input type="number" name="jumlah_dp" min="0" class="form-control crm-form-control" value="{{ $v('jumlah_dp') }}" placeholder="0">
                        </div>
                    </div>
                </div>

                <script type="application/json" class="reg-init">{!! json_encode(['units' => $initUnits], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
            </div>

            <div class="modal-footer bg-white">
                <button type="button" class="btn btn-light px-4 border" data-dismiss="modal">Batalkan</button>
                <button type="submit" class="btn btn-primary px-4 fw-bold"><i class="fas fa-check-circle mr-1"></i> Simpan Data Registrasi</button>
            </div>
        </form>
    </div>
</div>

@once
    @push('scripts')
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
            'kelengkapan' => $kelengkapanList,
        ];
    @endphp
    <script>
        window.REG_DATA = {!! json_encode($regData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!};
    </script>
    @verbatim
    <script>
    (function () {
        'use strict';

        var D = window.REG_DATA || { konsumen: [], jenis: [], garansi: [], kelengkapan: [] };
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

        // ---------- isi dropdown "Nama Unit" sesuai pelanggan ----------
        function isiPilihUnit(form, blok, pilih) {
            var sel  = blok.querySelector('[data-role="pilih-unit"]');
            var kid  = form.querySelector('[name="konsumen_id"]').value;
            var awal = blok.getAttribute('data-awal');
            var h = '<option value="">' + (kid ? '-- Pilih unit milik pelanggan --' : '-- Pilih pelanggan dulu --') + '</option>';

            unitsOf(kid).forEach(function (u) {
                var terkunci = u.busy && String(u.id) !== String(awal);
                h += '<option value="' + esc(u.id) + '"' + (String(u.id) === String(pilih) ? ' selected' : '') + (terkunci ? ' disabled' : '') + '>'
                   + esc(u.label + (u.busy ? ' (sedang diservis)' : '')) + '</option>';
            });
            h += '<option value="baru"' + (pilih === 'baru' ? ' selected' : '') + (kid ? '' : ' disabled') + '>+ Unit baru (belum terdaftar)</option>';
            sel.innerHTML = h;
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
            var kel = daftar(d.kelengkapan);

            var cek = D.kelengkapan.map(function (k) {
                return '<label class="reg-cek"><input type="checkbox" name="' + p + '[kelengkapan][]" value="' + esc(k) + '"'
                     + (kel.indexOf(k) > -1 ? ' checked' : '') + '> ' + esc(k) + '</label>';
            }).join('');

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
              +     '<select class="form-control crm-form-control" name="' + p + '[id_unit]" data-role="pilih-unit"></select></div>'
              +   '<div class="col-md-5 mb-3"><label class="reg-label">Perkiraan Selesai</label>'
              +     '<input type="text" class="form-control crm-form-control tgl-mask" name="' + p + '[perkiraan_selesai]" value="' + esc(d.perkiraan_selesai || '') + '" placeholder="dd-mm-yyyy" maxlength="10" inputmode="numeric"></div>'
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

              + '<div class="mb-3"><label class="reg-label">Kelengkapan Unit</label><div>' + cek + '</div></div>'

              + '<div class="reg-row-head"><span>Keterangan</span><span>Qty</span><span>Harga</span><span>Total</span><span></span></div>'
              + sec

              + '<div class="row mt-3">'
              +   '<div class="col-md-4 mb-3"><label class="reg-label">Garansi Servis</label>'
              +     '<select class="form-control crm-form-control" name="' + p + '[garansi_hari]">' + opsi(garansiOps, d.garansi_hari == null ? 0 : d.garansi_hari) + '</select></div>'
              +   '<div class="col-md-4 mb-3"><label class="reg-label">Status</label>'
              +     '<select class="form-control crm-form-control" name="' + p + '[status]">' + opsi(statusOps, d.status || 'Pending') + '</select></div>'
              +   '<div class="col-md-4 mb-3 text-md-right"><label class="reg-label">Subtotal Unit Ini</label><div class="reg-unit-sub">Rp 0</div></div>'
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
            return blok;
        }

        function nomorUnit(form) {
            form.querySelectorAll('.reg-unit-no').forEach(function (s, idx) { s.textContent = idx + 1; });
        }

        // ---------- hitung total ----------
        function hitung(form) {
            var grand = 0;
            form.querySelectorAll('.reg-unit').forEach(function (blok) {
                var sub = 0;
                blok.querySelectorAll('.reg-row').forEach(function (r) {
                    var t = num(r.querySelector('[data-role="qty"]').value) * num(r.querySelector('[data-role="harga"]').value);
                    r.querySelector('[data-role="total"]').value = rp(t);
                    sub += t;
                });
                blok.querySelector('.reg-unit-sub').textContent = rp(sub);
                grand += sub;
            });

            var diskon = num(form.querySelector('[name="diskon"]').value);
            form.querySelector('.reg-subtotal').textContent = rp(grand);
            form.querySelector('.reg-grand').textContent = rp(Math.max(0, grand - diskon));
            form.querySelector('.reg-warn-diskon').style.display = diskon > grand ? '' : 'none';
        }

        function aturCabang(form) {
            var sel = form.querySelector('[name="id_cabang"]');
            if (!sel) return;
            var o = sel.options[sel.selectedIndex];
            form.querySelector('.cabang-lain').style.display = (o && o.getAttribute('data-nama') === 'Lainnya') ? '' : 'none';
        }

        function aturBayar(form) {
            form.querySelector('.dp-wrap').style.display = form.querySelector('[name="status_pembayaran"]').value === 'DP' ? '' : 'none';
        }

        // ---------- inisialisasi satu form ----------
        function init(form) {
            if (form._ok) return;
            form._ok = true;
            form._u = 0;
            form._r = 0;

            var init = { units: [] };
            try { init = JSON.parse(form.querySelector('.reg-init').textContent) || init; } catch (e) {}

            var units = daftar(init.units);
            if (!units.length) units = [{}];
            units.forEach(function (d) { tambahUnit(form, d || {}); });

            nomorUnit(form);
            aturCabang(form);
            aturBayar(form);
            hitung(form);

            // Ketik: format tanggal dd-mm-yyyy otomatis + hitung ulang
            form.addEventListener('input', function (e) {
                var el = e.target;
                if (el.classList.contains('tgl-mask')) {
                    var s = el.value.replace(/\D/g, '').slice(0, 8);
                    if (s.length > 4) s = s.slice(0, 2) + '-' + s.slice(2, 4) + '-' + s.slice(4);
                    else if (s.length > 2) s = s.slice(0, 2) + '-' + s.slice(2);
                    el.value = s;
                }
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
                    aturUnit(el.closest('.reg-unit'));
                } else if (el.name === 'id_cabang') {
                    aturCabang(form);
                } else if (el.name === 'status_pembayaran') {
                    aturBayar(form);
                }
                hitung(form);
            });

            // Klik tombol
            form.addEventListener('click', function (e) {
                var tbl = e.target.closest('[data-act]');
                if (!tbl) return;
                var act = tbl.getAttribute('data-act');

                if (act === 'tambah-unit') {
                    tambahUnit(form, {});
                    nomorUnit(form);
                } else if (act === 'hapus-unit') {
                    var semua = form.querySelectorAll('.reg-unit');
                    if (semua.length <= 1) {
                        alert('Minimal harus ada satu unit.');
                    } else if (confirm('Hapus unit ini dari tiket?')) {
                        tbl.closest('.reg-unit').remove();
                        nomorUnit(form);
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
    @endpush
@endonce