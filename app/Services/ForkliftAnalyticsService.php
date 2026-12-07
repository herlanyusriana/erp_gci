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
