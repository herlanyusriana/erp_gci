<?php

namespace App\Services;

use App\Models\Forklift;
use App\Models\ForkliftBatteryCharging;
use App\Models\ForkliftInspection;
use App\Models\ForkliftMaintenanceLog;
use App\Models\ForkliftOperator;
use App\Models\ForkliftUsageLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class ForkliftAnalyticsService
{
    public function __construct(
        private readonly ForkliftSessionService $sessionService,
    ) {}

    /**
     * @return array{
     *     fleet: array{total: int, available: int, in_use: int, maintenance: int, inactive: int, overdue_sessions: int},
     *     sio_alerts: array{expired: int, expiring_h7: int, expiring_h30: int, items: list<array<string, mixed>>},
     *     maintenance: array{open_critical: int, open_minor: int, in_progress: int},
     *     rental_alerts: list<array<string, mixed>>
     * }
     */
    public function liveSummary(?Carbon $now = null): array
    {
        $plantNow = $this->sessionService->plantNow($now);
        $plantDate = $plantNow->toDateString();
        $h30Date = $plantNow->copy()->addDays(30)->toDateString();

        $statusCounts = Forklift::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $overdueCount = ForkliftUsageLog::query()
            ->where('status', ForkliftUsageLog::STATUS_ACTIVE)
            ->where('shift_end_at', '<', now())
            ->count();

        $sioOperators = ForkliftOperator::query()
            ->with('user:id,name,email')
            ->where('is_active', true)
            ->whereDate('sio_expired_date', '<=', $h30Date)
            ->orderBy('sio_expired_date')
            ->get();

        $expired = 0;
        $expiringH7 = 0;
        $expiringH30 = 0;
        $sioItems = [];

        foreach ($sioOperators as $operator) {
            $status = $operator->sioStatus($plantNow);
            if ($status === ForkliftOperator::SIO_STATUS_EXPIRED) {
                $expired++;
            } elseif ($status === ForkliftOperator::SIO_STATUS_EXPIRING_H7) {
                $expiringH7++;
            } elseif ($status === ForkliftOperator::SIO_STATUS_EXPIRING_H30) {
                $expiringH30++;
            }

            $sioItems[] = [
                'id' => $operator->id,
                'name' => $operator->user?->name ?? '-',
                'sio_number' => $operator->sio_number,
                'sio_class' => $operator->sio_class,
                'sio_expired_date' => $operator->sio_expired_date?->toDateString(),
                'days_to_expiry' => $operator->daysToExpiry($plantNow),
                'sio_status' => $status,
            ];
        }

        $openCritical = ForkliftMaintenanceLog::query()
            ->where('severity', ForkliftMaintenanceLog::SEVERITY_CRITICAL)
            ->whereIn('status', [ForkliftMaintenanceLog::STATUS_OPEN, ForkliftMaintenanceLog::STATUS_IN_PROGRESS])
            ->count();

        $openMinor = ForkliftMaintenanceLog::query()
            ->where('severity', ForkliftMaintenanceLog::SEVERITY_MINOR)
            ->whereIn('status', [ForkliftMaintenanceLog::STATUS_OPEN, ForkliftMaintenanceLog::STATUS_IN_PROGRESS])
            ->count();

        $inProgress = ForkliftMaintenanceLog::query()
            ->where('status', ForkliftMaintenanceLog::STATUS_IN_PROGRESS)
            ->count();

        $rentalAlerts = Forklift::query()
            ->where('ownership', Forklift::OWNERSHIP_RENTED)
            ->whereNotNull('rental_end_date')
            ->whereDate('rental_end_date', '<=', $h30Date)
            ->where('status', '!=', Forklift::STATUS_INACTIVE)
            ->orderBy('rental_end_date')
            ->get(['id', 'code', 'name', 'vendor_name', 'rental_end_date'])
            ->map(function (Forklift $forklift) use ($plantDate): array {
                $days = (int) Carbon::parse($plantDate)->diffInDays($forklift->rental_end_date, false);

                return [
                    'id' => $forklift->id,
                    'code' => $forklift->code,
                    'name' => $forklift->name,
                    'vendor_name' => $forklift->vendor_name,
                    'rental_end_date' => $forklift->rental_end_date?->toDateString(),
                    'days_remaining' => $days,
                ];
            })
            ->all();

        $available = (int) ($statusCounts[Forklift::STATUS_AVAILABLE] ?? 0);
        $inUse = (int) ($statusCounts[Forklift::STATUS_IN_USE] ?? 0);
        $charging = (int) ($statusCounts[Forklift::STATUS_CHARGING] ?? 0);
        $maintenance = (int) ($statusCounts[Forklift::STATUS_MAINTENANCE] ?? 0);
        $inactive = (int) ($statusCounts[Forklift::STATUS_INACTIVE] ?? 0);

        $chargingSheWarnings = ForkliftBatteryCharging::query()
            ->where('has_she_warning', true)
            ->whereBetween('work_date', [
                $plantNow->copy()->startOfMonth()->toDateString(),
                $plantNow->copy()->endOfMonth()->toDateString(),
            ])
            ->count();

        return [
            'fleet' => [
                'total' => $available + $inUse + $charging + $maintenance + $inactive,
                'available' => $available,
                'in_use' => $inUse,
                'charging' => $charging,
                'maintenance' => $maintenance,
                'inactive' => $inactive,
                'overdue_sessions' => $overdueCount,
            ],
            'charging' => [
                'active' => $charging,
                'she_warnings_month' => $chargingSheWarnings,
            ],
            'sio_alerts' => [
                'expired' => $expired,
                'expiring_h7' => $expiringH7,
                'expiring_h30' => $expiringH30,
                'items' => $sioItems,
            ],
            'maintenance' => [
                'open_critical' => $openCritical,
                'open_minor' => $openMinor,
                'in_progress' => $inProgress,
            ],
            'rental_alerts' => $rentalAlerts,
        ];
    }

    /**
     * Data grafik interaktif (Chart.js) untuk Dashboard Operasional Forklift.
     *
     * @return array<string, mixed>
     */
    public function dashboardCharts(?Carbon $now = null): array
    {
        $plantNow = $this->sessionService->plantNow($now);
        $todayStr = $plantNow->toDateString();
        $startDay = $plantNow->copy()->subDays(6)->startOfDay();
        $startStr = $startDay->toDateString();

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $startDay->copy()->addDays($i);
            $days[$d->toDateString()] = [
                'date' => $d->toDateString(),
                'label' => $d->format('d M'),
                'operating_hours' => 0.0,
                'sessions' => 0,
                'charging_sessions' => 0,
                'p2h_passed' => 0,
                'p2h_warning' => 0,
                'p2h_failed' => 0,
            ];
        }

        // 1. Trend pemakaian 7 hari + Top 5 unit teraktif
        $usageLogs = ForkliftUsageLog::query()
            ->with('forklift:id,code,name,power_type')
            ->whereDate('work_date', '>=', $startStr)
            ->whereDate('work_date', '<=', $todayStr)
            ->get(['id', 'forklift_id', 'work_date', 'status', 'checked_in_at', 'duration_minutes']);

        $unitStats = [];
        $sessionsToday = 0;
        $minutesToday = 0.0;

        foreach ($usageLogs as $log) {
            $dKey = $log->work_date?->toDateString();
            $mins = (float) ($log->duration_minutes ?? 0);
            if ($mins <= 0 && $log->status === ForkliftUsageLog::STATUS_ACTIVE && $log->checked_in_at !== null) {
                $mins = max(0.0, (float) $log->checked_in_at->diffInMinutes(now()));
            }

            if ($dKey !== null && isset($days[$dKey])) {
                $days[$dKey]['sessions']++;
                $days[$dKey]['operating_hours'] = round($days[$dKey]['operating_hours'] + ($mins / 60.0), 2);
            }

            if ($dKey === $todayStr) {
                $sessionsToday++;
                $minutesToday += $mins;
            }

            $fid = (int) $log->forklift_id;
            if (! isset($unitStats[$fid])) {
                $unitStats[$fid] = [
                    'code' => $log->forklift?->code ?? "FL-{$fid}",
                    'name' => $log->forklift?->name ?? '-',
                    'power_type' => $log->forklift?->power_type ?? 'electric',
                    'hours' => 0.0,
                    'sessions' => 0,
                ];
            }
            $unitStats[$fid]['sessions']++;
            $unitStats[$fid]['hours'] = round($unitStats[$fid]['hours'] + ($mins / 60.0), 2);
        }

        // 2. Trend charging 7 hari
        $chargingRows = ForkliftBatteryCharging::query()
            ->whereDate('work_date', '>=', $startStr)
            ->whereDate('work_date', '<=', $todayStr)
            ->selectRaw('work_date, COUNT(*) as aggregate')
            ->groupBy('work_date')
            ->get();

        $chargingToday = 0;
        foreach ($chargingRows as $row) {
            $dKey = Carbon::parse($row->work_date)->toDateString();
            $cnt = (int) $row->aggregate;
            if (isset($days[$dKey])) {
                $days[$dKey]['charging_sessions'] = $cnt;
            }
            if ($dKey === $todayStr) {
                $chargingToday = $cnt;
            }
        }

        // 3. Kepatuhan P2H 7 hari
        $inspectionRows = ForkliftInspection::query()
            ->whereDate('work_date', '>=', $startStr)
            ->whereDate('work_date', '<=', $todayStr)
            ->selectRaw('work_date, overall_result, COUNT(*) as aggregate')
            ->groupBy('work_date', 'overall_result')
            ->get();

        $p2hTotal = 0;
        $p2hPassed = 0;
        $p2hWarning = 0;
        $p2hFailed = 0;

        foreach ($inspectionRows as $row) {
            $dKey = Carbon::parse($row->work_date)->toDateString();
            $cnt = (int) $row->aggregate;
            $p2hTotal += $cnt;

            if ($row->overall_result === ForkliftInspection::RESULT_PASSED) {
                $p2hPassed += $cnt;
                if (isset($days[$dKey])) {
                    $days[$dKey]['p2h_passed'] = $cnt;
                }
            } elseif ($row->overall_result === ForkliftInspection::RESULT_PASSED_WITH_WARNING) {
                $p2hWarning += $cnt;
                if (isset($days[$dKey])) {
                    $days[$dKey]['p2h_warning'] = $cnt;
                }
            } else {
                $p2hFailed += $cnt;
                if (isset($days[$dKey])) {
                    $days[$dKey]['p2h_failed'] = $cnt;
                }
            }
        }

        usort($unitStats, static fn (array $a, array $b): int => [$b['hours'], $b['sessions']] <=> [$a['hours'], $a['sessions']]);
        $topUnits = array_slice(array_values($unitStats), 0, 5);

        return [
            'generated_at' => $plantNow->toIso8601String(),
            'timezone' => $plantNow->timezoneName,
            'display_time' => $plantNow->format('M d, Y H:i'),
            'today' => [
                'sessions' => $sessionsToday,
                'operating_hours' => round($minutesToday / 60.0, 1),
                'charging_sessions' => $chargingToday,
            ],
            'p2h_7d' => [
                'total' => $p2hTotal,
                'passed' => $p2hPassed,
                'warning' => $p2hWarning,
                'failed' => $p2hFailed,
                'pass_rate' => $p2hTotal > 0 ? round((($p2hPassed + $p2hWarning) / $p2hTotal) * 100, 1) : 0.0,
            ],
            'trend_7d' => array_values($days),
            'top_units_7d' => $topUnits,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function usageHistoryQuery(array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return ForkliftUsageLog::query()
            ->with([
                'forklift:id,code,name,power_type,capacity_ton',
                'operator:id,user_id,sio_number,sio_class',
                'operator.user:id,name,email',
                'inspection:id,overall_result,critical_ng_count,minor_ng_count,inspected_at',
                'closedBy:id,name',
            ])
            ->when(
                ! empty($filters['date_from']),
                fn (Builder $q) => $q->whereDate('work_date', '>=', (string) $filters['date_from']),
            )
            ->when(
                ! empty($filters['date_to']),
                fn (Builder $q) => $q->whereDate('work_date', '<=', (string) $filters['date_to']),
            )
            ->when(
                ! empty($filters['forklift_id']),
                fn (Builder $q) => $q->where('forklift_id', (int) $filters['forklift_id']),
            )
            ->when(
                ! empty($filters['operator_id']),
                fn (Builder $q) => $q->where('operator_id', (int) $filters['operator_id']),
            )
            ->when(
                ! empty($filters['shift']),
                fn (Builder $q) => $q->where('shift', (string) $filters['shift']),
            )
            ->when(
                ! empty($filters['activity_type']),
                fn (Builder $q) => $q->where('activity_type', (string) $filters['activity_type']),
            )
            ->when(
                ! empty($filters['status']),
                fn (Builder $q) => $q->where('status', (string) $filters['status']),
            )
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function (Builder $sub) use ($like): void {
                    $sub->where('usage_no', 'ilike', $like)
                        ->orWhereHas('forklift', fn (Builder $fq) => $fq->where('code', 'ilike', $like)->orWhere('name', 'ilike', $like))
                        ->orWhereHas('operator.user', fn (Builder $uq) => $uq->where('name', 'ilike', $like));
                });
            })
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function inspectionsQuery(array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return ForkliftInspection::query()
            ->with([
                'forklift:id,code,name,power_type,capacity_ton',
                'operator:id,user_id,sio_number',
                'operator.user:id,name',
                'results.checklistItem:id,code,label_id,label_en,label_ko,severity',
            ])
            ->when(
                ! empty($filters['date_from']),
                fn (Builder $q) => $q->whereDate('work_date', '>=', (string) $filters['date_from']),
            )
            ->when(
                ! empty($filters['date_to']),
                fn (Builder $q) => $q->whereDate('work_date', '<=', (string) $filters['date_to']),
            )
            ->when(
                ! empty($filters['forklift_id']),
                fn (Builder $q) => $q->where('forklift_id', (int) $filters['forklift_id']),
            )
            ->when(
                ! empty($filters['operator_id']),
                fn (Builder $q) => $q->where('operator_id', (int) $filters['operator_id']),
            )
            ->when(
                ! empty($filters['shift']),
                fn (Builder $q) => $q->where('shift', (string) $filters['shift']),
            )
            ->when(
                ! empty($filters['overall_result']),
                fn (Builder $q) => $q->where('overall_result', (string) $filters['overall_result']),
            )
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function (Builder $sub) use ($like): void {
                    $sub->whereHas('forklift', fn (Builder $fq) => $fq->where('code', 'ilike', $like)->orWhere('name', 'ilike', $like))
                        ->orWhereHas('operator.user', fn (Builder $uq) => $uq->where('name', 'ilike', $like));
                });
            })
            ->orderByDesc('inspected_at')
            ->orderByDesc('id');
    }
}
