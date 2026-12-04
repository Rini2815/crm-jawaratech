{{-- ============================================================ --}}
{{-- CETAK TANDA TERIMA REGISTRASI --}}
{{-- SIMPAN SEBAGAI: resources/views/registrasi/cetak.blade.php --}}
{{-- ============================================================ --}}
@php
    $s->loadMissing(['units.unit', 'konsumen', 'teknisi', 'cabang']);

    $banyak   = $s->units->count() > 1;
    $konsumen = $s->konsumen;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tanda Terima {{ $s->no_tiket }}</title>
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

        /* Lembar tanda terima */
        .nota { width: 210mm; max-width: 100%; margin: 12px auto 24px; background: #fff; padding: 11mm 13mm 9mm; border: 1px solid var(--garis); }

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

        /* Judul */
        .judul { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
        .judul h1 { margin: 0; font-size: 26px; font-weight: 800; letter-spacing: 4px; color: var(--navy); line-height: 1; }
        .judul .sub-judul { margin-top: 4px; font-size: 11px; font-weight: 600; color: var(--abu); letter-spacing: .3px; }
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

        /* Tabel unit */
        table { width: 100%; border-collapse: collapse; }
        table.items { margin: 2px 0 12px; border: 1px solid var(--garis); }
        table.items th { padding: 7px 10px; background: var(--navy); color: #fff; font-size: 10.5px; font-weight: 700; letter-spacing: .6px; text-transform: uppercase; text-align: left; }
        table.items td { padding: 8px 10px; border-bottom: 1px solid #e2e8f0; text-align: left; vertical-align: top; }
        table.items tr:last-child td { border-bottom: 0; }
        td.tengah, th.tengah { text-align: center !important; }
        .nama-unit { font-weight: 700; color: var(--navy); }
        .keluhan { color: #334155; }

        /* Status */
        .status { display: inline-block; padding: 2px 10px; border-radius: 4px; font-size: 10.5px; font-weight: 800; letter-spacing: .4px; background: #fef3c7; color: #92400e; white-space: nowrap; }
        .status.selesai { background: #dcfce7; color: #15803d; }

        /* Catatan */
        .catatan { margin-bottom: 12px; padding: 8px 12px; border: 1px dashed var(--garis); border-radius: 6px; background: #f8fafc; color: #475569; font-size: 11px; line-height: 1.6; }
        .catatan strong { color: var(--navy); }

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
            .grid, .ttd { page-break-inside: avoid; }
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
    <button type="button" class="btn btn-primary" onclick="window.print()">Cetak Tanda Terima</button>
</div>

<div class="nota">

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

    {{-- JUDUL + NOMOR TIKET --}}
    <div class="judul">
        <div>
            <h1>TANDA TERIMA</h1>
            <div class="sub-judul">Penerimaan Unit Servis (SPK)</div>
        </div>
        <div>
            <div class="no">{{ $s->no_tiket }}</div>
            <div class="tgl">Tanggal masuk: {{ \Carbon\Carbon::parse($s->tanggal_masuk)->translatedFormat('j F Y') }}</div>
        </div>
    </div>
    <div class="bar"></div>

    {{-- PELANGGAN, INFORMASI SERVIS, PENANGGUNG JAWAB --}}
    <div class="grid">
        <div>
            <div class="label">Pelanggan</div>
            <div class="box">
                <strong>{{ $konsumen->nama ?? '-' }}</strong><br>
                <span class="sub">WhatsApp: {{ $konsumen->no_whatsapp ?? '-' }}</span><br>
                <span class="sub">{{ $konsumen->alamat ?? '-' }}</span>
            </div>
        </div>
        <div>
            <div class="label">Informasi Servis</div>
            <div class="box">
                <span class="sub">Tgl masuk:</span> <strong>{{ \Carbon\Carbon::parse($s->tanggal_masuk)->translatedFormat('j F Y') }}</strong><br>
                <span class="sub">Cabang:</span> <strong>{{ $s->label_cabang }}</strong><br>
                <span class="sub">Jumlah unit:</span> <strong>{{ $s->units->count() }} unit</strong>
            </div>
        </div>
        <div>
            <div class="label">Penanggung Jawab</div>
            <div class="box">
                <span class="sub">Teknisi:</span><br>
                <strong>{{ $s->teknisi->nama_teknisi ?? '-' }}</strong>
            </div>
        </div>
    </div>

    {{-- UNIT, KELUHAN, STATUS, DAN RENCANA CLOSING --}}
    <div class="label">Unit &amp; Keluhan Utama</div>
    <table class="items">
        <thead>
            <tr>
                <th class="tengah" style="width: 5%;">No</th>
                <th style="width: 28%;">Unit</th>
                <th>Keluhan</th>
                <th class="tengah" style="width: 15%;">Rencana Closing</th>
                <th class="tengah" style="width: 12%;">Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach($s->units as $no => $su)
                <tr>
                    <td class="tengah">{{ $no + 1 }}</td>
                    <td class="nama-unit">{{ $su->label_unit }}</td>
                    <td class="keluhan">{!! nl2br(e($su->keluhan)) !!}</td>
                    <td class="tengah">
                        @if($su->tanggal_estimasi_selesai)
                            {{ \Carbon\Carbon::parse($su->tanggal_estimasi_selesai)->translatedFormat('j M Y') }}
                        @else
                            -
                        @endif
                    </td>
                    <td class="tengah"><span class="status {{ $su->status === 'Selesai' ? 'selesai' : '' }}">{{ strtoupper($su->status) }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="catatan">
        <strong>Catatan:</strong> Tanda terima ini merupakan bukti penerimaan unit dari pelanggan.
        Harap membawa tanda terima ini saat pengambilan unit. Biaya servis dan garansi akan tercantum pada invoice setelah pengerjaan selesai.
    </div>

    {{-- TANDA TANGAN --}}
    <div class="ttd">
        <div>Teknisi<div class="garis">{{ $s->teknisi->nama_teknisi ?? '-' }}</div></div>
        <div>Pelanggan<div class="garis">{{ $konsumen->nama ?? '-' }}</div></div>
    </div>

    {{-- KAKI NOTA --}}
    <div class="foot">
        Terima kasih telah mempercayakan servis Anda kepada <strong>Jawaratech</strong>.<br>
        <strong>Pusat Madiun/Caruban:</strong> Jl. Ontorejo, RT.3/RW.2, Wonoasri, Kab. Madiun &nbsp;|&nbsp; <strong>Magetan:</strong> Dsn. Lemi, Ds. Jajar, Kartoharjo, Kab. Magetan
    </div>

</div>

</body>
</html>