<?php

namespace App\Services;

use App\Models\ConfigMaster;
use App\Models\Machine;
use App\Models\MachineDowntime;
use App\Models\ProductionPlan;
use App\Models\ProductionResult;
use App\Support\ProductionPeriods;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ManufacturingDashboardService
{
    /**
     * 5 line prioritas sesuai urutan tetap manajemen.
     *
     * @var list<array{code: string, label: string}>
     */
    public const TOP_LINES = [
        ['code' => 'TPL_KUKIL', 'label' => 'TPL Kukil'],
        ['code' => 'AUTO_CAULKING', 'label' => 'Auto Caulking'],
        ['code' => 'ASSEMBLING_RF', 'label' => 'RF Assy'],
        ['code' => 'TPL_DONGSHIN', 'label' => 'TPL Dongshin'],
        ['code' => 'ASSY_TPL_DONGSHIN', 'label' => 'Assy TPL Dongshin'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function build(?string $date = null, ?string $shift = null): array
    {
        $zone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta');
        $nowLocal = now()->setTimezone($zone);

        $currentShift = ProductionPeriods::currentShift($nowLocal, $zone);
        $currentSessionDate = (ProductionPeriods::sessionDate($currentShift, $nowLocal, $zone) ?? $nowLocal->copy()->startOfDay())
            ->toDateString();

        $selectedShift = in_array($shift, ['1', '2', '3', 'all'], true) ? $shift : $currentShift;
        $selectedDate = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            ? $date
            : $currentSessionDate;

        $dateCarbon = Carbon::createFromFormat('Y-m-d', $selectedDate, $zone)->startOfDay();
        $shiftsToInclude = $selectedShift === 'all' ? ['1', '2', '3'] : [$selectedShift];

        $machines = Machine::query()
            ->where('is_active', true)
            ->whereRaw('UPPER(COALESCE(machine_code, \'\')) != ?', ['SUBCON'])
            ->orderBy('machine_name')
            ->get(['id', 'machine_code', 'machine_name']);

        $machineIds = $machines->pluck('id')->all();

        // 1. Plan & target per mesin pada tanggal terpilih
        $plan = ProductionPlan::query()
            ->whereDate('plan_date', $selectedDate)
            ->with([
                'items:id,production_plan_id,machine_id,target_d',
                'machineDays:id,production_plan_id,machine_id,shift_count',
            ])
            ->first();

        $dailyTargetByMachine = [];
        $shiftCountByMachine = [];

        if ($plan) {
            foreach ($plan->machineDays as $md) {
                $shiftCountByMachine[(int) $md->machine_id] = max(1, (int) $md->shift_count);
            }
            foreach ($plan->items as $item) {
                $mid = (int) $item->machine_id;
                $dailyTargetByMachine[$mid] = ($dailyTargetByMachine[$mid] ?? 0.0) + (float) ($item->target_d ?? 0.0);
            }
        }

        $targetByMachine = [];
        foreach ($machineIds as $mid) {
            $dailyTarget = (float) ($dailyTargetByMachine[$mid] ?? 0.0);
            if ($dailyTarget <= 0) {
                $targetByMachine[$mid] = 0.0;

                continue;
            }
            if ($selectedShift === 'all') {
                $targetByMachine[$mid] = round($dailyTarget, 2);
            } else {
                $sc = $shiftCountByMachine[$mid] ?? 1;
                $targetByMachine[$mid] = round($dailyTarget / $sc, 2);
            }
        }

        $totalTarget = round(array_sum($targetByMachine), 2);

        // 2. Hasil produksi (termasuk penanganan Shift 3 lintas tengah malam)
        $results = $this->fetchResults($selectedDate, $dateCarbon, $shiftsToInclude, $machineIds);

        $goodByMachine = [];
        $rejectByMachine = [];
        $latestResultAtByMachine = [];
        $rejectDetailsMap = [];

        foreach ($results as $res) {
            $mid = (int) $res->machine_id;
            $good = (float) $res->qty_good;
            $rej = (float) $res->qty_reject;

            $goodByMachine[$mid] = ($goodByMachine[$mid] ?? 0.0) + $good;
            $rejectByMachine[$mid] = ($rejectByMachine[$mid] ?? 0.0) + $rej;

            if ($res->created_at !== null) {
                $ts = $res->created_at->getTimestamp();
                if (! isset($latestResultAtByMachine[$mid]) || $ts > $latestResultAtByMachine[$mid]) {
                    $latestResultAtByMachine[$mid] = $ts;
                }
            }

            if ($rej > 0) {
                $part = $res->parentPart;
                $detailKey = $mid.'|'.(int) $res->parent_part_id;
                if (! isset($rejectDetailsMap[$detailKey])) {
                    $rejectDetailsMap[$detailKey] = [
                        'machine_name' => $res->machine?->machine_name ?? '—',
                        'part_number' => $part?->part_number ?? '—',
                        'part_name' => $part?->part_name ?? '—',
                        'model' => $part?->model ?: '—',
                        'qty_good' => 0.0,
                        'qty_reject' => 0.0,
                    ];
                }
                $rejectDetailsMap[$detailKey]['qty_good'] += $good;
                $rejectDetailsMap[$detailKey]['qty_reject'] += $rej;
            }
        }

        $totalGood = round(array_sum($goodByMachine), 2);
        $totalReject = round(array_sum($rejectByMachine), 2);
        $totalProduced = round($totalGood + $totalReject, 2);

        // 3. Downtime mesin
        $downtimes = MachineDowntime::query()
            ->with(['machine:id,machine_code,machine_name'])
            ->whereDate('downtime_date', $selectedDate)
            ->whereIn('shift', $shiftsToInclude)
            ->whereIn('machine_id', $machineIds)
            ->orderByDesc('id')
            ->get();

        $downtimeMinutesTotal = 0;
        $qdcMinutesTotal = 0;
        $downtimeMinutesByMachine = [];
        $activeDowntimeByMachine = [];
        $latestDowntimeAtByMachine = [];
        $downtimeDetails = [];

        foreach ($downtimes as $dt) {
            $mid = (int) $dt->machine_id;
            $mins = (int) $dt->duration_minutes;

            if ($dt->category === MachineDowntime::CATEGORY_QDC) {
                $qdcMinutesTotal += $mins;
            } else {
                $downtimeMinutesTotal += $mins;
                $downtimeMinutesByMachine[$mid] = ($downtimeMinutesByMachine[$mid] ?? 0) + $mins;

                if ($dt->end_time === null || $dt->end_time === '') {
                    $activeDowntimeByMachine[$mid] = true;
                }
                if ($dt->created_at !== null) {
                    $ts = $dt->created_at->getTimestamp();
                    if (! isset($latestDowntimeAtByMachine[$mid]) || $ts > $latestDowntimeAtByMachine[$mid]) {
                        $latestDowntimeAtByMachine[$mid] = $ts;
                    }
                }
            }

            $downtimeDetails[] = [
                'id' => (int) $dt->id,
                'machine_name' => $dt->machine?->machine_name ?? '—',
                'shift' => (string) $dt->shift,
                'category' => (string) $dt->category,
                'reason' => (string) $dt->reason,
                'start_time' => $dt->start_time,
                'end_time' => $dt->end_time,
                'duration_minutes' => $mins,
                'operator_name' => $dt->operator_name ?: '—',
                'notes' => $dt->notes,
            ];
        }

        // 4. Status Mesin (Running / Idle / Stopped)
        $machineStatusRows = [];
        $statusCounts = ['running' => 0, 'idle' => 0, 'stopped' => 0];
        $activeOperatingMachineCount = 0;

        foreach ($machines as $machine) {
            $mid = (int) $machine->id;
            $actual = round((float) ($goodByMachine[$mid] ?? 0.0), 2);
            $rej = round((float) ($rejectByMachine[$mid] ?? 0.0), 2);
            $target = (float) ($targetByMachine[$mid] ?? 0.0);
            $dtMins = (int) ($downtimeMinutesByMachine[$mid] ?? 0);

            $hasOutput = ($actual + $rej) > 0;
            $hasOpenDowntime = isset($activeDowntimeByMachine[$mid]);
            $downtimeIsLatest = isset($latestDowntimeAtByMachine[$mid])
                && (! isset($latestResultAtByMachine[$mid]) || $latestDowntimeAtByMachine[$mid] >= $latestResultAtByMachine[$mid]);

            if ($hasOpenDowntime || ($dtMins > 0 && $downtimeIsLatest)) {
                $status = 'stopped';
            } elseif ($hasOutput) {
                $status = 'running';
            } else {
                $status = 'idle';
            }

            $statusCounts[$status]++;

            if ($target > 0 || $hasOutput || $dtMins > 0) {
                $activeOperatingMachineCount++;
            }

            $machineStatusRows[] = [
                'id' => $mid,
                'machine_code' => $machine->machine_code,
                'machine_name' => $machine->machine_name,
                'status' => $status,
                'actual' => $actual,
                'reject' => $rej,
                'target' => $target,
                'downtime_minutes' => $dtMins,
            ];
        }

        // 5. Waktu operasi tersedia (menit) untuk Utilization & Downtime Rate
        $shiftWorkMinutes = 0.0;
        foreach ($shiftsToInclude as $s) {
            $schedule = ProductionPeriods::scheduleFor($s, $dateCarbon);
            $shiftWorkMinutes += (float) ($schedule['work_hours'] ?? 7.0) * 60.0;
        }
        $machineDenominator = $activeOperatingMachineCount > 0 ? $activeOperatingMachineCount : max(1, count($machineIds));
        $availableMinutes = round($machineDenominator * $shiftWorkMinutes, 2);

        // 6. Target KPI dari ConfigMaster (bisa diatur admin tanpa deploy)
        $efficiencyTarget = (float) ConfigMaster::getValue('DASHBOARD', 'efficiency_target', 95);
        $utilizationTarget = (float) ConfigMaster::getValue('DASHBOARD', 'utilization_target', 90);
        $qualityTarget = (float) ConfigMaster::getValue('DASHBOARD', 'quality_target', 98);
        $rejectRateMax = (float) ConfigMaster::getValue('DASHBOARD', 'reject_rate_max', 2);
        $downtimeRateMax = (float) ConfigMaster::getValue('DASHBOARD', 'downtime_rate_max', 10);

        $outputPct = $totalTarget > 0 ? round(($totalGood / $totalTarget) * 100, 1) : 0.0;
        $efficiencyPct = $totalTarget > 0 ? round(($totalGood / $totalTarget) * 100, 1) : 0.0;
        $downtimeRatePct = $availableMinutes > 0 ? round(min(100.0, ($downtimeMinutesTotal / $availableMinutes) * 100), 2) : 0.0;
        $utilizationPct = $availableMinutes > 0 ? round(max(0.0, 100.0 - $downtimeRatePct), 1) : 0.0;
        $qualityRatePct = $totalProduced > 0 ? round(($totalGood / $totalProduced) * 100, 1) : 0.0;
        $rejectRatePct = $totalProduced > 0 ? round(($totalReject / $totalProduced) * 100, 2) : 0.0;

        // 7. Grafik Tengah (Kumulatif Target vs Actual per Periode Shift) + Sparkline Reject
        $chartShift = $selectedShift === 'all' ? $currentShift : $selectedShift;
        $overviewSeries = $this->buildPeriodSeries(
            $selectedDate,
            $dateCarbon,
            $selectedShift,
            $chartShift,
            $totalTarget,
            $results,
            $nowLocal,
            $currentSessionDate,
            $currentShift,
        );

        // 8. Top 5 Production Lines (urutan tetap 1–5)
        $machinesByCode = $machines->keyBy(static fn (Machine $m): string => strtoupper((string) $m->machine_code));
        $topLines = [];
        foreach (self::TOP_LINES as $idx => $lineDef) {
            $m = $machinesByCode->get($lineDef['code']);
            $mid = $m ? (int) $m->id : null;
            $actual = $mid !== null ? round((float) ($goodByMachine[$mid] ?? 0.0), 2) : 0.0;
            $target = $mid !== null ? round((float) ($targetByMachine[$mid] ?? 0.0), 2) : 0.0;

            $topLines[] = [
                'rank' => $idx + 1,
                'code' => $lineDef['code'],
                'label' => $lineDef['label'],
                'machine_name' => $m?->machine_name ?? $lineDef['label'],
                'actual' => $actual,
                'target' => $target,
                'pct' => $target > 0 ? round(($actual / $target) * 100, 1) : 0.0,
            ];
        }

        $rejectDetails = array_values($rejectDetailsMap);
        usort($rejectDetails, static fn (array $a, array $b): int => $b['qty_reject'] <=> $a['qty_reject']);

        return [
            'meta' => [
                'date' => $selectedDate,
                'shift' => $selectedShift,
                'current_shift' => $currentShift,
                'current_session_date' => $currentSessionDate,
                'timezone' => $zone,
                'generated_at' => $nowLocal->toIso8601String(),
                'display_time' => $nowLocal->format('M d, Y H:i'),
                'is_live_shift' => $selectedDate === $currentSessionDate && ($selectedShift === $currentShift || $selectedShift === 'all'),
            ],
            'kpis' => [
                'production_output' => [
                    'actual' => $totalGood,
                    'target' => $totalTarget,
                    'pct' => $outputPct,
                ],
                'production_efficiency' => [
                    'value' => $efficiencyPct,
                    'target' => $efficiencyTarget,
                ],
                'machine_utilization' => [
                    'value' => $utilizationPct,
                    'target' => $utilizationTarget,
                    'available_minutes' => $availableMinutes,
                ],
                'quality_rate' => [
                    'value' => $qualityRatePct,
                    'target' => $qualityTarget,
                    'has_data' => $totalProduced > 0,
                    'total_good' => $totalGood,
                    'total_produced' => $totalProduced,
                ],
            ],
            'production_overview' => $overviewSeries,
            'machine_status' => [
                'total' => count($machineIds),
                'running' => $statusCounts['running'],
                'idle' => $statusCounts['idle'],
                'stopped' => $statusCounts['stopped'],
                'machines' => $machineStatusRows,
            ],
            'reject_rate' => [
                'value' => $rejectRatePct,
                'target_max' => $rejectRateMax,
                'total_reject' => $totalReject,
                'total_produced' => $totalProduced,
                'sparkline' => array_map(static fn (array $pt): array => [
                    'label' => $pt['short_label'],
                    'period_label' => $pt['label'],
                    'qty_reject' => $pt['period_reject'],
                    'rate' => ($pt['period_actual'] + $pt['period_reject']) > 0
                        ? round(($pt['period_reject'] / ($pt['period_actual'] + $pt['period_reject'])) * 100, 2)
                        : 0.0,
                ], $overviewSeries['points']),
                'details' => $rejectDetails,
            ],
            'downtime_rate' => [
                'value' => $downtimeRatePct,
                'target_max' => $downtimeRateMax,
                'total_minutes' => $downtimeMinutesTotal,
                'qdc_minutes' => $qdcMinutesTotal,
                'available_minutes' => $availableMinutes,
                'incident_count' => $downtimes->where('category', '!=', MachineDowntime::CATEGORY_QDC)->count(),
                'details' => $downtimeDetails,
            ],
            'top_lines' => $topLines,
        ];
    }

    /**
     * @param  list<string>  $shifts
     * @param  list<int>  $machineIds
     * @return Collection<int, ProductionResult>
     */
    private function fetchResults(string $selectedDate, Carbon $dateCarbon, array $shifts, array $machineIds)
    {
        if ($machineIds === []) {
            return ProductionResult::query()->whereRaw('1 = 0')->get();
        }

        $nextDate = $dateCarbon->copy()->addDay()->toDateString();
        $anyCrossesMidnight = false;
        foreach ($shifts as $s) {
            if (ProductionPeriods::crossesMidnight($s, $dateCarbon)) {
                $anyCrossesMidnight = true;
                break;
            }
        }

        $candidateDates = $anyCrossesMidnight ? [$selectedDate, $nextDate] : [$selectedDate];

        $rows = ProductionResult::query()
            ->with([
                'machine:id,machine_code,machine_name',
                'parentPart:id,part_number,part_name,model',
            ])
            ->whereIn('machine_id', $machineIds)
            ->whereIn('shift', $shifts)
            ->whereNull('reversed_by')
            ->whereIn(DB::raw('DATE(result_date)'), $candidateDates)
            ->get([
                'id', 'machine_id', 'parent_part_id', 'shift', 'result_date',
                'period_start', 'period_end', 'qty_good', 'qty_reject', 'created_at',
            ]);

        // Filter akurat untuk shift lintas tengah malam agar hasil shift 3 hari sebelumnya tidak bocor.
        return $rows->filter(static function (ProductionResult $row) use ($selectedDate, $nextDate, $dateCarbon): bool {
            $resDate = $row->result_date?->toDateString();
            $shift = (string) $row->shift;

            if (! ProductionPeriods::crossesMidnight($shift, $dateCarbon)) {
                return $resDate === $selectedDate;
            }

            $schedule = ProductionPeriods::scheduleFor($shift, $dateCarbon);
            $shiftStart = $schedule['start'] ?? '23:30';
            $periodStart = (string) ($row->period_start ?? '');

            if ($periodStart === '') {
                return $resDate === $selectedDate;
            }

            if ($periodStart < $shiftStart) {
                return $resDate === $nextDate || $resDate === $selectedDate;
            }

            return $resDate === $selectedDate;
        })->values();
    }

    /**
     * @param  Collection<int, ProductionResult>  $results
     * @return array{shift_label: string, points: list<array<string, mixed>>}
     */
    private function buildPeriodSeries(
        string $selectedDate,
        Carbon $dateCarbon,
        string $selectedShift,
        string $chartShift,
        float $totalTarget,
        $results,
        Carbon $nowLocal,
        string $currentSessionDate,
        string $currentShift,
    ): array {
        if ($selectedShift === 'all') {
            $points = [];
            $shifts = ['1', '2', '3'];
            $cumTarget = 0.0;
            $cumActual = 0.0;
            $isToday = $selectedDate === $currentSessionDate;

            foreach ($shifts as $idx => $s) {
                $shiftRows = $results->where('shift', $s);
                $pGood = round((float) $shiftRows->sum('qty_good'), 2);
                $pRej = round((float) $shiftRows->sum('qty_reject'), 2);
                $pTarget = round($totalTarget / 3.0, 2);

                $cumTarget = $idx === 2 ? round($totalTarget, 2) : round($cumTarget + $pTarget, 2);
                $cumActual = round($cumActual + $pGood, 2);

                $isFuture = $isToday && (int) $s > (int) $currentShift && $pGood === 0.0;

                $points[] = [
                    'period' => $idx + 1,
                    'short_label' => 'S'.$s,
                    'label' => 'Shift '.$s,
                    'period_target' => $pTarget,
                    'period_actual' => $pGood,
                    'period_reject' => $pRej,
                    'target_cumulative' => $cumTarget,
                    'actual_cumulative' => $isFuture ? null : $cumActual,
                    'is_current' => $isToday && $s === $currentShift,
                ];
            }

            return [
                'shift_label' => 'all',
                'points' => $points,
            ];
        }

        $periods = ProductionPeriods::forShift($chartShift, $dateCarbon);
        $count = count($periods);
        $isLiveShift = $selectedDate === $currentSessionDate && $selectedShift === $currentShift;
        $isFutureDate = $selectedDate > $currentSessionDate;

        $goodByPeriod = [];
        $rejectByPeriod = [];
        $unbucketedGood = 0.0;
        $unbucketedReject = 0.0;

        foreach ($results as $row) {
            $pStart = $row->period_start ? substr((string) $row->period_start, 0, 5) : null;
            if ($pStart !== null && $pStart !== '') {
                $goodByPeriod[$pStart] = ($goodByPeriod[$pStart] ?? 0.0) + (float) $row->qty_good;
                $rejectByPeriod[$pStart] = ($rejectByPeriod[$pStart] ?? 0.0) + (float) $row->qty_reject;
            } else {
                $unbucketedGood += (float) $row->qty_good;
                $unbucketedReject += (float) $row->qty_reject;
            }
        }

        $points = [];
        $cumActual = 0.0;
        $lastActiveIdx = -1;

        foreach ($periods as $idx => $p) {
            if ($isLiveShift) {
                $pStartAt = ProductionPeriods::periodStartAt($chartShift, $p['start'], $nowLocal, $nowLocal->timezoneName);
                if ($pStartAt !== null && $nowLocal->greaterThanOrEqualTo($pStartAt)) {
                    $lastActiveIdx = $idx;
                }
            } elseif (! $isFutureDate) {
                $lastActiveIdx = $count - 1;
            }
        }

        // Jika ada hasil manual tanpa period_start, tampilkan pada periode aktif terakhir.
        $unbucketedTargetIdx = $lastActiveIdx >= 0 ? $lastActiveIdx : 0;

        foreach ($periods as $idx => $p) {
            $startKey = $p['start'];
            $pGood = round((float) ($goodByPeriod[$startKey] ?? 0.0) + ($idx === $unbucketedTargetIdx ? $unbucketedGood : 0.0), 2);
            $pRej = round((float) ($rejectByPeriod[$startKey] ?? 0.0) + ($idx === $unbucketedTargetIdx ? $unbucketedReject : 0.0), 2);
            $pTarget = $count > 0 ? round($totalTarget / $count, 2) : 0.0;
            $cumTarget = $count > 0
                ? ($idx === $count - 1 ? round($totalTarget, 2) : round(($totalTarget * ($idx + 1)) / $count, 2))
                : 0.0;

            $isFuturePeriod = ($isLiveShift && $idx > $lastActiveIdx && $pGood === 0.0) || ($isFutureDate && $pGood === 0.0);
            if (! $isFuturePeriod) {
                $cumActual = round($cumActual + $pGood, 2);
            }

            $points[] = [
                'period' => $p['period'],
                'short_label' => $p['start'],
                'label' => $p['label'],
                'period_target' => $pTarget,
                'period_actual' => $pGood,
                'period_reject' => $pRej,
                'target_cumulative' => $cumTarget,
                'actual_cumulative' => $isFuturePeriod ? null : $cumActual,
                'is_current' => $isLiveShift && $idx === $lastActiveIdx,
            ];
        }

        return [
            'shift_label' => $chartShift,
            'points' => $points,
        ];
    }
}
