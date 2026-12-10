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
            'Capacity (Ton)',
            'Operator',
            'Status',
            'Checked In At',
            'Checked Out At',
            'Usage Duration',
            'Battery Start (%)',
            'Battery End (%)',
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
        $durationLabel = '';
        if ($row->checked_in_at !== null && $row->checked_out_at !== null) {
            $totalSeconds = (int) max(0, $row->checked_in_at->diffInSeconds($row->checked_out_at));
            $hours = intdiv($totalSeconds, 3600);
            $minutes = intdiv($totalSeconds % 3600, 60);
            $seconds = $totalSeconds % 60;
            $parts = [];
            if ($hours > 0) {
                $parts[] = $hours.' jam';
            }
            if ($minutes > 0 || $hours > 0) {
                $parts[] = $minutes.' mnt';
            }
            $parts[] = $seconds.' dtk';
            $durationLabel = implode(' ', $parts);
        } elseif ($row->duration_minutes !== null) {
            $durationLabel = $row->duration_minutes.' mnt';
        }

        return [
            $row->usage_no,
            $row->work_date?->toDateString() ?? '',
            $row->shift,
            $row->forklift?->code ?? '',
            $row->forklift?->name ?? '',
            $row->forklift?->capacity_ton ?? '',
            $row->operator?->user?->name ?? '',
            $row->status,
            $row->checked_in_at?->toDateTimeString() ?? '',
            $row->checked_out_at?->toDateTimeString() ?? '',
            $durationLabel,
            $row->battery_pct_start !== null ? $row->battery_pct_start.'%' : '',
            $row->battery_pct_end !== null ? $row->battery_pct_end.'%' : '',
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
            'F' => 14,
            'G' => 22,
            'H' => 18,
            'I' => 20,
            'J' => 20,
            'K' => 18,
            'L' => 16,
            'M' => 16,
            'N' => 20,
            'O' => 30,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
