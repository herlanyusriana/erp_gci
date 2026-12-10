<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Label {{ $tag }}</title>
    <style>
        @page { margin: 4mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #111827; margin: 0; }
        .card { border: 1.5px solid {{ $isNg ? '#b91c1c' : '#0f2544' }}; padding: 5px; }
        .banner { background: {{ $isNg ? '#b91c1c' : '#0f2544' }}; color: #ffffff; padding: 3px 6px; font-weight: bold; font-size: 9px; display: table; width: 100%; box-sizing: border-box; }
        .banner-left { display: table-cell; vertical-align: middle; }
        .banner-right { display: table-cell; text-align: right; vertical-align: middle; }
        .body-table { width: 100%; border-collapse: collapse; margin-top: 5px; }
        .body-table td { vertical-align: top; }
        .qr-cell { width: 36%; text-align: center; padding-right: 5px; }
        .qr-cell img { width: 88px; height: 88px; }
        .info-cell { width: 64%; }
        .tag-no { font-size: 11px; font-weight: bold; color: {{ $isNg ? '#b91c1c' : '#0f2544' }}; margin-bottom: 3px; }
        .row { margin-bottom: 2px; }
        .label { color: #64748b; font-size: 7.5px; }
        .qty-box { margin-top: 4px; padding: 3px 6px; background: {{ $isNg ? '#fef2f2' : '#f1f5f9' }}; border: 1px solid {{ $isNg ? '#fecaca' : '#cbd5e1' }}; font-size: 11px; font-weight: bold; }
    </style>
</head>
<body>
    <div class="card">
        <div class="banner">
            <span class="banner-left">
                @if ($logoDataUri !== '')
                    <img src="{{ $logoDataUri }}" style="height: 13px; vertical-align: middle; margin-right: 4px; background: #fff; padding: 1px; border-radius: 2px;">
                @endif
                {{ $isNg ? 'KARANTINA STOCK NG' : 'RETURN MATERIAL SISA (OK)' }}
            </span>
            <span class="banner-right">{{ $returnNo }}</span>
        </div>

        <table class="body-table">
            <tr>
                <td class="qr-cell">
                    @if ($qrDataUri !== '')
                        <img src="{{ $qrDataUri }}" alt="QR">
                    @endif
                    <div style="font-size: 7px; color: #475569; margin-top: 2px;">Lok: <strong>{{ $location }}</strong></div>
                </td>
                <td class="info-cell">
                    <div class="tag-no">{{ $tag }}</div>
                    <div class="row"><span class="label">Part:</span> <strong>{{ $partNumber }}</strong></div>
                    <div class="row">{{ $partName }}</div>
                    <div class="row"><span class="label">Model:</span> <strong>{{ $model }}</strong></div>
                    <div class="row"><span class="label">WO:</span> {{ $woNo }} | <span class="label">Inv:</span> {{ $invoice }}</div>
                    @if ($isNg && $ngReason)
                        <div class="row" style="color: #b91c1c;"><strong>NG: {{ $ngReason }}</strong></div>
                    @endif
                    <div class="qty-box">
                        QTY: {{ number_format($qty, 2) }} {{ $uom }}
                    </div>
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
