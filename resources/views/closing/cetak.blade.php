@php
    $s->loadMissing(['units.unit', 'units.details', 'konsumen', 'teknisi', 'cabang']);

    // Rekening (sesuai nota fisik)
    $bank = ['nama' => 'Bank BRI', 'no' => '004501003448564', 'an' => 'CV. JAWARA TIGA PENDIRI'];

    $lunas    = $s->status_pembayaran === 'Lunas';
    $dp       = $s->status_pembayaran === 'DP';
    $konsumen = $s->konsumen;

    // Tanggal invoice = tanggal closing terakhir (riwayat status "Selesai"); cadangan: tanggal dibuat
    $tglClosingRaw = \Illuminate\Support\Facades\DB::table('tr_riwayat_status as r')
        ->join('tr_servis_unit as su', 'su.id_servis_unit', '=', 'r.id_servis_unit')
        ->where('su.id_servis', $s->id_servis)
        ->where('r.status_baru', 'Selesai')
        ->max('r.created_at');
    $tglInvoice = $tglClosingRaw ? \Carbon\Carbon::parse($tglClosingRaw) : ($s->created_at ?? $s->tanggal_masuk);

    // Rincian biaya ada per unit (units.details)
    $subtotal    = (int) $s->units->sum(fn ($u) => $u->details->sum('subtotal'));
    $namaJenis   = ['Jasa' => 'Jasa', 'Sparepart' => 'Sparepart', 'Transport' => 'Transport'];
    $metodeLabel = $s->metode_pembayaran === 'QRIS/Transfer' ? 'TF/QR' : ($s->metode_pembayaran ?? '-');
    $rp          = fn ($n) => 'Rp ' . number_format((int) $n, 0, ',', '.');
    $banyakUnit  = $s->units->count() > 1;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Invoice {{ $s->no_invoice }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --navy: #1e293b; --biru: #1e3a8a; --tosca: #0e7490; --merah: #b91c1c; --abu: #64748b; --garis: #cbd5e1; }
        * { box-sizing: border-box; }
        html, body { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body { margin: 0; background: #e2e8f0; font-family: 'Inter', 'Segoe UI', Arial, sans-serif; color: #0f172a; font-size: 12.5px; line-height: 1.5; }

        /* Toolbar (tidak ikut tercetak) */
        .toolbar { width: 210mm; max-width: 100%; margin: 16px auto 0; padding: 0 4px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        .btn { display: inline-block; padding: 8px 16px; border-radius: 6px; border: 1px solid var(--garis); background: #fff; color: #0f172a; font-weight: 600; font-size: 13px; text-decoration: none; cursor: pointer; font-family: inherit; }
        .btn-primary { background: #16a34a; border-color: #16a34a; color: #fff; }
        .info { flex: 1; color: #166534; font-weight: 600; }

        /* Lembar nota */
        .nota { width: 210mm; max-width: 100%; margin: 12px auto 24px; background: #fff; padding: 11mm 13mm 9mm; border: 1px solid var(--garis); position: relative; overflow: hidden; }
        .isi { position: relative; z-index: 1; }

        /* Kop surat */
        .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
        .brand { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .brand .logo { width: 150px; height: auto; display: block; flex-shrink: 0; }
        .brand-teks { display: none; font-size: 26px; font-weight: 800; letter-spacing: 1px; color: var(--tosca); }
        .tagline { font-size: 10px; font-weight: 600; color: var(--tosca); line-height: 1.5; }
        .pt { text-align: right; flex-shrink: 0; }
        .pt .nama { font-size: 17px; font-weight: 800; letter-spacing: .3px; color: var(--navy); line-height: 1.2; }
        .pt .kontak { margin-top: 3px; font-size: 10px; line-height: 1.55; color: #334155; }
        .pt .kontak strong { color: var(--navy); }

        .brands { margin: 8px 0 8px; padding: 6px 0 7px; border-top: 1px solid var(--garis); border-bottom: 1px solid var(--garis); display: flex; align-items: center; justify-content: center; flex-wrap: wrap; gap: 4px 14px; }
        .brands .brands-judul { flex-basis: 100%; text-align: center; font-size: 10px; font-weight: 600; color: #475569; }
        /* Logo di file berupa gambar persegi dengan banyak ruang putih: dipotong ke bagian tengah agar logo terlihat jelas */
        .brands img { width: 84px; height: 26px; object-fit: cover; object-position: center; display: block; mix-blend-mode: multiply; }
        .brands img.tinggi { height: 44px; }   /* gambar gabungan Midea + Toshiba (dua logo bertumpuk) */
        .brands b { font-size: 11px; font-weight: 800; letter-spacing: .5px; color: var(--tosca); }

        /* Judul invoice */
        .judul { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
        .judul h1 { margin: 0; font-size: 26px; font-weight: 800; letter-spacing: 4px; color: var(--navy); line-height: 1; }
        .judul .no { font-size: 15px; font-weight: 800; color: #1d4ed8; text-align: right; }
        .judul .tgl { font-size: 11.5px; color: #475569; text-align: right; font-weight: 500; }
        .bar { height: 4px; margin-bottom: 12px; background: linear-gradient(90deg, var(--biru) 0%, var(--biru) 50%, var(--merah) 50%, var(--merah) 100%); border-radius: 3px; }

        /* Kotak informasi */
        .grid { display: flex; gap: 12px; margin-bottom: 12px; }
        .grid > div { flex: 1; min-width: 0; }
        .label { margin-bottom: 4px; font-size: 10px; font-weight: 800; letter-spacing: .8px; text-transform: uppercase; color: var(--biru); }
        .box { height: calc(100% - 18px); border: 1px solid var(--garis); border-radius: 6px; padding: 7px 11px; line-height: 1.6; }
        .box strong { font-weight: 700; }
        .box .sub { color: #475569; }
        .box.rekening { background: #f0f9ff; border-color: #bae6fd; }
        .rek-no { font-size: 15px; font-weight: 800; letter-spacing: 1px; color: var(--navy); }

        /* Tabel biaya */
        table { width: 100%; border-collapse: collapse; }
        table.items { margin: 2px 0 10px; border: 1px solid var(--garis); }
        table.items th { padding: 7px 10px; background: var(--navy); color: #fff; font-size: 10.5px; font-weight: 700; letter-spacing: .6px; text-transform: uppercase; text-align: left; }
        table.items td { padding: 6px 10px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
        tr.unit-row td { background: #eef2ff; color: var(--biru); font-weight: 800; border-bottom: 1px solid #c7d2fe; }
        tr.sub-unit td { font-weight: 700; color: #334155; background: #f8fafc; }
        .tag { display: inline-block; margin-right: 6px; padding: 0 7px; border-radius: 4px; background: #e0e7ff; color: #3730a3; font-size: 9.5px; font-weight: 700; letter-spacing: .3px; text-transform: uppercase; }
        .kosong { color: #94a3b8; font-style: italic; }

        /* Ringkasan: stempel di kiri, total di kanan (tidak saling menimpa) */
        .ringkas { display: flex; gap: 16px; align-items: stretch; margin-bottom: 12px; }
        .ringkas .kiri { flex: 1; min-width: 0; display: flex; align-items: center; justify-content: center; padding: 6px; }
        .ringkas .kanan { width: 56%; flex-shrink: 0; }
        table.total td { padding: 5px 10px; border-bottom: 1px solid #e2e8f0; }
        table.total tr.grand td { padding: 9px 10px; border-top: 2px solid var(--navy); border-bottom: 2px solid var(--navy); font-size: 15px; font-weight: 800; background: #f8fafc; }
        table.total tr.sisa td { font-weight: 800; color: var(--merah); }

        /* Stempel status besar & samar di tengah nota */
        .stempel { position: absolute; top: 52%; left: 50%; transform: translate(-50%, -50%) rotate(-24deg); z-index: 2; mix-blend-mode: multiply; pointer-events: none; text-align: center; white-space: nowrap; padding: 6px 34px 8px; border: 8px solid; border-radius: 18px; font-weight: 800; line-height: 1.1; opacity: 0.2; }
        .stempel small { display: block; margin-top: 2px; font-size: 18px; font-weight: 700; letter-spacing: 1px; }
        .stempel.lunas { color: #16a34a; border-color: #16a34a; font-size: 104px; letter-spacing: 10px; }
        .stempel.dp    { color: #d97706; border-color: #d97706; font-size: 104px; letter-spacing: 10px; }
        .stempel.belum { color: #dc2626; border-color: #dc2626; font-size: 66px; letter-spacing: 4px; }

        /* Status pembayaran */
        .status { display: inline-block; padding: 2px 10px; border-radius: 4px; font-size: 11px; font-weight: 800; letter-spacing: .4px; }
        .Lunas { background: #dcfce7; color: #15803d; }
        .DP { background: #fef3c7; color: #92400e; }
        .Belum { background: #fee2e2; color: #b91c1c; }

        /* Tanda tangan */
        .ttd { display: flex; justify-content: space-between; margin-top: 14px; text-align: center; }
        .ttd > div { width: 38%; font-weight: 600; }
        .ttd .garis { width: 85%; margin: 46px auto 0; padding-top: 4px; border-top: 1px solid #0f172a; font-weight: 700; }

        /* Kaki nota */
        .foot { margin-top: 14px; padding-top: 9px; border-top: 1px solid var(--garis); text-align: center; color: #475569; font-size: 10.5px; line-height: 1.6; }
        .foot strong { color: var(--navy); }

        /* Tanpa "size": ukuran kertas mengikuti pilihan di dialog cetak (A5, A4, A3, dst) */
        @page { margin: 8mm; }
        @media print {
            body { background: #fff; }
            .no-print { display: none !important; }
            .nota { width: auto; margin: 0; padding: 3mm 4mm; border: none; }
            .grid, .ttd, .ringkas { page-break-inside: avoid; }
            tr { page-break-inside: avoid; }
        }

        /* Skala isi nota mengikuti lebar halaman cetak (A4 tegak = 1). Isi dibesarkan/dikecilkan agar tetap memenuhi kertas */
        @media print and (max-width: 560px)                        { .nota { zoom: .68; } }   /* A5 */
        @media print and (min-width: 561px) and (max-width: 680px) { .nota { zoom: .85; } }   /* B5 */
        @media print and (min-width: 900px)                        { .nota { zoom: 1.45; } }  /* A3 */
        @media print and (min-width: 1300px)                       { .nota { zoom: 2; } }     /* A2 */
        @media print and (min-width: 1800px)                       { .nota { zoom: 2.9; } }   /* A1 */
    </style>
</head>
<body>

<div class="toolbar no-print">
    <a href="{{ route('registrasi-servis.index') }}" class="btn">&larr; Kembali ke Registrasi Servis</a>
    <button type="button" class="btn btn-primary" onclick="window.print()">Cetak Nota</button>
    @if(session('success'))
        <span class="info">{{ session('success') }}</span>
    @endif
</div>

<div class="nota">

    {{-- Stempel besar samar di tengah nota --}}
    @if($lunas)
        <div class="stempel lunas">LUNAS
            @if($s->tanggal_pelunasan)
                <small>{{ $s->tanggal_pelunasan->translatedFormat('j F Y') }}</small>
            @endif
        </div>
    @elseif($dp)
        <div class="stempel dp">DP
            <small>Dibayar {{ $rp($s->jumlah_dp) }} &nbsp;|&nbsp; Sisa {{ $rp($s->sisa_bayar) }}</small>
        </div>
    @else
        <div class="stempel belum">BELUM LUNAS
            <small>Sisa {{ $rp($s->sisa_bayar) }}</small>
        </div>
    @endif

    <div class="isi">

    {{-- KOP: logo di kiri, identitas perusahaan & kontak di kanan --}}
    <div class="head">
        <div class="brand">
            <img src="{{ asset('image/logo.png') }}" alt="Jawaratech" class="logo"
                 onerror="this.style.display='none'; document.getElementById('brandTeks').style.display='block';">
            <div>
                <div id="brandTeks" class="brand-teks">JAWARATECH</div>
                <div class="tagline">Maintenance || Service || Repair || Sparepart<br>Electric - Electronic</div>
            </div>
        </div>
        <div class="pt">
            <div class="nama">CV JAWARA TIGA PENDIRI</div>
            <div class="kontak">
                <strong>WA:</strong> 082229948113 / 082228084708<br>
                <strong>Email:</strong> jawaratigapendiri@gmail.com<br>
                <strong>IG:</strong> @jawaratech_official &nbsp;|&nbsp; @jawaratech<br>
                <strong>FB:</strong> @Jawaratech
            </div>
        </div>
    </div>

    <div class="brands">
        <span class="brands-judul">Authorized Service Center of :</span>
        {{-- File logo ada di public/image/ (satu folder dengan logo.png). "toshiba" berisi logo Midea + Toshiba sekaligus --}}
        @foreach([
            ['aiwa',      'AIWA',              ''],
            ['sanken',    'SANKEN',            ''],
            ['gree',      'GREE',              ''],
            ['changhong', 'CHANGHONG',         ''],
            ['modena',    'MODENA',            ''],
            ['toshiba',   'MIDEA &amp; TOSHIBA', 'tinggi'],
        ] as [$berkas, $namaMerek, $kelas])
            <img src="{{ asset('image/' . $berkas . '.png') }}" alt="{!! $namaMerek !!}" class="{{ $kelas }}"
                 onerror="var l=['jpg','jpeg','webp'],c=+(this.dataset.c||0); if(c<l.length){this.dataset.c=c+1; this.src=this.src.replace(/\.\w+$/,'.'+l[c]);} else {var t=document.createElement('b'); t.textContent=this.alt; this.replaceWith(t);}">
        @endforeach
    </div>

    {{-- JUDUL + NOMOR INVOICE --}}
    <div class="judul">
        <h1>INVOICE</h1>
        <div>
            <div class="no">{{ $s->no_invoice }}</div>
            <div class="tgl">Tanggal: {{ $tglInvoice->translatedFormat('j F Y') }} &nbsp;|&nbsp; No. Tiket: {{ $s->no_tiket }}</div>
        </div>
    </div>
    <div class="bar"></div>

    {{-- REKENING (kiri) & PELANGGAN (kanan), seperti nota fisik --}}
    <div class="grid">
        <div>
            <div class="label">Rekening Pembayaran</div>
            <div class="box rekening">
                <strong>{{ $bank['nama'] }}</strong><br>
                <span class="rek-no">{{ $bank['no'] }}</span><br>
                <span class="sub">a.n.</span> <strong>{{ $bank['an'] }}</strong>
            </div>
        </div>
        <div>
            <div class="label">Tuan / Pelanggan</div>
            <div class="box">
                <strong>{{ $konsumen->nama ?? '-' }}</strong><br>
                <span class="sub">WhatsApp: {{ $konsumen->no_whatsapp ?? '-' }}</span><br>
                <span class="sub">{{ $konsumen->alamat ?? '-' }}</span>
            </div>
        </div>
        <div>
            <div class="label">Informasi Servis</div>
            <div class="box">
                <span class="sub">Tgl service:</span> <strong>{{ $s->tanggal_masuk->translatedFormat('j F Y') }}</strong><br>
                <span class="sub">Teknisi:</span> <strong>{{ $s->teknisi->nama_teknisi ?? '-' }}</strong>
            </div>
        </div>
    </div>

    {{-- RINCIAN BIAYA PER UNIT (keluhan sengaja tidak dicetak) --}}
    <table class="items">
        <thead>
            <tr>
                <th>Nama Barang / Keterangan</th>
                <th class="num" style="width: 9%;">Qty</th>
                <th class="num" style="width: 20%;">Harga</th>
                <th class="num" style="width: 20%;">Jumlah</th>
            </tr>
        </thead>
        <tbody>
            @foreach($s->units as $no => $su)
                <tr class="unit-row"><td colspan="4">Unit {{ $no + 1 }}: {{ $su->label_unit }}</td></tr>

                @foreach($namaJenis as $jenis => $label)
                    @foreach($su->details->where('jenis', $jenis) as $dt)
                        <tr>
                            <td>{{ $dt->uraian }}</td>
                            <td class="num">{{ $dt->qty }}</td>
                            <td class="num">{{ $rp($dt->harga_satuan) }}</td>
                            <td class="num">{{ $rp($dt->subtotal) }}</td>
                        </tr>
                    @endforeach
                @endforeach

                @if($su->details->isEmpty())
                    <tr><td colspan="4" class="kosong">Belum ada rincian biaya.</td></tr>
                @elseif($banyakUnit)
                    <tr class="sub-unit"><td colspan="3" class="num">Subtotal Unit {{ $no + 1 }}</td><td class="num">{{ $rp($su->details->sum('subtotal')) }}</td></tr>
                @endif
            @endforeach
        </tbody>
    </table>

    {{-- RINGKASAN: stempel status di kiri, total di kanan (tidak saling menimpa) --}}
    <div class="ringkas">
        <div class="kiri"></div>
        <div class="kanan">
            <table class="total">
                @if($s->diskon > 0)
                    <tr><td class="num">Subtotal</td><td class="num" style="width: 36%;">{{ $rp($subtotal) }}</td></tr>
                    <tr><td class="num">Potongan / Diskon</td><td class="num">- {{ $rp($s->diskon) }}</td></tr>
                @endif
                <tr class="grand"><td class="num">TOTAL BAYAR</td><td class="num" style="width: 36%;">{{ $rp($s->total_bayar) }}</td></tr>
                @if($s->jumlah_dp > 0)
                    <tr><td class="num">DP dibayar{{ $s->tanggal_dp ? ' (' . $s->tanggal_dp->translatedFormat('j M Y') . ')' : '' }}</td><td class="num">{{ $rp($s->jumlah_dp) }}</td></tr>
                @endif
                @if($lunas && $s->tanggal_pelunasan)
                    <tr><td class="num">Pelunasan ({{ $s->tanggal_pelunasan->translatedFormat('j M Y') }})</td><td class="num">{{ $rp($s->jumlah_pelunasan) }}</td></tr>
                @endif
                @if($s->sisa_bayar > 0)
                    <tr class="sisa"><td class="num">Sisa yang harus dibayar</td><td class="num">{{ $rp($s->sisa_bayar) }}</td></tr>
                @endif
            </table>
        </div>
    </div>

    {{-- PEMBAYARAN & GARANSI --}}
    <div class="grid">
        <div>
            <div class="label">Pembayaran</div>
            <div class="box">
                Status:
                <span class="status {{ $s->status_pembayaran === 'Belum Lunas' ? 'Belum' : $s->status_pembayaran }}">{{ strtoupper($s->status_pembayaran) }}</span><br>
                Metode: <strong>{{ $metodeLabel }}</strong>
            </div>
        </div>
        <div>
            <div class="label">Garansi Servis</div>
            <div class="box">
                @foreach($s->units as $su)
                    <div>
                        <span class="sub">{{ $su->label_unit }}:</span>
                        @if($su->masa_garansi_hari > 0)
                            <strong>{{ $su->masa_garansi_hari }} Hari</strong>
                            @if($su->garansi_berakhir)
                                <span class="sub">(s.d. {{ $su->garansi_berakhir->translatedFormat('j M Y') }})</span>
                            @endif
                        @else
                            <strong>Tanpa Garansi</strong>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- TANDA TANGAN --}}
    <div class="ttd">
        <div>Teknisi<div class="garis">{{ $s->teknisi->nama_teknisi ?? '-' }}</div></div>
        <div>Pelanggan<div class="garis">{{ $konsumen->nama ?? '-' }}</div></div>
    </div>

    {{-- KAKI NOTA --}}
    <div class="foot">
        Terima kasih telah mempercayakan servis Anda kepada <strong>Jawaratech</strong>. Nota ini merupakan bukti pembayaran yang sah, harap disimpan untuk keperluan garansi servis.<br>
        <strong>Pusat Madiun/Caruban:</strong> Jl. Ontorejo, RT.3/RW.2, Wonoasri, Kab. Madiun &nbsp;|&nbsp; <strong>Magetan:</strong> Dsn. Lemi, Ds. Jajar, Kartoharjo, Kab. Magetan
    </div>

    </div>{{-- /isi --}}
</div>

@if($auto)
<script>
    window.addEventListener('load', function () { window.print(); });
</script>
@endif
</body>
</html>