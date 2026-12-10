<?php

namespace App\Exports;

use App\Models\MaterialReturn;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class MaterialReturnExport implements FromCollection, WithHeadings, WithMapping
{
    public function __construct(
        private string $status = '',
        private string $condition = '',
        private string $search = '',
    ) {}

    public function collection(): Collection
    {
        return MaterialReturn::query()
            ->with([
                'workOrder:id,wo_no',
                'part:id,part_number,part_name,model',
                'requester:id,name',
                'iqcVerifier:id,name',
                'receiver:id,name',
            ])
            ->when($this->status !== '' && in_array($this->status, MaterialReturn::STATUSES, true), fn ($q) => $q->where('status', $this->status))
            ->when($this->condition !== '' && in_array($this->condition, ['ok', 'ng'], true), fn ($q) => $q->where('condition', $this->condition))
            ->when($this->search !== '', function ($q) {
                $s = $this->search;
                $q->where(function ($sub) use ($s) {
                    $sub->where('return_no', 'ilike', "%{$s}%")
                        ->orWhere('source_tag', 'ilike', "%{$s}%")
                        ->orWhere('result_tag', 'ilike', "%{$s}%")
                        ->orWhereHas('workOrder', fn ($wo) => $wo->where('wo_no', 'ilike', "%{$s}%"))
                        ->orWhereHas('part', fn ($p) => $p
                            ->where('part_number', 'ilike', "%{$s}%")
                            ->orWhere('part_name', 'ilike', "%{$s}%")
                            ->orWhere('model', 'ilike', "%{$s}%"));
                });
            })
            ->orderByDesc('id')
            ->get();
    }

    public function headings(): array
    {
        return [
            'Return No',
            'WO No',
            'Part No',
            'Part Name',
            'Model',
            'Tag Asal',
            'Tag Hasil',
            'Tipe',
            'Kondisi Awal',
            'Kondisi Akhir',
            'Qty Ajuan',
            'Qty Diterima',
            'UOM',
            'Status',
            'Alasan NG',
            'Replacement WO',
            'Lokasi Tujuan',
            'Diajukan Oleh',
            'Waktu Ajuan',
            'Verifikasi IQC',
            'Diterima Gudang',
        ];
    }

    /**
     * @param  MaterialReturn  $row
     */
    public function map($row): array
    {
        return [
            $row->return_no,
            $row->workOrder?->wo_no ?? '-',
            $row->part?->part_number ?? '-',
            $row->part?->part_name ?? '-',
            $row->part?->model ?? '-',
            $row->source_tag,
            $row->result_tag ?? '-',
            strtoupper($row->return_type),
            strtoupper($row->condition),
            $row->final_condition ? strtoupper($row->final_condition) : '-',
            (float) $row->qty,
            $row->received_qty !== null ? (float) $row->received_qty : '',
            $row->uom,
            $row->status,
            $row->ng_reason ? (MaterialReturn::NG_REASONS[$row->ng_reason] ?? $row->ng_reason) : '-',
            $row->replacement_requested ? 'Ya ('.(float) $row->replacement_fulfilled_qty.'/'.(float) $row->qty.')' : 'Tidak',
            $row->destination_location_code ?? '-',
            $row->requester?->name ?? '-',
            $row->requested_at?->format('Y-m-d H:i') ?? '-',
            $row->iqcVerifier?->name ?? '-',
            $row->receiver?->name ?? '-',
        ];
    }
}
