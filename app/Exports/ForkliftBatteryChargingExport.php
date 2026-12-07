<?php

namespace App\Exports;

use App\Models\ForkliftBatteryCharging;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ForkliftBatteryChargingExport implements FromCollection, WithColumnWidths, WithHeadings, WithMapping, WithStyles
{
    public function __construct(
        private readonly Builder $query,
        private readonly string $timezone = 'Asia/Jakarta',
    ) {}

    public function collection(): Collection
    {
        return $this->query->get();
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            'No. Dokumen',
            'No. Charging',
            'Tanggal',
            'Shift',
            'Unit / No. Forklift',
            'Nama Unit',
            'Area Charging',
            'Jam Mulai',
            'Jam Selesai',
            'Durasi (Menit)',
            'Kapasitas Awal (%)',
            'Baterai Akhir (%)',
            'Status Akhir',
            'Kondisi Soket & Kabel',
            'Level Air Aki',
            'Kebersihan Area & Ventilasi',
            'Status Sesi',
            'SHE Warning',
            'PIC Mulai',
            'PIC Selesai',
            'No. Tiket Maintenance',
            'Catatan / Alasan',
        ];
    }

    /**
     * @param  ForkliftBatteryCharging  $row
     * @return list<mixed>
     */
    public function map($row): array
    {
        $picStart = $row->startedByUser?->name ?? $row->startedByOperator?->user?->name ?? '';
        $picEnd = $row->finishedByUser?->name ?? $row->finishedByOperator?->user?->name ?? '';
        $remarks = collect([$row->notes, $row->end_notes, $row->close_reason])
            ->filter(fn ($v): bool => is_string($v) && trim($v) !== '')
            ->implode(' | ');

        return [
            'FM-SHE-FL-01',
            $row->charging_no,
            $row->work_date?->toDateString() ?? '',
            $row->shift,
            $row->forklift?->code ?? '',
            $row->forklift?->name ?? '',
            $row->charging_area,
            $row->started_at?->copy()->setTimezone($this->timezone)->format('H:i') ?? '',
            $row->ended_at?->copy()->setTimezone($this->timezone)->format('H:i') ?? '',
            $row->duration_minutes ?? '',
            $row->initial_battery_pct,
            $row->final_battery_pct ?? '',
            $row->final_status ? strtoupper($row->final_status) : '',
            strtoupper($row->socket_cable_status),
            strtoupper($row->battery_water_status),
            strtoupper($row->area_cleanliness_status),
            strtoupper($row->status),
            $row->has_she_warning ? 'WARNING' : 'NORMAL',
            $picStart,
            $picEnd,
            $row->maintenanceLog?->ticket_no ?? '',
            $remarks,
        ];
    }

    /** @return array<string, int> */
    public function columnWidths(): array
    {
        return [
            'A' => 15,
            'B' => 16,
            'C' => 12,
            'D' => 8,
            'E' => 16,
            'F' => 22,
            'G' => 22,
            'H' => 12,
            'I' => 12,
            'J' => 14,
            'K' => 16,
            'L' => 15,
            'M' => 14,
            'N' => 20,
            'O' => 16,
            'P' => 24,
            'Q' => 18,
            'R' => 14,
            'S' => 20,
            'T' => 20,
            'U' => 18,
            'V' => 34,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
