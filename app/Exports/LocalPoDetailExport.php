<?php

namespace App\Exports;

use App\Models\PurchaseOrder;
use App\Support\PurchaseOrderLimit;
use Illuminate\Support\Enumerable;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class LocalPoDetailExport implements FromCollection, WithColumnWidths, WithHeadings, WithMapping, WithStyles
{
    private PurchaseOrder $purchaseOrder;

    public function __construct(PurchaseOrder $purchaseOrder)
    {
        $this->purchaseOrder = $purchaseOrder;
        $this->purchaseOrder->loadMissing([
            'supplier',
            'items.part.uom',
            'arrivals' => fn ($q) => $q->with('items'),
        ]);
    }

    public function collection(): Enumerable
    {
        return $this->purchaseOrder->items;
    }

    public function headings(): array
    {
        return [
            'PO No', 'PO Date', 'Supplier', 'Currency',
            'Part No', 'Part Name', 'Model', 'Size',
            'Qty', 'Unit', 'Price', 'Total Price', 'Qty Arrived', 'Remaining', 'Notes',
        ];
    }

    public function map($item): array
    {
        $po = $this->purchaseOrder;
        $arrived = PurchaseOrderLimit::arrivedQtyFromArrivals($item, $po->arrivals);
        $qty = (float) ($item->qty ?? 0);
        $price = (float) ($item->price ?? 0);

        return [
            $po->po_no ?? '-',
            optional($po->po_date)->format('Y-m-d') ?? '-',
            $po->supplier?->supplier_name ?? '-',
            $po->currency ?? 'IDR',
            $item->part?->part_number ?? '-',
            $item->part?->part_name ?? '-',
            $item->part?->model ?? '-',
            $item->size ?? '-',
            $qty,
            strtoupper((string) ($item->unit ?? '-')),
            $price,
            $qty * $price,
            $arrived,
            max(0, round($qty - $arrived, 4)),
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
            'A' => 18, 'B' => 12, 'C' => 24, 'D' => 10,
            'E' => 20, 'F' => 24, 'G' => 18, 'H' => 14,
            'I' => 12, 'J' => 10, 'K' => 14, 'L' => 16, 'M' => 14, 'N' => 14, 'O' => 24,
        ];
    }
}
