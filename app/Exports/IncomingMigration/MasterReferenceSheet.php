<?php

namespace App\Exports\IncomingMigration;

use App\Models\Location;
use App\Models\PartSubstitute;
use App\Models\Supplier;
use App\Models\TruckingCompany;
use App\Models\Uom;
use App\Support\UomCatalog;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class MasterReferenceSheet implements FromArray, WithColumnWidths, WithEvents, WithTitle
{
    /** @var list<int> */
    private array $sectionRows = [];

    /** @var list<int> */
    private array $headerRows = [];

    public function title(): string
    {
        return '4_Referensi_Master';
    }

    /** @return list<list<mixed>> */
    public function array(): array
    {
        $rows = [];
        $currentRow = 1;

        $pushRow = static function (array $row) use (&$rows, &$currentRow): int {
            $rows[] = $row;

            return $currentRow++;
        };

        $this->sectionRows[] = $pushRow(['PANDUAN SINGKAT MIGRASI AWAL (PO → ARRIVAL → RECEIVE)']);
        $this->headerRows[] = $pushRow(['Langkah', 'Sheet', 'Penjelasan & Aturan Penting']);
        $pushRow(['1', '1_PO', 'Wajib diisi. Minimal isi po_no, supplier_code, part_number, qty. PO yang sudah ada di sistem akan ditolak (tidak menimpa data aktif).']);
        $pushRow(['2', '2_Arrival', 'Opsional (kosongkan sheet bila baru migrasi PO). Hubungkan ke PO lewat po_no, dan beri arrival_ref unik (mis. ARV-01) per pengiriman.']);
        $pushRow(['3', '3_Receive', 'Opsional (kosongkan sheet bila stok belum diterima). Hubungkan ke item kedatangan lewat arrival_ref + part_number. Baris dengan qc_status=pass otomatis lolos IQC arrival item terkait dan menambah stok FIFO.']);
        $pushRow(['4', 'Aturan Part', 'Semua part pada PO wajib aktif, bukan FG, dan sudah terdaftar sebagai substitute aktif untuk supplier terpilih (tabel Bagian 1 di bawah).']);
        $pushRow(['5', 'Multi Tag', '1 item pada 2_Arrival (mis. 2 COIL / 3000 KGM) boleh dipecah ke beberapa baris tag berbeda di 3_Receive sepanjang total qty <= qty_goods.']);
        $pushRow(['6', 'Tanggal FIFO', 'Isi received_at di 3_Receive dengan tanggal masuk fisik lama agar urutan FIFO stok tetap akurat setelah migrasi.']);
        $pushRow([]);

        $this->sectionRows[] = $pushRow(['BAGIAN 1: SUPPLIER AKTIF × PART TERDAFTAR (PART SUBSTITUTES NON-FG)']);
        $this->headerRows[] = $pushRow([
            'Supplier Code',
            'Supplier Name',
            'Source',
            'Default Currency',
            'Part No',
            'Part Name',
            'Model',
            'Part Type',
            'Master UOM',
            'Material Group',
            'Size (Substitute)',
        ]);

        $mappings = PartSubstitute::query()
            ->with([
                'supplier:id,supplier_code,supplier_name,source,is_active',
                'substitutePart' => static fn ($q) => $q->select('id', 'part_number', 'part_name', 'model', 'part_type_id', 'uom_id', 'is_active')
                    ->with(['partType:id,code', 'uom:id,code']),
            ])
            ->where('is_active', true)
            ->whereHas('supplier', static fn ($q) => $q->where('is_active', true))
            ->whereHas('substitutePart', static function ($q): void {
                $q->where('is_active', true)
                    ->whereHas('partType', static fn ($pt) => $pt->whereRaw('LOWER(code) != ?', ['fg']));
            })
            ->get()
            ->unique(static fn (PartSubstitute $row): string => $row->supplier_id.'|'.$row->substitute_part_id.'|'.($row->size ?? '').'|'.($row->material_group ?? ''))
            ->sortBy(static fn (PartSubstitute $row): string => ($row->supplier?->supplier_code ?? '').'|'.($row->substitutePart?->part_number ?? ''));

        foreach ($mappings as $mapping) {
            $supplier = $mapping->supplier;
            $part = $mapping->substitutePart;
            if (! $supplier || ! $part) {
                continue;
            }

            $pushRow([
                $supplier->supplier_code,
                $supplier->supplier_name,
                $supplier->source,
                $supplier->source === Supplier::SOURCE_IMPORT ? 'USD' : 'IDR',
                $part->part_number,
                $part->part_name,
                $part->model ?: '—',
                $part->partType?->code ?? '',
                $part->uom?->code ?? '',
                $mapping->material_group ?: '',
                $mapping->size ?: '',
            ]);
        }

        if ($mappings->isEmpty()) {
            $pushRow(['(Belum ada mapping supplier × substitute aktif)', '', '', '', '', '', '', '', '', '', '']);
        }

        $pushRow([]);
        $this->sectionRows[] = $pushRow(['BAGIAN 2: LOKASI PENYIMPANAN AKTIF (LOCATIONS)']);
        $this->headerRows[] = $pushRow(['Location Code', 'Location Name', 'Type']);

        $locations = Location::query()
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN type = 'storage' THEN 0 WHEN type = 'machine' THEN 1 ELSE 2 END")
            ->orderBy('code')
            ->get(['code', 'name', 'type']);

        foreach ($locations as $loc) {
            $pushRow([$loc->code, $loc->name, $loc->type]);
        }

        $pushRow([]);
        $this->sectionRows[] = $pushRow(['BAGIAN 3: TRUCKING COMPANY AKTIF']);
        $this->headerRows[] = $pushRow(['Trucking Code', 'Company Name']);

        $truckings = TruckingCompany::query()
            ->where('is_active', true)
            ->orderBy('company_code')
            ->get(['company_code', 'company_name']);

        foreach ($truckings as $truck) {
            $pushRow([$truck->company_code, $truck->company_name]);
        }
        if ($truckings->isEmpty()) {
            $pushRow(['(Belum ada trucking company aktif)', '']);
        }

        $pushRow([]);
        $this->sectionRows[] = $pushRow(['BAGIAN 4: MASTER UOM & SATUAN PACKING']);
        $this->headerRows[] = $pushRow(['UOM Code', 'Description', 'Dipakai Sebagai Weight Basis?']);

        $uoms = Uom::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['code', 'name']);

        foreach ($uoms as $uom) {
            $pushRow([
                $uom->code,
                $uom->name,
                UomCatalog::isWeight($uom->code) ? 'YES' : 'NO',
            ]);
        }

        $pushRow([]);
        $this->headerRows[] = $pushRow(['Packing Unit Valid (unit_bundle / bundle_unit)']);
        foreach (UomCatalog::PACKING_UNITS as $packingUnit) {
            $pushRow([$packingUnit]);
        }

        return $rows;
    }

    /** @return array<string, int> */
    public function columnWidths(): array
    {
        return [
            'A' => 20,
            'B' => 30,
            'C' => 14,
            'D' => 18,
            'E' => 22,
            'F' => 30,
            'G' => 18,
            'H' => 14,
            'I' => 14,
            'J' => 24,
            'K' => 22,
        ];
    }

    /** @return array<class-string, callable> */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();

                foreach ($this->sectionRows as $rowIdx) {
                    $sheet->getStyle("A{$rowIdx}:K{$rowIdx}")->applyFromArray([
                        'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '1E3A5F']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
                    ]);
                }

                foreach ($this->headerRows as $rowIdx) {
                    $sheet->getStyle("A{$rowIdx}:K{$rowIdx}")->applyFromArray([
                        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '334155']],
                        'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                        'borders' => [
                            'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
                        ],
                    ]);
                }
            },
        ];
    }
}
