<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>PACKING LIST — {{ $summary['meta']['packing_list_no'] ?: $delivery->delivery_no }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 14mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 11px;
            line-height: 1.35;
            color: #111;
            margin: 0;
            background: #e5e7eb;
        }
        .toolbar {
            position: sticky;
            top: 0;
            z-index: 20;
            background: #0f172a;
            color: #f8fafc;
            padding: 10px 16px;
            border-bottom: 1px solid #334155;
            font-size: 12px;
        }
        .toolbar-form {
            max-width: 210mm;
            margin: 0 auto;
            display: flex;
            flex-wrap: wrap;
            gap: 8px 12px;
            align-items: flex-end;
        }
        .toolbar label {
            display: flex;
            flex-direction: column;
            gap: 3px;
            font-size: 10px;
            color: #cbd5e1;
        }
        .toolbar input {
            background: #1e293b;
            border: 1px solid #475569;
            color: #fff;
            border-radius: 4px;
            padding: 4px 8px;
            font-size: 11px;
            min-width: 120px;
        }
        .toolbar-actions {
            margin-left: auto;
            display: flex;
            gap: 8px;
        }
        .btn {
            border: 1px solid #475569;
            background: #1e293b;
            color: #fff;
            padding: 6px 12px;
            border-radius: 5px;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-primary {
            background: #2563eb;
            border-color: #2563eb;
        }
        .sheet {
            width: 210mm;
            min-height: 290mm;
            margin: 16px auto;
            background: #fff;
            padding: 12mm 13mm;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.12);
        }
        .doc-title {
            text-align: center;
            font-size: 17px;
            font-weight: 700;
            letter-spacing: 0.6px;
            margin: 0 0 8px 0;
        }
        .doc-frame {
            border: 1px solid #111;
        }
        .meta-grid {
            width: 100%;
            border-collapse: collapse;
        }
        .meta-grid > tbody > tr > td {
            vertical-align: top;
            padding: 0;
        }
        .col-left {
            width: 52%;
            border-right: 1px solid #111;
        }
        .col-right {
            width: 48%;
        }
        .box {
            padding: 6px 9px;
            border-bottom: 1px solid #111;
        }
        .box-label {
            font-weight: 700;
            margin-bottom: 4px;
            font-size: 11px;
        }
        .box-label-plain {
            font-weight: 400;
            margin-bottom: 4px;
            font-size: 11px;
        }
        .box-body {
            padding-left: 12px;
            font-size: 10.5px;
        }
        .box-body-tight {
            padding-left: 12px;
            font-size: 10.5px;
            line-height: 1.4;
        }
        .sub-grid {
            width: 100%;
            border-collapse: collapse;
        }
        .sub-grid td {
            vertical-align: top;
            padding: 5px 8px;
            font-size: 10.5px;
        }
        .sub-grid tr + tr td {
            border-top: 1px solid #111;
        }
        .sub-left {
            width: 42%;
            border-right: 1px solid #111;
        }
        .sub-value {
            padding-left: 10px;
            margin-top: 3px;
            min-height: 14px;
        }
        .no-date-row {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            padding: 4px 10px 6px 14px;
            font-size: 11px;
        }
        .remark-box {
            padding: 6px 9px;
            min-height: 155px;
        }
        .remark-body {
            padding: 6px 0 0 18px;
            white-space: pre-line;
            font-size: 10.5px;
        }
        .items-table {
            width: 100%;
            border-collapse: collapse;
        }
        .items-table th {
            border-top: 1px solid #111;
            border-bottom: 1px solid #111;
            padding: 6px 6px;
            font-weight: 400;
            font-size: 11px;
            text-align: center;
            vertical-align: middle;
        }
        .items-table th + th,
        .items-table td + td {
            border-left: 1px solid #111;
        }
        .items-table th.no-left-border {
            border-left: none;
        }
        .items-table td {
            padding: 3px 6px;
            font-size: 10.5px;
            vertical-align: top;
        }
        .items-body tr.item-row td {
            padding-top: 4px;
            padding-bottom: 4px;
        }
        .items-body tr.filler-row td {
            height: 145px;
        }
        .desc-cell {
            display: flex;
            justify-content: space-between;
            gap: 10px;
        }
        .desc-name {
            flex: 1;
        }
        .desc-code {
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
            text-align: right;
        }
        .pair-cell {
            display: flex;
            justify-content: space-between;
            gap: 6px;
            font-variant-numeric: tabular-nums;
        }
        .pair-num {
            flex: 1;
            text-align: right;
        }
        .pair-unit {
            min-width: 24px;
            text-align: left;
        }
        .total-row td {
            border-top: 1px solid #111;
            padding: 6px 6px;
            font-size: 10.5px;
            font-weight: 400;
        }
        .signature-wrap {
            display: flex;
            justify-content: flex-end;
            margin-top: 16mm;
            padding-right: 4mm;
        }
        .signature-block {
            width: 56%;
            display: flex;
            align-items: flex-end;
            gap: 18px;
        }
        .signed-by-label {
            font-weight: 700;
            font-size: 11px;
            white-space: nowrap;
            padding-bottom: 2px;
        }
        .signed-line-area {
            flex: 1;
            text-align: center;
        }
        .wet-sign-space {
            height: 54px;
        }
        .director-name {
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.4px;
            padding-bottom: 3px;
            border-bottom: 1px solid #111;
        }
        @media print {
            body {
                background: #fff;
            }
            .toolbar {
                display: none !important;
            }
            .sheet {
                width: auto;
                min-height: auto;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
            .items-body tr.filler-row td {
                height: 120px;
            }
        }
    </style>
</head>
<body>
@php
    $meta = $summary['meta'];
    $shipper = $summary['shipper'];
    $rows = $summary['rows'];
    $totals = $summary['totals'];
    $customer = $delivery->customer;
    $fmtQty = static fn (float $v): string => number_format($v, fmod($v, 1.0) == 0.0 ? 0 : 2, '.', ',');
    $fmtKg = static fn (float $v): string => number_format($v, 2, '.', ',');
@endphp

<div class="toolbar">
    <form method="GET" action="{{ route('deliveries.packing-list', $delivery) }}" class="toolbar-form">
        <label>
            No. Packing List
            <input type="text" name="packing_list_no" value="{{ $meta['packing_list_no'] }}">
        </label>
        <label>
            Tanggal Dokumen
            <input type="text" name="doc_date" value="{{ $meta['doc_date'] }}">
        </label>
        <label>
            Port of Loading
            <input type="text" name="port_of_loading" value="{{ $meta['port_of_loading'] }}">
        </label>
        <label>
            Carrier
            <input type="text" name="carrier" value="{{ $meta['carrier'] }}">
        </label>
        <label>
            Sailing On Or About
            <input type="text" name="sailing_date" value="{{ $meta['sailing_date'] }}">
        </label>
        <label>
            Buyer
            <input type="text" name="buyer" value="{{ $meta['buyer'] }}">
        </label>
        <label>
            Remark
            <input type="text" name="remarks" value="{{ $meta['remarks'] }}">
        </label>
        <div class="toolbar-actions">
            <button type="submit" class="btn">Terapkan</button>
            <button type="button" class="btn btn-primary" onclick="window.print()">Cetak / Print</button>
        </div>
    </form>
</div>

<div class="sheet">
    <h1 class="doc-title">PACKING LIST</h1>

    <div class="doc-frame">
        <table class="meta-grid">
            <tbody>
                <tr>
                    <td class="col-left">
                        <div class="box">
                            <div class="box-label">1. Shipper</div>
                            <div class="box-body-tight">
                                <div>{{ $shipper['name'] }}</div>
                                <div>NPWP {{ $shipper['npwp'] }}</div>
                                @foreach(preg_split('/\r\n|\r|\n/', trim($shipper['address'])) as $line)
                                    <div>{{ $line }}</div>
                                @endforeach
                                @if($shipper['phone'] !== '' || $shipper['fax'] !== '')
                                    <div style="margin-top: 3px;">
                                        @if($shipper['phone'] !== '')Telp: {{ $shipper['phone'] }}.@endif
                                        @if($shipper['fax'] !== '') Fax: {{ $shipper['fax'] }}@endif
                                    </div>
                                @endif
                            </div>
                        </div>

                        <div class="box">
                            <div class="box-label">2. Consignee</div>
                            <div class="box-body-tight">
                                <div>{{ $customer?->customer_name ?? '—' }}</div>
                                @if($customer?->address)
                                    <div style="white-space: pre-line;">{{ $customer->address }}</div>
                                @endif
                                @if($customer?->phone)
                                    <div style="margin-top: 8px;">Telp: {{ $customer->phone }}</div>
                                @endif
                            </div>
                        </div>

                        <div class="box">
                            <div class="box-label-plain">3. Buyer</div>
                            <div class="box-body">{{ $meta['buyer'] ?: 'Same As Consignee' }}</div>
                        </div>

                        <table class="sub-grid">
                            <tr>
                                <td class="sub-left">
                                    <div>4. Port of Loading</div>
                                    <div class="sub-value">{{ $meta['port_of_loading'] ?: '**********' }}</div>
                                </td>
                                <td>
                                    <div>5. Final Destination</div>
                                    <div class="sub-value">{{ $meta['final_destination'] }}</div>
                                </td>
                            </tr>
                            <tr>
                                <td class="sub-left">
                                    <div>6. Carrier</div>
                                    <div class="sub-value">{{ $meta['carrier'] }}</div>
                                </td>
                                <td>
                                    <div>7. Sailing On Or About</div>
                                    <div class="sub-value">{{ $meta['sailing_date'] }}</div>
                                </td>
                            </tr>
                        </table>
                    </td>

                    <td class="col-right">
                        <div class="box">
                            <div class="box-label-plain">8. Packing List No. &amp; Date</div>
                            <div class="no-date-row">
                                <strong>{{ $meta['packing_list_no'] ?: $delivery->delivery_no }}</strong>
                                <span>{{ $meta['doc_date'] }}</span>
                            </div>
                        </div>

                        <div class="remark-box">
                            <div class="box-label-plain">9. Remark :</div>
                            <div class="remark-body">{{ $meta['remarks'] !== '' ? $meta['remarks'] : '-' }}</div>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>

        <table class="items-table">
            <thead>
                <tr>
                    <th style="width: 11%;">Marks &amp; No<br>Of Pkgs</th>
                    <th style="width: 41%; border-right: 1px solid #111;">11. Description Of Goods</th>
                    <th class="no-left-border" style="width: 10%;">12.</th>
                    <th class="no-left-border" style="width: 11%;">Qty</th>
                    <th style="width: 13.5%;">13. Net Weight</th>
                    <th style="width: 13.5%;">14. Gross Weight</th>
                </tr>
            </thead>
            <tbody class="items-body">
                @forelse($rows as $row)
                    <tr class="item-row">
                        <td></td>
                        <td>
                            <div class="desc-cell">
                                <span class="desc-name">{{ $row['description'] }}</span>
                                <span class="desc-code">{{ $row['part_number'] }}</span>
                            </div>
                        </td>
                        <td style="border-left: 1px solid #111;">
                            <div class="pair-cell">
                                <span class="pair-num">{{ $row['rack_count'] > 0 ? $row['rack_count'] : '-' }}</span>
                                <span class="pair-unit">Rack</span>
                            </div>
                        </td>
                        <td style="border-left: none;">
                            <div class="pair-cell">
                                <span class="pair-num">{{ $fmtQty((float) $row['qty']) }}</span>
                                <span class="pair-unit">{{ $row['uom'] }}</span>
                            </div>
                        </td>
                        <td>
                            <div class="pair-cell">
                                <span class="pair-num">{{ $fmtKg((float) $row['net_weight']) }}</span>
                                <span class="pair-unit" style="min-width: 16px;">Kg</span>
                            </div>
                        </td>
                        <td>
                            <div class="pair-cell">
                                <span class="pair-num">{{ $fmtKg((float) $row['gross_weight']) }}</span>
                                <span class="pair-unit" style="min-width: 16px;">Kg</span>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr class="item-row">
                        <td colspan="6" style="text-align: center; padding: 14px;">Tidak ada item.</td>
                    </tr>
                @endforelse
                <tr class="filler-row">
                    <td></td>
                    <td></td>
                    <td style="border-left: 1px solid #111;"></td>
                    <td style="border-left: none;"></td>
                    <td></td>
                    <td></td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="total-row">
                    <td style="text-align: center;">Total</td>
                    <td></td>
                    <td style="border-left: 1px solid #111;">
                        <div class="pair-cell">
                            <span class="pair-num">{{ $totals['racks'] }}</span>
                            <span class="pair-unit">Rack</span>
                        </div>
                    </td>
                    <td style="border-left: none;">
                        <div class="pair-cell">
                            <span class="pair-num">{{ $fmtQty((float) $totals['qty']) }}</span>
                            <span class="pair-unit">{{ $totals['uom'] }}</span>
                        </div>
                    </td>
                    <td>
                        <div class="pair-cell">
                            <span class="pair-num">{{ $fmtKg((float) $totals['net_weight']) }}</span>
                            <span class="pair-unit" style="min-width: 16px;">Kg</span>
                        </div>
                    </td>
                    <td>
                        <div class="pair-cell">
                            <span class="pair-num">{{ $fmtKg((float) $totals['gross_weight']) }}</span>
                            <span class="pair-unit" style="min-width: 16px;">Kg</span>
                        </div>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>

    <div class="signature-wrap">
        <div class="signature-block">
            <span class="signed-by-label">15. Signed By</span>
            <div class="signed-line-area">
                <div class="wet-sign-space"></div>
                <div class="director-name">{{ $shipper['director_name'] ?: 'HWANG MINHA' }}</div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
