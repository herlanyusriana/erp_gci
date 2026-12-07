<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>FM-SHE-FL-01 — Check Sheet Pengisian Daya Aki Forklift Elektrik</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 10mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            margin: 0;
            padding: 0;
            color: #111827;
            background: #f3f4f6;
            font-size: 11px;
        }
        .toolbar {
            padding: 10px 18px;
            background: #ffffff;
            border-bottom: 1px solid #d1d5db;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }
        .btn {
            padding: 8px 16px;
            border-radius: 6px;
            border: 1px solid #24106C;
            background: #24106C;
            color: #ffffff;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }
        .sheet {
            width: 277mm;
            margin: 14px auto;
            padding: 10mm;
            background: #ffffff;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
        }
        .title-banner {
            background: #17345b;
            color: #ffffff;
            text-align: center;
            padding: 10px 16px;
            border-radius: 6px;
            font-size: 16px;
            font-weight: 800;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .meta-box {
            width: 72%;
            margin: 10px auto 14px;
            background: #17345b;
            color: #ffffff;
            border-radius: 6px;
            padding: 8px 16px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px 24px;
            font-size: 11.5px;
            font-weight: 600;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .meta-line {
            border-bottom: 1px dotted rgba(255, 255, 255, 0.55);
            padding-bottom: 3px;
            display: flex;
            justify-content: space-between;
            gap: 8px;
        }
        .section-title {
            font-size: 12.5px;
            font-weight: 800;
            margin: 8px 0 6px;
            color: #111827;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border: 1px solid #6b7280;
            padding: 4px 6px;
            text-align: center;
            vertical-align: middle;
        }
        th {
            background: #e2e8f0;
            color: #0f172a;
            font-weight: 700;
            font-size: 10.5px;
            line-height: 1.25;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        tr:nth-child(even) td {
            background: #f8fafc;
        }
        .ok {
            color: #15803d;
            font-weight: 700;
        }
        .ng {
            color: #b91c1c;
            font-weight: 800;
        }
        .warn {
            color: #b45309;
            font-weight: 700;
        }
        .muted {
            color: #6b7280;
        }
        .left {
            text-align: left;
        }
        .footer-grid {
            margin-top: 14px;
            display: grid;
            grid-template-columns: 1.3fr 1fr;
            gap: 16px;
            align-items: start;
        }
        .notes-box {
            border: 1px solid #9ca3af;
            border-radius: 4px;
            padding: 8px 10px;
            min-height: 68px;
            font-size: 10px;
            line-height: 1.45;
        }
        .sign-table th {
            background: #f1f5f9;
            font-size: 10px;
            padding: 4px;
        }
        .sign-table td {
            height: 46px;
            font-size: 10px;
            vertical-align: bottom;
        }
        .hazard-bar {
            margin-top: 12px;
            height: 8px;
            background: repeating-linear-gradient(
                -45deg,
                #facc15,
                #facc15 10px,
                #111827 10px,
                #111827 20px
            );
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        @media print {
            body {
                background: #ffffff;
            }
            .toolbar {
                display: none;
            }
            .sheet {
                width: 100%;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <div>
            <strong>FM-SHE-FL-01</strong> &mdash; {{ $monthLabel }} &bull; Unit: {{ $forkliftLabel }} &bull; Area: {{ $areaLabel }}
        </div>
        <button type="button" class="btn" onclick="window.print()">Cetak / Print FM-SHE-FL-01</button>
    </div>

    <div class="sheet">
        <div class="title-banner">
            CHECK SHEET HARIAN PENGISIAN DAYA AKI FORKLIFT ELEKTRIK
        </div>

        <div class="meta-box">
            <div class="meta-line"><span>No. Dokumen:</span><strong>FM-SHE-FL-01</strong></div>
            <div class="meta-line"><span>Bulan / Tahun:</span><strong>{{ $monthLabel }}</strong></div>
            <div class="meta-line"><span>Unit / No. Forklift:</span><strong>{{ $forkliftLabel }}</strong></div>
            <div class="meta-line"><span>Area Charging:</span><strong>{{ $areaLabel }}</strong></div>
        </div>

        <div class="section-title">A. Tabel Pencatatan Harian PIC</div>

        <table>
            <thead>
                <tr>
                    <th style="width: 34px;">Tgl</th>
                    @if ($showUnitColumn)
                        <th style="width: 78px;">Unit</th>
                    @endif
                    <th style="width: 44px;">Shift</th>
                    <th style="width: 62px;">Jam<br>Mulai</th>
                    <th style="width: 62px;">Jam<br>Selesai</th>
                    <th style="width: 68px;">Kapasitas<br>Awal (%)</th>
                    <th style="width: 88px;">Status Akhir<br>(Full/Cukup)</th>
                    <th style="width: 96px;">Kondisi Soket &amp; Kabel<br>(OK/NG)</th>
                    <th style="width: 90px;">Level Air Aki<br>(OK/Tambah)</th>
                    <th style="width: 104px;">Kebersihan Area &amp; Ventilasi<br>(OK/NG)</th>
                    <th style="width: 104px;">PIC Mulai / Selesai</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sheetRows as $row)
                    <tr>
                        <td><strong>{{ $row['day'] }}</strong></td>
                        @if ($showUnitColumn)
                            <td>{{ $row['forklift_code'] }}</td>
                        @endif
                        <td>{{ $row['shift'] }}</td>
                        <td>{{ $row['jam_mulai'] }}</td>
                        <td>{{ $row['jam_selesai'] }}</td>
                        <td>{{ $row['initial_battery_pct'] }}</td>
                        <td>
                            @if ($row['final_status'] === 'FULL')
                                <span class="ok">FULL</span>
                            @elseif ($row['final_status'] === 'CUKUP')
                                <span class="warn">CUKUP</span>
                            @else
                                <span class="muted">{{ $row['final_status'] }}</span>
                            @endif
                        </td>
                        <td>
                            @if ($row['socket_cable_status'] === 'OK')
                                <span class="ok">&#10004; OK</span>
                            @elseif ($row['socket_cable_status'] === 'NG')
                                <span class="ng">&#10008; NG</span>
                            @else
                                <span class="muted">&mdash;</span>
                            @endif
                        </td>
                        <td>
                            @if ($row['battery_water_status'] === 'OK')
                                <span class="ok">OK</span>
                            @elseif ($row['battery_water_status'] === 'TAMBAH')
                                <span class="warn">Tambah</span>
                            @else
                                <span class="muted">&mdash;</span>
                            @endif
                        </td>
                        <td>
                            @if ($row['area_cleanliness_status'] === 'OK')
                                <span class="ok">OK</span>
                            @elseif ($row['area_cleanliness_status'] === 'NG')
                                <span class="ng">NG</span>
                            @else
                                <span class="muted">&mdash;</span>
                            @endif
                        </td>
                        <td class="left">{{ $row['pic_label'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="footer-grid">
            <div class="notes-box">
                <strong>Catatan K3 &amp; Aturan Keselamatan (FM-SHE-FL-01):</strong><br>
                1. Pastikan forklift dalam kondisi mati (OFF) &amp; rem parkir aktif sebelum menyambung soket charger.<br>
                2. Jika <strong>Kondisi Soket &amp; Kabel = NG</strong>, pengisian daya DILARANG &amp; wajib lapor ke Maintenance.<br>
                3. Jika <strong>Level Air Aki = Tambah</strong> atau <strong>Ventilasi = NG</strong>, segera lakukan tindakan perbaikan K3.
                @if ($remarksList !== [])
                    <br><strong>Log Temuan Bulan Ini:</strong>
                    {{ implode(' ; ', $remarksList) }}
                @endif
            </div>
            <table class="sign-table">
                <thead>
                    <tr>
                        <th>Diperiksa Oleh (PIC / Operator)</th>
                        <th>Diketahui Oleh (SHE / Safety)</th>
                        <th>Disetujui Oleh (Head / Warehouse)</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>&nbsp;</td>
                        <td>&nbsp;</td>
                        <td>&nbsp;</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="hazard-bar"></div>
    </div>
</body>
</html>
