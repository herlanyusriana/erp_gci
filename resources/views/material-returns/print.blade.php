<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Bon Return Material — {{ $materialReturn->return_no }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; margin: 16px; }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #0f2544; padding-bottom: 8px; margin-bottom: 12px; }
        .title { font-size: 15px; font-weight: bold; color: #0f2544; }
        .subtitle { font-size: 10px; color: #4b5563; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-weight: bold; font-size: 10px; }
        .badge-ok { background: #dcfce7; color: #166534; }
        .badge-ng { background: #fee2e2; color: #991b1b; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; text-align: left; }
        th { background: #f1f5f9; font-size: 9px; text-transform: uppercase; color: #334155; }
        .meta td { border: none; padding: 3px 6px; }
        .signatures { margin-top: 24px; width: 100%; border-collapse: collapse; }
        .signatures td { border: 1px solid #cbd5e1; width: 33.3%; text-align: center; padding: 8px; vertical-align: top; }
        .sig-space { height: 42px; }
    </style>
</head>
<body>
    <table class="meta" style="border-bottom: 2px solid #0f2544; margin-bottom: 10px;">
        <tr>
            <td>
                <div class="title">PT GEUM CHEON INDO — BON RETURN MATERIAL</div>
                <div class="subtitle">Pengembalian Material Sisa / NG dari Lantai Produksi</div>
            </td>
            <td style="text-align: right;">
                <div style="font-size: 13px; font-weight: bold;">{{ $materialReturn->return_no }}</div>
                <div>
                    <span class="badge {{ $materialReturn->condition === 'ng' ? 'badge-ng' : 'badge-ok' }}">
                        {{ strtoupper($materialReturn->condition) }} ({{ strtoupper($materialReturn->return_type) }})
                    </span>
                </div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td style="width: 18%;"><strong>WO No</strong></td>
            <td style="width: 32%;">: {{ $materialReturn->workOrder?->wo_no ?? '-' }}</td>
            <td style="width: 18%;"><strong>Status</strong></td>
            <td style="width: 32%;">: {{ strtoupper(str_replace('_', ' ', $materialReturn->status)) }}</td>
        </tr>
        <tr>
            <td><strong>No Issue Asal</strong></td>
            <td>: {{ $materialReturn->materialIssue?->issue_no ?? '-' }}</td>
            <td><strong>Lokasi Tujuan</strong></td>
            <td>: {{ $materialReturn->destination_location_code ?? '-' }}</td>
        </tr>
        <tr>
            <td><strong>Tanggal Ajuan</strong></td>
            <td>: {{ $materialReturn->requested_at?->format('Y-m-d H:i') ?? '-' }}</td>
            <td><strong>Penggantian WO</strong></td>
            <td>: {{ $materialReturn->replacement_requested ? 'Ya (Terpenuhi: '.$materialReturn->replacement_fulfilled_qty.' / '.$materialReturn->qty.')' : 'Tidak' }}</td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th>Part No</th>
                <th>Part Name</th>
                <th>Model</th>
                <th>Tag Asal</th>
                <th>Tag Hasil</th>
                <th style="text-align: right;">Qty Ajuan</th>
                <th style="text-align: right;">Qty Diterima</th>
                <th>UOM</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><strong>{{ $materialReturn->part?->part_number ?? '-' }}</strong></td>
                <td>{{ $materialReturn->part?->part_name ?? '-' }}</td>
                <td>{{ $materialReturn->part?->model ?? '—' }}</td>
                <td>{{ $materialReturn->source_tag }}</td>
                <td><strong>{{ $materialReturn->result_tag ?? '-' }}</strong></td>
                <td style="text-align: right;">{{ number_format((float) $materialReturn->qty, 2) }}</td>
                <td style="text-align: right;">{{ $materialReturn->received_qty !== null ? number_format((float) $materialReturn->received_qty, 2) : '-' }}</td>
                <td>{{ $materialReturn->uom }}</td>
            </tr>
        </tbody>
    </table>

    @if ($materialReturn->ng_reason || $materialReturn->notes || $materialReturn->iqc_notes)
        <div style="margin-top: 10px; padding: 8px; background: #f8fafc; border: 1px solid #e2e8f0;">
            @if ($materialReturn->ng_reason)
                <div><strong>Alasan NG:</strong> {{ $ngReasons[$materialReturn->ng_reason] ?? $materialReturn->ng_reason }}</div>
            @endif
            @if ($materialReturn->notes)
                <div><strong>Catatan Produksi:</strong> {{ $materialReturn->notes }}</div>
            @endif
            @if ($materialReturn->iqc_notes)
                <div><strong>Catatan IQC:</strong> {{ $materialReturn->iqc_notes }}</div>
            @endif
        </div>
    @endif

    <table class="signatures">
        <tr>
            <td>
                <strong>Diajukan (Produksi)</strong>
                <div class="sig-space"></div>
                <div>{{ $materialReturn->requester?->name ?? '..................' }}</div>
                <div style="font-size: 8px; color: #64748b;">{{ $materialReturn->requested_at?->format('Y-m-d H:i') }}</div>
            </td>
            <td>
                <strong>Verifikasi (IQC)</strong>
                <div class="sig-space"></div>
                <div>{{ $materialReturn->iqcVerifier?->name ?? ($materialReturn->condition === 'ok' ? 'N/A (OK)' : '..................') }}</div>
                <div style="font-size: 8px; color: #64748b;">{{ $materialReturn->iqc_verified_at?->format('Y-m-d H:i') }}</div>
            </td>
            <td>
                <strong>Diterima (Gudang)</strong>
                <div class="sig-space"></div>
                <div>{{ $materialReturn->receiver?->name ?? '..................' }}</div>
                <div style="font-size: 8px; color: #64748b;">{{ $materialReturn->received_at?->format('Y-m-d H:i') }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
