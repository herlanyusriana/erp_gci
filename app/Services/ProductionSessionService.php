<?php

namespace App\Services;

use App\Models\ConfigMaster;
use App\Models\Machine;
use App\Models\MachineDowntime;
use App\Models\ProductionPlanItem;
use App\Models\ProductionResult;
use App\Models\WorkOrderItem;
use App\Support\MachineRouting;
use App\Support\ProductionPeriods;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Konteks satu sesi produksi di sebuah mesin: shift yang sedang berjalan,
 * periode yang sudah boleh dilaporkan, dan part hasil yang dikerjakan.
 *
 * Shift diturunkan dari jam pabrik (bukan jam perangkat), karena operator bisa
 * membawa HP dengan zona waktu berbeda.
 */
final class ProductionSessionService
{
    public function plantNow(): Carbon
    {
        $zone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta');

        return now()->setTimezone($zone);
    }

    public function currentShift(Carbon $nowLocal): string
    {
        return ProductionPeriods::currentShift($nowLocal, $nowLocal->timezoneName);
    }

    /**
     * @return array{machine: array<string, mixed>, shift: string, shifts: list<string>, periods: list<array<string, mixed>>, parts: list<array<string, mixed>>, downtimes: list<array<string, mixed>>}
     */
    public function context(Machine $machine, ?string $shift = null): array
    {
        $zone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta');
        $nowLocal = $this->plantNow();

        // Operator boleh memilih shift (mis. mengisi laporan susulan shift
        // sebelumnya); tanpa pilihan, pakai shift yang sedang berjalan.
        $shift = $shift !== null && array_key_exists($shift, ProductionPeriods::SHIFTS)
            ? $shift
            : $this->currentShift($nowLocal);

        $partsQuery = WorkOrderItem::query()
            ->where('machine_id', $machine->id)
            ->whereNotNull('parent_part_id')
            ->with([
                'parentPart:id,part_number,part_name,model',
                'process:id,process_name',
                'workOrder:id,wo_no,status,qty',
            ])
            ->whereHas('workOrder', fn ($q) => $q->whereIn('status', ['in_progress']))
            ->get();

        // Khusus untuk TPL DONGSHIN dan TPL KUKIL: lini tandem continuous
        // menghasilkan output langsung pada WIP paling akhir. Step perantara
        // (WIP1, WIP2, dst.) tidak dilaporkan terpisah, sehingga disembunyikan
        // dari dropdown part operator.
        if (MachineRouting::isTplPressLine($machine)) {
            $partsQuery = $partsQuery->groupBy('work_order_id')->flatMap(function ($woItems) {
                $childIdsOnMachine = $woItems->pluck('child_part_id')->filter()->unique()->all();

                return $woItems->reject(fn ($item) => in_array($item->parent_part_id, $childIdsOnMachine, true));
            });
        }

        $plannedReassigned = ProductionPlanItem::query()
            ->where('machine_id', $machine->id)
            ->where('target_d', '>', 0)
            ->whereNotNull('work_order_id')
            ->whereNotNull('wip_part_id')
            ->whereHas('workOrder')
            ->get(['work_order_id', 'wip_part_id']);

        if ($plannedReassigned->isNotEmpty()) {
            $plannedPairSet = [];
            $plannedWoIds = [];
            $plannedWipIds = [];
            foreach ($plannedReassigned as $pi) {
                $wId = (int) $pi->work_order_id;
                $wipId = (int) $pi->wip_part_id;
                $plannedPairSet[$wId.'#'.$wipId] = true;
                $plannedWoIds[$wId] = true;
                $plannedWipIds[$wipId] = true;
            }

            $reassignedItems = WorkOrderItem::query()
                ->whereIn('work_order_id', array_keys($plannedWoIds))
                ->whereIn('parent_part_id', array_keys($plannedWipIds))
                ->with([
                    'parentPart:id,part_number,part_name,model',
                    'process:id,process_name',
                    'workOrder:id,wo_no,status,qty',
                ])
                ->whereHas('workOrder', fn ($q) => $q->whereIn('status', ['in_progress']))
                ->get()
                ->filter(fn (WorkOrderItem $item): bool => isset($plannedPairSet[$item->work_order_id.'#'.$item->parent_part_id]));

            if ($reassignedItems->isNotEmpty()) {
                $partsQuery = $partsQuery->concat($reassignedItems);
            }
        }

        // Sisa rencana per part pada WO-nya: target = qty WO, produced = total
        // good yang sudah dilaporkan. APK memakai ini hanya untuk memperingatkan;
        // server tetap penentu akhir.
        $producedByStep = $partsQuery->isNotEmpty()
            ? ProductionResult::query()
                ->whereIn('work_order_id', $partsQuery->pluck('work_order_id')->unique()->all())
                ->whereIn('parent_part_id', $partsQuery->pluck('parent_part_id')->unique()->all())
                ->selectRaw('work_order_id, parent_part_id, SUM(qty_good) AS produced, SUM(qty_reject) AS rejected')
                ->groupBy('work_order_id', 'parent_part_id')
                ->get()
                ->keyBy(fn (ProductionResult $row): string => $row->work_order_id.'#'.$row->parent_part_id)
            : collect();

        $parts = $partsQuery
            ->unique(fn (WorkOrderItem $item): string => $item->work_order_id.'#'.$item->parent_part_id)
            ->map(function (WorkOrderItem $item) use ($producedByStep): array {
                $target = (float) ($item->workOrder->qty ?? 0);
                $stepStats = $producedByStep[$item->work_order_id.'#'.$item->parent_part_id] ?? null;
                $produced = (float) ($stepStats->produced ?? 0);
                $rejected = (float) ($stepStats->rejected ?? 0);

                return [
                    'part_id' => (int) $item->parent_part_id,
                    'part_number' => $item->parentPart?->part_number,
                    'part_name' => $item->parentPart?->part_name,
                    'model' => $item->parentPart?->model,
                    'process' => $item->process?->process_name,
                    'uom' => $item->parent_uom,
                    'work_order_id' => (int) $item->work_order_id,
                    'wo_no' => $item->workOrder?->wo_no,
                    'target_qty' => $target,
                    'produced_qty' => $produced,
                    'reject_qty' => $rejected,
                    'remaining_qty' => max(0.0, $target - $produced),
                ];
            })
            ->values()
            ->all();

        $sessionCarbon = ProductionPeriods::sessionDate($shift, now(), $zone) ?? $nowLocal->copy()->startOfDay();
        $sessionDate = $sessionCarbon->toDateString();
        $schedule = ProductionPeriods::scheduleFor($shift, $sessionCarbon);
        $crossesMidnight = ProductionPeriods::crossesMidnight($shift, $sessionCarbon);
        $nextDate = $sessionCarbon->copy()->addDay()->toDateString();
        $candidateDates = $crossesMidnight ? [$sessionDate, $nextDate] : [$sessionDate];
        $shiftStart = $schedule['start'] ?? '00:00';

        $periodResultRows = ProductionResult::query()
            ->where('machine_id', $machine->id)
            ->where('shift', $shift)
            ->whereNotNull('period_start')
            ->whereIn(DB::raw('DATE(result_date)'), $candidateDates)
            ->get(['work_order_id', 'parent_part_id', 'period_start', 'result_date', 'qty_good', 'qty_reject']);

        $periods = array_map(function (array $period) use ($periodResultRows, $crossesMidnight, $shiftStart, $sessionDate, $nextDate): array {
            $pStart = substr((string) $period['start'], 0, 5);
            $validDates = ($crossesMidnight && $pStart < $shiftStart)
                ? [$sessionDate, $nextDate]
                : [$sessionDate];

            $totalGood = 0.0;
            $totalReject = 0.0;
            $count = 0;
            $byPart = [];

            foreach ($periodResultRows as $row) {
                $rowStart = substr((string) $row->period_start, 0, 5);
                $rowDate = $row->result_date?->toDateString() ?? substr((string) $row->result_date, 0, 10);
                if ($rowStart !== $pStart || ! in_array($rowDate, $validDates, true)) {
                    continue;
                }

                $g = (float) $row->qty_good;
                $r = (float) $row->qty_reject;
                $totalGood += $g;
                $totalReject += $r;
                $count++;

                $partKey = ((int) $row->work_order_id).'#'.((int) $row->parent_part_id);
                if (! isset($byPart[$partKey])) {
                    $byPart[$partKey] = [
                        'work_order_id' => (int) $row->work_order_id,
                        'part_id' => (int) $row->parent_part_id,
                        'good' => 0.0,
                        'reject' => 0.0,
                        'count' => 0,
                    ];
                }
                $byPart[$partKey]['good'] = round($byPart[$partKey]['good'] + $g, 4);
                $byPart[$partKey]['reject'] = round($byPart[$partKey]['reject'] + $r, 4);
                $byPart[$partKey]['count']++;
            }

            return $period + [
                'reported_good' => round($totalGood, 4),
                'reported_reject' => round($totalReject, 4),
                'report_count' => $count,
                'by_part' => array_values($byPart),
            ];
        }, ProductionPeriods::withStatusForShift($shift, now(), $zone));

        $downtimes = MachineDowntime::query()
            ->with([
                'workOrder:id,wo_no',
                'part:id,part_number,part_name,model',
            ])
            ->where('machine_id', $machine->id)
            ->whereDate('downtime_date', $sessionDate)
            ->where('shift', $shift)
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->map(fn (MachineDowntime $row): array => [
                'id' => (int) $row->id,
                'category' => (string) $row->category,
                'reason' => (string) $row->reason,
                'start_time' => substr((string) $row->start_time, 0, 5),
                'end_time' => substr((string) $row->end_time, 0, 5),
                'duration_minutes' => (int) $row->duration_minutes,
                'notes' => $row->notes,
                'operator_name' => $row->operator_name,
                'work_order_id' => $row->work_order_id !== null ? (int) $row->work_order_id : null,
                'wo_no' => $row->workOrder?->wo_no,
                'part_id' => $row->part_id !== null ? (int) $row->part_id : null,
                'part_number' => $row->part?->part_number,
                'part_name' => $row->part?->part_name,
                'model' => $row->part?->model,
            ])
            ->values()
            ->all();

        return [
            'machine' => [
                'id' => (int) $machine->id,
                'machine_code' => $machine->machine_code,
                'machine_name' => $machine->machine_name,
            ],
            'shift' => $shift,
            'shifts' => array_map('strval', array_keys(ProductionPeriods::SHIFTS)),
            'session_date' => $sessionDate,
            'day_type' => $schedule['day_type'] ?? ProductionPeriods::DAY_WEEKDAY,
            'schedule' => $schedule,
            'periods' => $periods,
            'parts' => $parts,
            'downtimes' => $downtimes,
        ];
    }
}
