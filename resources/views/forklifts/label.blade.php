<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>QR Forklift - {{ $forklift->code }}</title>
    <style>
        @page {
            size: 80mm 60mm;
            margin: 3mm;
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
        }
        .toolbar {
            padding: 10px 16px;
            background: #ffffff;
            border-bottom: 1px solid #d1d5db;
            display: flex;
            gap: 8px;
            align-items: center;
        }
        .btn {
            padding: 8px 14px;
            border-radius: 6px;
            border: 1px solid #d1d5db;
            background: #24106C;
            color: #ffffff;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        .sheet {
            width: 74mm;
            min-height: 54mm;
            margin: 16px auto;
            padding: 3.5mm;
            background: #ffffff;
            border: 1.5px solid #111827;
            border-radius: 4px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 2mm;
            border-bottom: 1.5px solid #111827;
            padding-bottom: 2mm;
            margin-bottom: 2mm;
        }
        .brand-wrap {
            display: flex;
            align-items: center;
            gap: 1.8mm;
            min-width: 0;
        }
        .brand-logo {
            height: 5.5mm;
            width: auto;
            object-fit: contain;
            display: block;
            flex-shrink: 0;
        }
        .brand {
            font-size: 9.5px;
            font-weight: 700;
            letter-spacing: 0.03em;
            color: #24106C;
            text-transform: uppercase;
            white-space: nowrap;
        }
        .unit-badge {
            font-size: 10px;
            font-weight: 700;
            padding: 1px 6px;
            border: 1px solid #111827;
            border-radius: 3px;
            text-transform: uppercase;
        }
        .main {
            display: flex;
            gap: 3.5mm;
            align-items: center;
        }
        .qr-box {
            width: 34mm;
            height: 34mm;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .qr-box svg {
            width: 34mm;
            height: 34mm;
        }
        .meta {
            flex: 1;
            min-width: 0;
        }
        .code {
            font-size: 20px;
            font-weight: 800;
            line-height: 1.1;
            margin-bottom: 2px;
            word-break: break-word;
        }
        .name {
            font-size: 11px;
            font-weight: 600;
            margin-bottom: 6px;
            color: #374151;
        }
        .spec-row {
            font-size: 10.5px;
            line-height: 1.4;
        }
        .spec-label {
            color: #6b7280;
        }
        .spec-value {
            font-weight: 700;
            color: #111827;
        }
        .footer {
            margin-top: 2mm;
            padding-top: 1.5mm;
            border-top: 1px dashed #9ca3af;
            font-size: 8.5px;
            color: #4b5563;
            text-align: center;
        }
        @media print {
            body {
                background: #ffffff;
            }
            .toolbar {
                display: none;
            }
            .sheet {
                margin: 0;
                border: 1.5px solid #111827;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button class="btn" type="button" onclick="window.print()">Print Sticker QR (80x60mm)</button>
    </div>

    <div class="sheet">
        <div class="header">
            <div class="brand-wrap">
                <img class="brand-logo" src="{{ asset('images/logo-mark.png') }}" alt="GCI">
                <span class="brand">Geum Cheon Indo · Forklift</span>
            </div>
            <span class="unit-badge">{{ strtoupper($forklift->power_type) }}</span>
        </div>

        <div class="main">
            <div class="qr-box">
                {!! $qrSvg !!}
            </div>

            <div class="meta">
                <div class="code">{{ $forklift->code }}</div>
                <div class="name">{{ $forklift->name }}</div>
                <div class="spec-row">
                    <span class="spec-label">Capacity:</span>
                    <span class="spec-value">{{ number_format((float) $forklift->capacity_ton, 2) }} Ton</span>
                </div>
                <div class="spec-row">
                    <span class="spec-label">Power:</span>
                    <span class="spec-value">{{ strtoupper($forklift->power_type) }}</span>
                </div>
                @if ($forklift->serial_number)
                    <div class="spec-row">
                        <span class="spec-label">S/N:</span>
                        <span class="spec-value">{{ $forklift->serial_number }}</span>
                    </div>
                @endif
            </div>
        </div>

        <div class="footer">
            Scan via GCI Forklift APK sebelum &amp; sesudah beroperasi
        </div>
    </div>
</body>
</html>
