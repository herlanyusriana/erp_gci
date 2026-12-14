<?php

namespace App\Services;

use App\Models\ConfigMaster;
use App\Models\Machine;
use App\Models\MachineDowntime;
use App\Models\ProductionPlanItem;
use App\Models\ProductionResult;
use App\Models\WorkOrderItem;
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

        $sessionCarbon = ProductionPeriods::sessionDate($shift, now(), $zone) ?? $nowLocal->copy()->startOfDay();
        $sessionDate = $sessionCarbon->toDateString();

        // Daftar Part Hasil sinkron 100% dengan Production Plan pada tanggal sesi
        // mesin ini, diurutkan sesuai Seq (#1, #2, ...).
        $planItems = ProductionPlanItem::query()
            ->where('machine_id', $machine->id)
            ->where('target_d', '>', 0)
            ->whereNotNull('work_order_id')
            ->whereNotNull('wip_part_id')
            ->whereHas('plan', fn ($q) => $q->whereDate('plan_date', $sessionDate))
            ->whereHas('workOrder', fn ($q) => $q->where('status', 'in_progress'))
            ->with([
                'workOrder:id,wo_no,status,qty',
                'wipPart:id,part_number,part_name,model,uom_id',
                'wipPart.uom:id,code',
                'process:id,process_name',
            ])
            ->orderByRaw('CASE WHEN sequence_d > 0 THEN sequence_d ELSE sequence END ASC')
            ->orderBy('id')
            ->get();

        $woIds = $planItems->pluck('work_order_id')->unique()->values()->all();
        $wipIds = $planItems->pluck('wip_part_id')->unique()->values()->all();

        $woItemsByPair = $planItems->isNotEmpty()
            ? WorkOrderItem::query()
                ->whereIn('work_order_id', $woIds)
                ->whereIn('parent_part_id', $wipIds)
                ->with(['process:id,process_name'])
                ->get()
                ->keyBy(fn (WorkOrderItem $item): string => $item->work_order_id.'#'.$item->parent_part_id)
            : collect();

        $producedByStep = $planItems->isNotEmpty()
            ? ProductionResult::query()
                ->whereIn('work_order_id', $woIds)
                ->whereIn('parent_part_id', $wipIds)
                ->selectRaw('work_order_id, parent_part_id, SUM(qty_good) AS produced, SUM(qty_reject) AS rejected')
                ->groupBy('work_order_id', 'parent_part_id')
                ->get()
                ->keyBy(fn (ProductionResult $row): string => $row->work_order_id.'#'.$row->parent_part_id)
            : collect();

        $downstreamByPair = $planItems->isNotEmpty()
            ? WorkOrderItem::query()
                ->whereIn('work_order_id', $woIds)
                ->whereIn('child_part_id', $wipIds)
                ->with([
                    'process:id,process_name',
                    'machine:id,machine_code,machine_name',
                ])
                ->orderBy('sequence')
                ->orderBy('id')
                ->get()
                ->groupBy(fn (WorkOrderItem $item): string => $item->work_order_id.'#'.$item->child_part_id)
            : collect();

        $rolloverTarget = app(ProductionPlanScheduleService::class)->rolloverTargetFor($machine);

        $rolloverPlanMatches = [];
        if ($rolloverTarget !== null && $woIds !== []) {
            $targetPlanItems = ProductionPlanItem::query()
                ->where('machine_id', $rolloverTarget->id)
                ->where('target_d', '>', 0)
                ->whereIn('work_order_id', $woIds)
                ->get(['work_order_id', 'origin_machine_id', 'wip_part_id']);

            foreach ($targetPlanItems as $tpi) {
                $wId = (int) $tpi->work_order_id;
                if ($tpi->origin_machine_id !== null) {
                    $rolloverPlanMatches['origin|'.$wId.'|'.((int) $tpi->origin_machine_id)] = true;
                }
                if ($tpi->wip_part_id !== null) {
                    $rolloverPlanMatches['wip|'.$wId.'|'.((int) $tpi->wip_part_id)] = true;
                }
            }
        }

        $parts = $planItems
            ->unique(fn (ProductionPlanItem $pi): string => $pi->work_order_id.'#'.$pi->wip_part_id)
            ->map(function (ProductionPlanItem $pi) use ($woItemsByPair, $producedByStep, $downstreamByPair, $rolloverTarget, $rolloverPlanMatches, $sessionDate): array {
                $pairKey = $pi->work_order_id.'#'.$pi->wip_part_id;
                /** @var WorkOrderItem|null $woItem */
                $woItem = $woItemsByPair->get($pairKey);
                $target = (float) ($pi->workOrder?->qty ?? 0);
                $stepStats = $producedByStep[$pairKey] ?? null;
                $produced = (float) ($stepStats->produced ?? 0);
                $rejected = (float) ($stepStats->rejected ?? 0);
                $planSeq = $pi->sequence_d > 0 ? (int) $pi->sequence_d : ($pi->sequence > 0 ? (int) $pi->sequence : 1);

                $downstreamItems = $downstreamByPair->get($pairKey, collect());
                /** @var WorkOrderItem|null $nextItem */
                $nextItem = $downstreamItems->first();
                $hasNextStep = $nextItem !== null;
                $canRollover = $hasNextStep
                    && $rolloverTarget !== null
                    && $downstreamItems->contains(function (WorkOrderItem $item) use ($rolloverTarget, $rolloverPlanMatches): bool {
                        if ($item->machine_id === null || (int) $item->machine_id === (int) $rolloverTarget->id) {
                            return true;
                        }
                        $wId = (int) $item->work_order_id;

                        return isset($rolloverPlanMatches['origin|'.$wId.'|'.((int) $item->machine_id)])
                            || ($item->parent_part_id !== null && isset($rolloverPlanMatches['wip|'.$wId.'|'.((int) $item->parent_part_id)]));
                    });

                return [
                    'part_id' => (int) $pi->wip_part_id,
                    'part_number' => $pi->wipPart?->part_number,
                    'part_name' => $pi->wipPart?->part_name,
                    'model' => $pi->wipPart?->model,
                    'process' => $pi->process?->process_name ?? $woItem?->process?->process_name,
                    'uom' => $woItem?->parent_uom ?? $pi->wipPart?->uom?->code ?? 'PCS',
                    'work_order_id' => (int) $pi->work_order_id,
                    'wo_no' => $pi->workOrder?->wo_no,
                    'plan_sequence' => $planSeq,
                    'plan_target_qty' => round((float) $pi->target_d, 4),
                    'plan_date' => $sessionDate,
                    'target_qty' => $target,
                    'produced_qty' => $produced,
                    'reject_qty' => $rejected,
                    'remaining_qty' => max(0.0, $target - $produced),
                    'has_next_step' => $hasNextStep,
                    'next_step_process' => $nextItem?->process?->process_name,
                    'next_step_machine_id' => $canRollover
                        ? (int) $rolloverTarget->id
                        : ($nextItem?->machine_id !== null ? (int) $nextItem->machine_id : null),
                    'next_step_machine_name' => $canRollover
                        ? $rolloverTarget->machine_name
                        : $nextItem?->machine?->machine_name,
                    'can_rollover' => $canRollover,
                    'rollover_target_machine_id' => $canRollover ? (int) $rolloverTarget->id : null,
                    'rollover_target_machine_name' => $canRollover ? $rolloverTarget->machine_name : null,
                    'requires_wip_label' => $hasNextStep,
                ];
            })
            ->values()
            ->all();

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
