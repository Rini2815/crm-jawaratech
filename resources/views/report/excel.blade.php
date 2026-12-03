<!DOCTYPE html>
<html lang="id"
      xmlns:o="urn:schemas-microsoft-com:office:office"
      xmlns:x="urn:schemas-microsoft-com:office:excel"
      xmlns="http://www.w3.org/TR/REC-html40">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">

    <!-- Konfigurasi Excel -->
    <!--[if gte mso 9]>
    @verbatim
    <xml>
        <x:ExcelWorkbook>
            <x:ExcelWorksheets>
                <x:ExcelWorksheet>
                    <x:Name>Laporan Servis</x:Name>
                    <x:WorksheetOptions>
                        <x:Selected/>
                        <x:FreezePanes/>
                        <x:FrozenNoSplit/>
                        <x:SplitHorizontal>6</x:SplitHorizontal>
                        <x:TopRowBottomPane>6</x:TopRowBottomPane>
                        <x:ActivePane>2</x:ActivePane>
                        <x:Panes>
                            <x:Pane><x:Number>3</x:Number></x:Pane>
                            <x:Pane><x:Number>2</x:Number><x:Selected/></x:Pane>
                        </x:Panes>
                        <x:ProtectContents>False</x:ProtectContents>
                        <x:DisplayGridlines>False</x:DisplayGridlines>
                    </x:WorksheetOptions>
                </x:ExcelWorksheet>
            </x:ExcelWorksheets>
        </x:ExcelWorkbook>
    </xml>
    @endverbatim
    <![endif]-->

    <style>
        @page { size: landscape; margin: 0.3in; }
        table { border-collapse: collapse; table-layout: fixed; font-family: Calibri, Arial, sans-serif; font-size: 11pt; }
        td, th { vertical-align: middle; white-space: nowrap; }
        .judul { font-size: 18pt; font-weight: bold; text-align: center; height: 32px; }
        .sub   { font-size: 10pt; text-align: center; color: #333333; }
        .info  { font-size: 11pt; font-weight: bold; text-align: center; }
        .ringkas { font-size: 10pt; font-weight: bold; background: #F2F2F2; border: 1px solid #000000; text-align: left; mso-char-indent-count: 1; }
        th { background: #1E293B; color: #FFFFFF; font-weight: bold; text-align: center; border: 1px solid #94A3B8; padding: 6px 12px; height: 32px; }
        th.g-jasa  { background: #2563EB; }
        th.g-spare { background: #D97706; }
        th.g-trans { background: #059669; }
        td { border: 1px solid #A6A6A6; padding: 6px 12px; height: 32px; }
        tr.zebra td { background: #F2F2F2; }
        td.k-jasa, tr.zebra td.k-jasa   { background: #EFF6FF; }
        td.k-spare, tr.zebra td.k-spare { background: #FFFBEB; }
        td.k-trans, tr.zebra td.k-trans { background: #ECFDF5; }
        .c { text-align: center; }
        .l { text-align: left; mso-char-indent-count: 1; }
        .r { text-align: right; mso-char-indent-count: 1; }
        .b { font-weight: bold; }
        .txt, .wa { mso-number-format: '\@'; }
        .wa { text-align: left; mso-char-indent-count: 1; }
        .rp { mso-number-format: '\@'; text-align: right; mso-char-indent-count: 1; }
        .ok   { background: #D4EDDA; color: #155724; font-weight: bold; text-align: center; }
        .warn { background: #FFF3CD; color: #856404; font-weight: bold; text-align: center; }
        .abu  { background: #E2E3E5; color: #383D41; font-weight: bold; text-align: center; }
        .total td { background: #000000; color: #FFFFFF; font-weight: bold; border: 1px solid #000000; height: 28px; }
    </style>
</head>

<body>

@php

    /* FORMAT TANGGAL */
    $tglFmt = function ($v) {
        return !empty($v)
            ? \Carbon\Carbon::parse($v)->format('d/m/Y')
            : '-';
    };

    /* FORMAT JAM */
    $jamFmt = function ($v) {
        if (empty($v)) {
            return '-';
        }

        $c = \Carbon\Carbon::parse($v);

        return $c->format('H:i') === '00:00'
            ? '-'
            : $c->format('H:i') . ' WIB';
    };

    /* FORMAT RUPIAH */
    $rupiah = function ($v) {
        return 'Rp ' . number_format(
            (float) ($v ?? 0),
            0,
            ',',
            '.'
        );
    };

    /* JUMLAH DATA */
    $jumlahData = count($riwayatServis);

    /* TOTAL KEUANGAN */
    $sumJasa = 0;
    $sumSpare = 0;
    $sumDiskon = 0;
    $sumTransport = 0;
    $sumTotal = 0;

    foreach ($riwayatServis as $r) {
        $sumJasa += (float) ($r->biaya_jasa ?? 0);
        $sumSpare += (float) ($r->x_sparepart ?? 0);
        $sumTransport += (float) ($r->biaya_transport ?? 0);
        $sumDiskon += (float) ($r->x_diskon ?? 0);
        $sumTotal += (float) ($r->x_total_bayar ?? 0);
    }

    /* LEBAR KOLOM TEKS: mengikuti isi terpanjang, supaya tidak mepet / terpotong */
    $lebar = function ($nilai, $min) {
        $panjang = collect($nilai)->map(fn ($v) => mb_strlen((string) $v))->max() ?? 0;
        return min(600, max($min, $panjang * 9 + 50));
    };
    $baris = collect($riwayatServis);
    $lebarKet = fn ($jenis) => $lebar($baris->map(fn ($r) => $r->rincian->where('jenis', $jenis)->pluck('uraian')->implode('; ')), 180);

    $kolom = 38;

    /* KELOMPOK BIAYA: jenis => [judul, kelas header, kelas sel] */
    $kelompok = [
        'Jasa'      => ['JASA SERVICE', 'g-jasa', 'k-jasa'],
        'Sparepart' => ['SPAREPART', 'g-spare', 'k-spare'],
        'Transport' => ['TRANSPORT', 'g-trans', 'k-trans'],
    ];

@endphp

<table>

    <!-- LEBAR MASING-MASING KOLOM -->
    <colgroup>
        <col width="65">
        <col width="180">
        <col width="130">
        <col width="{{ $lebar($baris->pluck('nama'), 220) }}">
        <col width="180">
        <col width="{{ $lebar($baris->pluck('alamat'), 260) }}">
        <col width="185">
        <col width="185">
        <col width="{{ $lebar($baris->pluck('jenis_unit'), 170) }}">
        <col width="{{ $lebar($baris->pluck('merek'), 150) }}">
        <col width="{{ $lebar($baris->pluck('tipe_model'), 180) }}">
        <col width="{{ $lebar($baris->pluck('keluhan'), 260) }}">
        <col width="210">
        <col width="130">
        <col width="150">
        <col width="{{ $lebar($baris->pluck('nama_teknisi'), 260) }}">
        @foreach(array_keys($kelompok) as $jenis)
            <col width="{{ $lebarKet($jenis) }}">
            <col width="80">
            <col width="140">
            <col width="140">
        @endforeach
        <col width="140">
        <col width="160">
        <col width="170">
        <col width="160">
        <col width="150">
        <col width="160">
        <col width="160">
        <col width="200">
        <col width="200">
        <col width="{{ $lebar($baris->pluck('catatan_hasil'), 260) }}">
    </colgroup>

    <!-- BARIS 1: JUDUL -->
    <tr>
        <td colspan="8" align="center"
            class="judul"
            style="border:none;">
            JAWARATECH — LAPORAN REKAPITULASI SERVIS & FOLLOW-UP
        </td>
        <td colspan="{{ $kolom - 8 }}" style="border:none;"></td>
    </tr>

    <!-- BARIS 2: IDENTITAS -->
    <tr>
        <td colspan="8" align="center"
            class="sub"
            style="border:none;">
            Dikelola oleh CV Jawara Tiga Pendiri
            &nbsp;|&nbsp;
            Pusat Madiun/Caruban &amp; Magetan
            &nbsp;|&nbsp;
            WhatsApp: +62 822-2808-4708
        </td>
        <td colspan="{{ $kolom - 8 }}" style="border:none;"></td>
    </tr>

    <!-- BARIS 3: PERIODE -->
    <tr>
        <td colspan="8" align="center"
            class="info"
            style="border:none; height:30px;">

            Kode Laporan: {{ $kodeLaporan ?? '-' }} &nbsp;|&nbsp; Cabang: {{ $namaCabang ?? '-' }} &nbsp;|&nbsp; Periode Tanggal Registrasi: {{ $periode ?? '-' }}

            @if(isset($konsumen))
                &nbsp; | &nbsp;
                Konsumen: {{ $konsumen->nama }}

                &nbsp; | &nbsp;
                WA: {{ $konsumen->no_whatsapp ?? '-' }}

                &nbsp; | &nbsp;
                Alamat: {{ $konsumen->alamat ?? '-' }}
            @endif

        </td>
        <td colspan="{{ $kolom - 8 }}" style="border:none;"></td>
    </tr>

    <!-- BARIS 4: RINGKASAN -->
    <tr>
        <td colspan="4" class="ringkas">Jumlah Data Servis: {{ $jumlahData }}</td>
        <td colspan="6" class="ringkas">Total Biaya Jasa: {{ $rupiah($sumJasa) }}</td>
        <td colspan="6" class="ringkas">Total Sparepart: {{ $rupiah($sumSpare) }}</td>
        <td colspan="6" class="ringkas">Total Transport: {{ $rupiah($sumTransport) }}</td>
        <td colspan="6" class="ringkas">Total Diskon: {{ $rupiah($sumDiskon) }}</td>
        <td colspan="10" class="ringkas">Total Pemasukan: {{ $rupiah($sumTotal) }}</td>
    </tr>

    <!-- BARIS 5 & 6: HEADER KOLOM -->
    <tr>
        <th rowspan="2">NO</th>
        <th rowspan="2">TGL REGISTRASI</th>
        <th rowspan="2">JAM</th>
        <th rowspan="2">NAMA KONSUMEN</th>
        <th rowspan="2">NO. WHATSAPP</th>
        <th rowspan="2">ALAMAT</th>
        <th rowspan="2">NO TIKET</th>
        <th rowspan="2">INVOICE</th>
        <th rowspan="2">UNIT</th>
        <th rowspan="2">MEREK</th>
        <th rowspan="2">MODEL</th>
        <th rowspan="2">KELUHAN</th>
        <th rowspan="2">PERKIRAAN SELESAI</th>
        <th rowspan="2">STATUS</th>
        <th rowspan="2">TGL CLOSING</th>
        <th rowspan="2">TEKNISI</th>
        @foreach($kelompok as $g)
            <th colspan="4" class="{{ $g[1] }}">{{ $g[0] }}</th>
        @endforeach
        <th rowspan="2">DISKON</th>
        <th rowspan="2">TOTAL BAYAR</th>
        <th rowspan="2">METODE</th>
        <th rowspan="2">STATUS BAYAR</th>
        <th rowspan="2">GARANSI</th>
        <th rowspan="2">MASA GARANSI</th>
        <th rowspan="2">BERLAKU S.D.</th>
        <th rowspan="2">NEXT SERVICE</th>
        <th rowspan="2">HASIL FOLLOW-UP</th>
        <th rowspan="2">CATATAN HASIL</th>
    </tr>
    <tr>
        @foreach($kelompok as $g)
            <th class="{{ $g[1] }}">KETERANGAN</th>
            <th class="{{ $g[1] }}">QTY</th>
            <th class="{{ $g[1] }}">HARGA</th>
            <th class="{{ $g[1] }}">TOTAL</th>
        @endforeach
    </tr>

    <!-- DATA SERVIS -->
    @forelse($riwayatServis as $index => $item)

        @php

            $isGaransi = str_contains(
                strtolower($item->status_garansi ?? ''),
                'aktif'
            );

            $hariGaransi = $item->x_garansi_hari !== null
                ? (int) preg_replace(
                    '/\D/',
                    '',
                    (string) $item->x_garansi_hari
                )
                : null;

            $nextService = $item->tanggal_jadwal_fu
                ?? $item->tanggal_jatuh_tempo
                ?? null;

            $fuStatus = $item->status_follow_up
                ?? 'Belum Dihubungi';

            $statusBayar = $item->x_status_bayar ?? null;

            $kelasRow = $index % 2 === 1 ? 'zebra' : '';

            /*
             * Nomor WhatsApp diambil langsung dari JOIN ms_konsumen.
             * Tidak dikonversi menjadi integer atau float.
             */
            $nomorWA = $item->no_whatsapp ?? null;

            $nomorWA = $nomorWA !== null
                ? trim((string) $nomorWA)
                : '';

        @endphp

        <tr class="{{ $kelasRow }}">

            <td class="c b">
                {{ $index + 1 }}
            </td>

            <td class="c txt">
                {{ $tglFmt($item->created_at) }}
            </td>

            <td class="c txt">
                {{ $jamFmt($item->created_at) }}
            </td>

            <td class="l b">
                {{ $item->nama ?? '-' }}
            </td>

            <!-- WHATSAPP: DIPAKSA MENJADI TEKS -->
            <td class="wa">
    @if($nomorWA !== '')
        {{ $nomorWA }}
    @else
        -
    @endif
</td>

            <td class="l">
                {{ $item->alamat ?? '-' }}
            </td>

            <td class="l b txt">
                {{ $item->no_tiket ?? '-' }}
            </td>

            <td class="l txt">
                {{ $item->no_invoice ?? 'Belum Cetak' }}
            </td>

            <td class="l b">
                {{ $item->jenis_unit ?? '-' }}
            </td>

            <td class="l b">
                {{ $item->merek ?? '-' }}
            </td>

            <td class="l txt">
                {{ $item->tipe_model ?? '-' }}
            </td>

            <td class="l">
                {{ $item->keluhan ?? '-' }}
            </td>

            <td class="c txt">
                {{ $tglFmt($item->x_perkiraan) }}
            </td>

            <td class="{{ ($item->status ?? '') === 'Selesai' ? 'ok' : 'warn' }}">
                {{ $item->status ?? 'Proses' }}
            </td>

            <td class="c txt">
                {{ $tglFmt($item->x_tgl_closing) }}
            </td>

            <td class="l">
                {{ $item->nama_teknisi ?? 'Belum Ditugaskan' }}
            </td>

            @foreach($kelompok as $jenis => $g)
                @php $isi = $item->rincian->where('jenis', $jenis); @endphp
                <td class="l {{ $g[2] }}">{{ $isi->pluck('uraian')->implode('; ') ?: '-' }}</td>
                <td class="c txt {{ $g[2] }}">{{ $isi->pluck('qty')->implode('; ') ?: '-' }}</td>
                <td class="rp {{ $g[2] }}">{{ $isi->map(fn ($d) => $rupiah($d->harga_satuan))->implode('; ') ?: '-' }}</td>
                <td class="rp b {{ $g[2] }}">{{ $rupiah($isi->sum('subtotal')) }}</td>
            @endforeach

            <td class="rp">
                {{ $rupiah($item->x_diskon) }}
            </td>

            <td class="rp b">
                {{ $rupiah($item->x_total_bayar) }}
            </td>

            <td class="c">
                {{ $item->metode_pembayaran ?? '-' }}
            </td>

            <td class="{{ $statusBayar
                ? (strtolower($statusBayar) === 'lunas' ? 'ok' : 'warn')
                : 'c' }}">
                {{ $statusBayar ?? '-' }}
            </td>

            <td class="{{ $isGaransi ? 'ok' : 'abu' }}">
                {{ $isGaransi ? 'Valid' : 'Non-Garansi' }}
            </td>

            <td class="c">
                {{ $hariGaransi ? $hariGaransi . ' Hari' : '-' }}
            </td>

            <td class="c txt">
                {{ $tglFmt($item->x_garansi_sampai) }}
            </td>

            <td class="c txt">
                {{ !empty($nextService)
                    ? $tglFmt($nextService)
                    : 'Belum Dijadwalkan' }}
            </td>

            <td class="{{ $fuStatus === 'Belum Dihubungi' ? 'warn' : 'ok' }}">
                {{ $fuStatus }}
            </td>

            <td class="l">
                {{ $item->catatan_hasil ?? '-' }}
            </td>

        </tr>

    @empty

        <tr>
            <td colspan="{{ $kolom }}"
                class="c"
                style="height:40px;">
                Tidak ada riwayat servis tercatat pada periode ini.
            </td>
        </tr>

    @endforelse

    <!-- BARIS TOTAL -->
    @if($jumlahData > 0)

        <tr class="total">

            <td colspan="16" style="text-align:right;">
                TOTAL ({{ $jumlahData }} servis)
            </td>

            @foreach([$sumJasa, $sumSpare, $sumTransport] as $jumlah)
                <td colspan="3"></td>
                <td class="rp">{{ $rupiah($jumlah) }}</td>
            @endforeach

            <td class="rp">
                {{ $rupiah($sumDiskon) }}
            </td>

            <td class="rp">
                {{ $rupiah($sumTotal) }}
            </td>

            <td colspan="8"></td>

        </tr>

    @endif

</table>

</body>
</html>