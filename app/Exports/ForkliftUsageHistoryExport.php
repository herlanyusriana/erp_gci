<?php

namespace App\Exports;

use App\Models\ForkliftUsageLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ForkliftUsageHistoryExport implements FromCollection, WithColumnWidths, WithHeadings, WithMapping, WithStyles
{
    public function __construct(
        private readonly Builder $query,
    ) {}

    public function collection(): Collection
    {
        return $this->query->get();
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            'Usage No',
            'Work Date',
            'Shift',
            'Forklift Code',
            'Forklift Name',
            'Power Type',
            'Capacity (Ton)',
            'Operator',
            'SIO No',
            'Activity',
            'Status',
            'P2H Result',
            'Checked In At',
            'Checked Out At',
            'Duration (Min)',
            'HM Start',
            'HM End',
            'HM Delta',
            'HM Unverified',
            'Energy Start',
            'Energy End',
            'Closed By',
            'Close Reason',
        ];
    }

    /**
     * @param  ForkliftUsageLog  $row
     * @return list<mixed>
     */
    public function map($row): array
    {
        $isElectric = $row->forklift?->power_type === 'electric';
        $energyStart = $isElectric
            ? ($row->battery_pct_start !== null ? $row->battery_pct_start.'%' : '')
            : ($row->fuel_level_start ?? '');
        $energyEnd = $isElectric
            ? ($row->battery_pct_end !== null ? $row->battery_pct_end.'%' : '')
            : ($row->fuel_level_end ?? '');

        return [
            $row->usage_no,
            $row->work_date?->toDateString() ?? '',
            $row->shift,
            $row->forklift?->code ?? '',
            $row->forklift?->name ?? '',
            strtoupper((string) ($row->forklift?->power_type ?? '')),
            $row->forklift?->capacity_ton ?? '',
            $row->operator?->user?->name ?? '',
            $row->operator?->sio_number ?? '',
            $row->activity_type,
            $row->status,
            $row->inspection?->overall_result ?? '',
            $row->checked_in_at?->toDateTimeString() ?? '',
            $row->checked_out_at?->toDateTimeString() ?? '',
            $row->duration_minutes ?? '',
            $row->hour_meter_start,
            $row->hour_meter_end ?? '',
            $row->hm_delta ?? '',
            $row->hm_unverified ? 'YES' : 'NO',
            $energyStart,
            $energyEnd,
            $row->closedBy?->name ?? '',
            $row->close_reason ?? '',
        ];
    }

    /** @return array<string, int> */
    public function columnWidths(): array
    {
        return [
            'A' => 16,
            'B' => 12,
            'C' => 8,
            'D' => 14,
            'E' => 24,
            'F' => 12,
            'G' => 14,
            'H' => 22,
            'I' => 20,
            'J' => 22,
            'K' => 18,
            'L' => 20,
            'M' => 20,
            'N' => 20,
            'O' => 14,
            'P' => 12,
            'Q' => 12,
            'R' => 12,
            'S' => 14,
            'T' => 14,
            'U' => 14,
            'V' => 20,
            'W' => 30,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
