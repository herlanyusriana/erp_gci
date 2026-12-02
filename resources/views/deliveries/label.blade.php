<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>LABEL PENGIRIMAN · {{ $delivery->delivery_no }}</title>
    <style id="page-size-style">
        @if ($paper === 'a4')
            @page {
                size: A4 portrait;
                margin: 10mm;
            }
        @else
            @page {
                size: 150mm 100mm;
                margin: 0;
            }
        @endif
    </style>
    <style>
        * {
            box-sizing: border-box;
        }
        html, body {
            margin: 0;
            padding: 0;
            background: #e5e7eb;
            font-family: Arial, Helvetica, sans-serif;
            color: #000000;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .no-print {
            position: sticky;
            top: 0;
            z-index: 20;
            background: #111827;
            color: #ffffff;
            padding: 10px 16px;
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.2);
        }
        .toolbar-title {
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 0.04em;
        }
        .toolbar-sub {
            font-size: 11px;
            color: #cbd5e1;
            margin-top: 2px;
        }
        .toolbar-controls {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: flex-end;
        }
        .control-group {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }
        .control-group label {
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #cbd5e1;
            font-weight: 600;
        }
        .control-group input,
        .control-group select {
            height: 30px;
            padding: 4px 8px;
            border: 1px solid #475569;
            border-radius: 5px;
            background: #1e293b;
            color: #ffffff;
            font-size: 12px;
        }
        .control-group input {
            width: 110px;
        }
        .control-group input.input-wide {
            width: 170px;
        }
        .btn-print {
            height: 32px;
            padding: 0 16px;
            background: #ffffff;
            color: #000000;
            border: none;
            border-radius: 5px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            letter-spacing: 0.03em;
        }
        .btn-print:hover {
            background: #f1f5f9;
        }
        .preview-stage {
            padding: 18px 12px 32px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 14px;
        }
        .sheet-wrapper {
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .label-card {
            width: 150mm;
            height: 100mm;
            background: #ffffff;
            border: 1.5px solid #000000;
            padding: 2mm;
            overflow: hidden;
        }
        .outer-frame {
            width: 100%;
            height: 100%;
            border: 1.5px solid #000000;
            display: flex;
            flex-direction: column;
        }
        .row-header {
            display: flex;
            height: 19mm;
            border-bottom: 1.3px solid #000000;
            flex-shrink: 0;
        }
        .cell-line {
            width: 18%;
            border-right: 1.3px solid #000000;
            padding: 1.2mm 1.5mm;
            display: flex;
            flex-direction: column;
        }
        .cell-description {
            width: 82%;
            padding: 1.2mm 2.5mm;
            display: flex;
            flex-direction: column;
        }
        .field-caption {
            font-size: 7.5pt;
            font-weight: 700;
            line-height: 1.1;
            color: #000000;
        }
        .line-value {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16pt;
            font-weight: 700;
            line-height: 1;
            text-align: center;
        }
        .desc-value {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 15pt;
            font-weight: 700;
            line-height: 1.15;
            text-align: center;
            word-break: break-word;
            overflow: hidden;
        }
        .row-middle {
            display: flex;
            height: 52mm;
            border-bottom: 1.3px solid #000000;
            flex-shrink: 0;
        }
        .left-stack {
            width: 18%;
            border-right: 1.3px solid #000000;
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        .stack-box {
            flex: 1;
            border-bottom: 1.3px solid #000000;
            padding: 1mm 1.2mm;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        .stack-box:last-child {
            border-bottom: none;
        }
        .stack-value-lg {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16pt;
            font-weight: 700;
            line-height: 1;
        }
        .stack-value-md {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12.5pt;
            font-weight: 700;
            line-height: 1.05;
            text-align: center;
            word-break: break-word;
        }
        .right-table-wrap {
            width: 82%;
            height: 100%;
        }
        table.parts-grid {
            width: 100%;
            height: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        table.parts-grid th,
        table.parts-grid td {
            border-right: 1.3px solid #000000;
            border-bottom: 1.3px solid #000000;
            padding: 0.8mm 1.4mm;
            vertical-align: middle;
        }
        table.parts-grid th:last-child,
        table.parts-grid td.col-wo {
            border-right: none;
        }
        table.parts-grid tbody tr:last-child td {
            border-bottom: none;
        }
        table.parts-grid thead th {
            height: 6mm;
            font-size: 8pt;
            font-weight: 700;
            text-align: center;
            background: #ffffff;
        }
        table.parts-grid tbody td {
            height: 15.3mm;
        }
        .col-part-no {
            font-size: 10pt;
            font-weight: 700;
            text-align: center;
            word-break: break-word;
            letter-spacing: 0.01em;
        }
        .col-row-qty {
            font-size: 10.5pt;
            font-weight: 700;
            text-align: center;
        }
        .col-model {
            font-size: 10.5pt;
            font-weight: 700;
            text-align: center;
            word-break: break-word;
        }
        .col-wo {
            text-align: center;
            vertical-align: middle;
            padding: 1mm 1.2mm !important;
            border-left: 1.3px solid #000000;
            border-bottom: none !important;
        }
        .qr-box {
            display: flex;
            justify-content: center;
            align-items: center;
            margin-bottom: 1mm;
        }
        .qr-box svg {
            width: 22mm;
            height: 22mm;
            display: block;
        }
        .wo-caption {
            font-size: 6.5pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            line-height: 1.1;
            margin-bottom: 0.5mm;
        }
        .wo-numbers {
            font-size: 7.5pt;
            font-weight: 700;
            line-height: 1.15;
            word-break: break-word;
        }
        .row-lot {
            display: flex;
            height: 14mm;
            border-bottom: 1.3px solid #000000;
            flex-shrink: 0;
        }
        .cell-lno {
            width: 18%;
            border-right: 1.3px solid #000000;
            padding: 0.8mm 1.2mm;
            display: flex;
            flex-direction: column;
        }
        .lno-value {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 10pt;
            font-weight: 700;
            text-align: center;
            word-break: break-word;
        }
        .cell-lot-delivery {
            width: 37%;
            border-right: 1.3px solid #000000;
            padding: 0.8mm 1.5mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .lot-main {
            font-size: 11pt;
            font-weight: 700;
            text-align: center;
            line-height: 1.1;
        }
        .lot-do {
            font-size: 7pt;
            color: #334155;
            text-align: center;
            line-height: 1;
        }
        .cell-inspection {
            width: 45%;
            padding: 0.8mm 1.5mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .shift-value {
            font-size: 11pt;
            font-weight: 700;
            text-align: center;
            line-height: 1.1;
        }
        .row-footer {
            display: flex;
            flex: 1;
            min-height: 9mm;
        }
        .cell-prod-date {
            width: 55%;
            border-right: 1.3px solid #000000;
            padding: 0.8mm 1.5mm;
            display: flex;
            align-items: center;
            gap: 4px;
            font-size: 8.5pt;
        }
        .cell-deliv-date {
            width: 45%;
            padding: 0.8mm 1.5mm;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 4px;
            font-size: 8.5pt;
        }
        .date-value {
            font-weight: 700;
            font-size: 9pt;
        }
        .label-counter {
            font-size: 7pt;
            font-weight: 700;
            color: #334155;
            white-space: nowrap;
        }
        .cut-guide {
            width: 150mm;
            display: none;
            align-items: center;
            gap: 8px;
            margin: 6mm 0;
            color: #64748b;
            font-size: 9px;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }
        .cut-guide::before,
        .cut-guide::after {
            content: '';
            flex: 1;
            border-top: 1px dashed #64748b;
        }
        body.paper-a4 .cut-guide {
            display: flex;
        }
        .empty-state {
            width: 150mm;
            background: #ffffff;
            border: 1.5px solid #000000;
            padding: 24px;
            text-align: center;
            font-size: 13px;
        }

        @media print {
            html, body {
                background: #ffffff;
            }
            .no-print {
                display: none !important;
            }
            .preview-stage {
                padding: 0;
                gap: 0;
                display: block;
            }
            body.paper-sticker .sheet-wrapper {
                display: block;
            }
            body.paper-sticker .label-card {
                border: none;
                margin: 0;
                page-break-after: always;
                break-after: page;
            }
            body.paper-sticker .label-card:last-child {
                page-break-after: auto;
                break-after: auto;
            }
            body.paper-sticker .cut-guide {
                display: none !important;
            }
            body.paper-a4 .sheet-wrapper {
                display: flex;
                flex-direction: column;
                align-items: center;
                page-break-after: always;
                break-after: page;
            }
            body.paper-a4 .sheet-wrapper:last-child {
                page-break-after: auto;
                break-after: auto;
            }
            body.paper-a4 .label-card {
                border: 1px dashed #64748b;
                margin: 0 auto;
            }
        }
    </style>
</head>
<body class="{{ $paper === 'a4' ? 'paper-a4' : 'paper-sticker' }}">
    @php
        $fmtQty = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') ?: '0';
        $totalCards = count($labels);
        $chunks = $totalCards > 0 ? array_chunk($labels, 2, true) : [];
    @endphp

    <div class="no-print">
        <div>
            <div class="toolbar-title">LABEL PENGIRIMAN · {{ $delivery->delivery_no }}</div>
            <div class="toolbar-sub">
                {{ $delivery->customer?->customer_name ?? '—' }} · {{ $totalCards }} kartu label
            </div>
        </div>

        <div class="toolbar-controls">
            <div class="control-group">
                <label for="paper-select">Format Kertas</label>
                <select id="paper-select">
                    <option value="sticker" @selected($paper === 'sticker')>Stiker (150 × 100 mm)</option>
                    <option value="a4" @selected($paper === 'a4')>Kertas Biasa A4 (2 label / lembar)</option>
                </select>
            </div>
            <div class="control-group">
                <label for="line-input">Line</label>
                <input id="line-input" type="text" value="{{ $lineOverride }}" placeholder="Mis. R2" maxlength="30">
            </div>
            <div class="control-group">
                <label for="cntr-input">CNTR Code</label>
                <input id="cntr-input" type="text" value="{{ $cntrOverride !== '' ? $cntrOverride : 'LORRY' }}" placeholder="LORRY" maxlength="30">
            </div>
            <div class="control-group">
                <label for="desc-input">Description (opsional)</label>
                <input id="desc-input" class="input-wide" type="text" value="{{ $descriptionOverride }}" placeholder="Otomatis dari part" maxlength="100">
            </div>
            <button type="button" class="btn-print" onclick="window.print()">CETAK LABEL</button>
        </div>
    </div>

    <div class="preview-stage">
        @forelse ($chunks as $pair)
            <div class="sheet-wrapper">
                @foreach ($pair as $index => $label)
                    @php
                        $cardRows = $label['rows'] ?? [];
                        $rowCount = count($cardRows);
                        $blankRows = max(0, 3 - $rowCount);
                        $woDisplay = trim((string) ($label['wo_no'] ?? '')) ?: '—';
                        $qrPayload = (string) ($label['qr_payload'] ?? ($label['wo_no'] ?? ''));
                        $qrSvg = \App\Support\QrSvg::make($qrPayload, 140, 0);
                        $cardDescription = $descriptionOverride !== ''
                            ? $descriptionOverride
                            : (string) ($label['description'] ?? ($label['part_name'] ?? '—'));
                        $cardCntr = $cntrOverride !== '' ? $cntrOverride : (string) ($label['cntr_code'] ?? 'LORRY');
                    @endphp

                    <div class="label-card">
                        <div class="outer-frame">
                            <div class="row-header">
                                <div class="cell-line">
                                    <div class="field-caption">Line</div>
                                    <div class="line-value js-line-value">{{ $lineOverride !== '' ? $lineOverride : '—' }}</div>
                                </div>
                                <div class="cell-description">
                                    <div class="field-caption">Description</div>
                                    <div class="desc-value js-desc-value" data-default="{{ $label['description'] ?? ($label['part_name'] ?? '—') }}">
                                        {{ $cardDescription }}
                                    </div>
                                </div>
                            </div>

                            <div class="row-middle">
                                <div class="left-stack">
                                    <div class="stack-box">
                                        <div class="field-caption">Qty</div>
                                        <div class="stack-value-lg">{{ $fmtQty($label['qty'] ?? 0) }}</div>
                                    </div>
                                    <div class="stack-box">
                                        <div class="field-caption">Supplier</div>
                                        <div class="stack-value-md">{{ $label['supplier'] ?? 'GCI' }}</div>
                                    </div>
                                    <div class="stack-box">
                                        <div class="field-caption">CNTR Code</div>
                                        <div class="stack-value-md js-cntr-value">{{ $cardCntr }}</div>
                                    </div>
                                </div>

                                <div class="right-table-wrap">
                                    <table class="parts-grid">
                                        <colgroup>
                                            <col style="width: 31%;">
                                            <col style="width: 14%;">
                                            <col style="width: 28%;">
                                            <col style="width: 27%;">
                                        </colgroup>
                                        <thead>
                                            <tr>
                                                <th>Part No</th>
                                                <th>Qty</th>
                                                <th>Model . Suffix</th>
                                                <th>W/O</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($cardRows as $rowIdx => $row)
                                                <tr>
                                                    <td class="col-part-no">{{ $row['part_number'] ?: '—' }}</td>
                                                    <td class="col-row-qty">{{ $fmtQty($row['qty'] ?? 0) }}</td>
                                                    <td class="col-model">{{ $row['model'] ?: '—' }}</td>
                                                    @if ($rowIdx === 0)
                                                        <td class="col-wo" rowspan="3">
                                                            @if ($qrSvg !== '')
                                                                <div class="qr-box">{!! $qrSvg !!}</div>
                                                            @endif
                                                            <div class="wo-caption">No. WO</div>
                                                            <div class="wo-numbers">{{ $woDisplay }}</div>
                                                        </td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                            @for ($b = 0; $b < $blankRows; $b++)
                                                <tr>
                                                    <td>&nbsp;</td>
                                                    <td>&nbsp;</td>
                                                    <td>&nbsp;</td>
                                                </tr>
                                            @endfor
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div class="row-lot">
                                <div class="cell-lno">
                                    <div class="field-caption">L/No</div>
                                    <div class="lno-value">{{ $label['l_no'] ?? '—' }}</div>
                                </div>
                                <div class="cell-lot-delivery">
                                    <div class="field-caption">Lot Delivery:</div>
                                    <div class="lot-main">{{ $label['lot_delivery'] ?? '—' }}</div>
                                    <div class="lot-do">{{ $delivery->delivery_no }}</div>
                                </div>
                                <div class="cell-inspection">
                                    <div class="field-caption">Inspection Shift:</div>
                                    <div class="shift-value">{{ $label['inspection_shift'] ?? '—' }}</div>
                                    <div>&nbsp;</div>
                                </div>
                            </div>

                            <div class="row-footer">
                                <div class="cell-prod-date">
                                    <span class="field-caption">Production Date:</span>
                                    <span class="date-value">{{ $label['production_date'] ?? '—' }}</span>
                                </div>
                                <div class="cell-deliv-date">
                                    <div>
                                        <span class="field-caption">Delivery Date:</span>
                                        <span class="date-value">{{ $label['delivery_date'] ?? '—' }}</span>
                                    </div>
                                    <span class="label-counter">LABEL {{ $index + 1 }} / {{ $totalCards }}</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    @if (! $loop->last)
                        <div class="cut-guide">Potong di sini (A4 · 150 × 100 mm)</div>
                    @endif
                @endforeach
            </div>
        @empty
            <div class="empty-state">
                Belum ada item pengiriman untuk dicetak sebagai label.
            </div>
        @endforelse
    </div>

    <script>
        (function () {
            var paperSelect = document.getElementById('paper-select');
            var lineInput = document.getElementById('line-input');
            var cntrInput = document.getElementById('cntr-input');
            var descInput = document.getElementById('desc-input');
            var pageStyle = document.getElementById('page-size-style');

            function syncUrlParam(key, val) {
                if (!window.history || !window.history.replaceState) {
                    return;
                }
                var url = new URL(window.location.href);
                if (val && val.trim() !== '') {
                    url.searchParams.set(key, val.trim());
                } else {
                    url.searchParams.delete(key);
                }
                window.history.replaceState(null, '', url.toString());
            }

            if (paperSelect) {
                paperSelect.addEventListener('change', function () {
                    var mode = paperSelect.value === 'a4' ? 'a4' : 'sticker';
                    document.body.classList.remove('paper-sticker', 'paper-a4');
                    document.body.classList.add('paper-' + mode);
                    if (pageStyle) {
                        pageStyle.textContent = mode === 'a4'
                            ? '@page { size: A4 portrait; margin: 10mm; }'
                            : '@page { size: 150mm 100mm; margin: 0; }';
                    }
                    syncUrlParam('paper', mode === 'a4' ? 'a4' : '');
                });
            }

            if (lineInput) {
                lineInput.addEventListener('input', function () {
                    var value = lineInput.value.trim();
                    document.querySelectorAll('.js-line-value').forEach(function (el) {
                        el.textContent = value !== '' ? value : '—';
                    });
                    syncUrlParam('line', value);
                });
            }

            if (cntrInput) {
                cntrInput.addEventListener('input', function () {
                    var value = cntrInput.value.trim();
                    document.querySelectorAll('.js-cntr-value').forEach(function (el) {
                        el.textContent = value !== '' ? value : 'LORRY';
                    });
                    syncUrlParam('cntr_code', value !== '' && value !== 'LORRY' ? value : '');
                });
            }

            if (descInput) {
                descInput.addEventListener('input', function () {
                    var value = descInput.value.trim();
                    document.querySelectorAll('.js-desc-value').forEach(function (el) {
                        el.textContent = value !== '' ? value : (el.getAttribute('data-default') || '—');
                    });
                    syncUrlParam('description', value);
                });
            }
        })();
    </script>
</body>
</html>
