<?php

namespace App\Exports;

use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Support\PurchaseOrderLimit;
use Illuminate\Support\Enumerable;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class LocalPoExport implements FromCollection, WithColumnWidths, WithHeadings, WithMapping, WithStyles
{
    public function collection(): Enumerable
    {
        return PurchaseOrderItem::query()
            ->with([
                'purchaseOrder.supplier',
                'purchaseOrder.arrivals' => fn ($q) => $q->with('items'),
                'part.uom',
            ])
            ->whereHas('purchaseOrder.supplier', fn ($q) => $q->where('source', Supplier::SOURCE_LOCAL))
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereNull('purchase_orders.deleted_at')
            ->orderByDesc('purchase_orders.po_date')
            ->orderBy('purchase_orders.po_no')
            ->select('purchase_order_items.*')
            ->get();
    }

    public function headings(): array
    {
        return [
            'PO No', 'PO Date', 'Supplier', 'Part No', 'Part Name', 'Model', 'Size',
            'Qty Ordered', 'Unit', 'Price', 'Total Price',
            'Qty Arrived', 'Remaining', 'Currency',
        ];
    }

    public function map($item): array
    {
        $po = $item->purchaseOrder;
        $arrived = $po ? PurchaseOrderLimit::arrivedQtyFromArrivals($item, $po->arrivals) : 0.0;
        $qty = (float) ($item->qty ?? 0);
        $price = (float) ($item->price ?? 0);

        return [
            $po?->po_no ?? '',
            optional($po?->po_date)->format('Y-m-d') ?? '',
            $po?->supplier?->supplier_name ?? '',
            $item->part?->part_number ?? '',
            $item->part?->part_name ?? '',
            $item->part?->model ?? '',
            $item->size ?? '',
            $qty,
            $item->unit ?? '',
            $price,
            $qty * $price,
            $arrived,
            max(0, round($qty - $arrived, 4)),
            $po?->currency ?? 'IDR',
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
            'A' => 22, 'B' => 14, 'C' => 24, 'D' => 20, 'E' => 28, 'F' => 18, 'G' => 14,
            'H' => 14, 'I' => 10, 'J' => 14, 'K' => 16, 'L' => 14, 'M' => 14, 'N' => 10,
        ];
    }
}
