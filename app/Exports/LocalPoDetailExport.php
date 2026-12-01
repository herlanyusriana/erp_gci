<?php

namespace App\Exports;

use App\Models\IncomingArrival;
use Illuminate\Support\Enumerable;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class LocalPoDetailExport implements FromCollection, WithColumnWidths, WithHeadings, WithMapping, WithStyles
{
    private IncomingArrival $arrival;

    public function __construct(IncomingArrival $arrival)
    {
        $this->arrival = $arrival;
        $this->arrival->loadMissing(['supplier', 'items.part', 'items.receives']);
    }

    public function collection(): Enumerable
    {
        return $this->arrival->items;
    }

    public function headings(): array
    {
        return [
            'PO No', 'Arrival No', 'PO Date', 'Supplier', 'Currency',
            'Part No', 'Part Name', 'Model', 'Size',
            'Qty', 'Unit', 'Price', 'Total Price', 'Qty Received', 'Remaining', 'Notes',
        ];
    }

    public function map($item): array
    {
        $arrival = $this->arrival;
        $received = (float) $item->receives->sum('qty');

        return [
            $arrival->po_no ?? '-',
            $arrival->arrival_no,
            optional($arrival->invoice_date)->format('Y-m-d') ?? '-',
            $arrival->supplier?->supplier_name ?? '-',
            $arrival->currency ?? 'IDR',
            $item->part?->part_number ?? '-',
            $item->part?->part_name ?? '-',
            $item->part?->model ?? '-',
            $item->size ?? '-',
            (float) ($item->qty_goods ?? 0),
            strtoupper((string) ($item->unit_goods ?? '-')),
            (float) ($item->price ?? 0),
            (float) ($item->total_price ?? 0),
            $received,
            max(0, (float) ($item->qty_goods ?? 0) - $received),
            $item->notes ?? '-',
        ];
    }

    public function styles(Worksheet $sheet): ?array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 18, 'B' => 16, 'C' => 12, 'D' => 24, 'E' => 10,
            'F' => 20, 'G' => 24, 'H' => 18, 'I' => 14,
            'J' => 12, 'K' => 10, 'L' => 14, 'M' => 16, 'N' => 14, 'O' => 14, 'P' => 24,
        ];
    }
}
