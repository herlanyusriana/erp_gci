<?php

namespace App\Http\Controllers;

use App\Exceptions\ForkliftRuleException;
use App\Exports\ForkliftUsageHistoryExport;
use App\Models\Forklift;
use App\Models\ForkliftInspection;
use App\Models\ForkliftOperator;
use App\Models\ForkliftUsageLog;
use App\Services\ForkliftAnalyticsService;
use App\Services\ForkliftSessionService;
use App\Support\ProductionPeriods;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ForkliftOperationController extends Controller
{
    public function __construct(
        private readonly ForkliftAnalyticsService $analyticsService,
        private readonly ForkliftSessionService $sessionService,
    ) {}

    public function operations(Request $request): Response
    {
        Gate::authorize('viewAny', ForkliftUsageLog::class);

        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));
        $powerType = trim((string) $request->query('power_type', ''));
        $onlyOverdue = $request->boolean('only_overdue');

        $units = Forklift::query()
            ->with([
                'activeUsageLog.operator.user:id,name,email',
                'activeUsageLog.inspection:id,overall_result,minor_ng_count,inspected_at',
                'activeChargingLog.startedByUser:id,name',
                'openMaintenanceLogs' => fn ($q) => $q->latest('reported_at'),
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function ($sub) use ($like): void {
                    $sub->where('code', 'ilike', $like)
                        ->orWhere('name', 'ilike', $like)
                        ->orWhereHas('activeUsageLog.operator.user', fn ($uq) => $uq->where('name', 'ilike', $like));
                });
            })
            ->when(in_array($status, Forklift::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when(in_array($powerType, Forklift::POWER_TYPES, true), fn ($q) => $q->where('power_type', $powerType))
            ->when($onlyOverdue, function ($q): void {
                $q->whereHas('activeUsageLog', fn ($aq) => $aq->where('shift_end_at', '<', now()));
            })
            ->orderBy('code')
            ->get()
            ->map(function (Forklift $forklift): array {
                $active = $forklift->activeUsageLog;
                $activeCharging = $forklift->activeChargingLog;
                $openTicket = $forklift->openMaintenanceLogs->first();

                return [
                    'id' => $forklift->id,
                    'code' => $forklift->code,
                    'name' => $forklift->name,
                    'power_type' => $forklift->power_type,
                    'capacity_ton' => (float) $forklift->capacity_ton,
                    'ownership' => $forklift->ownership,
                    'current_hour_meter' => (float) $forklift->current_hour_meter,
                    'status' => $forklift->status,
                    'active_session' => $active ? [
                        'id' => $active->id,
                        'usage_no' => $active->usage_no,
                        'operator_name' => $active->operator?->user?->name ?? '-',
                        'sio_number' => $active->operator?->sio_number,
                        'activity_type' => $active->activity_type,
                        'shift' => $active->shift,
                        'checked_in_at' => $active->checked_in_at?->toIso8601String(),
                        'shift_end_at' => $active->shift_end_at?->toIso8601String(),
                        'hour_meter_start' => (float) $active->hour_meter_start,
                        'battery_pct_start' => $active->battery_pct_start,
                        'fuel_level_start' => $active->fuel_level_start,
                        'is_overdue' => $active->isOverdue(),
                        'inspection_result' => $active->inspection?->overall_result,
                    ] : null,
                    'active_charging' => $activeCharging ? [
                        'id' => $activeCharging->id,
                        'charging_no' => $activeCharging->charging_no,
                        'charging_area' => $activeCharging->charging_area,
                        'shift' => $activeCharging->shift,
                        'started_at' => $activeCharging->started_at?->toIso8601String(),
                        'initial_battery_pct' => $activeCharging->initial_battery_pct,
                        'started_by_name' => $activeCharging->startedByUser?->name ?? '-',
                        'has_she_warning' => (bool) $activeCharging->has_she_warning,
                    ] : null,
                    'open_ticket' => $openTicket ? [
                        'id' => $openTicket->id,
                        'ticket_no' => $openTicket->ticket_no,
                        'severity' => $openTicket->severity,
                        'status' => $openTicket->status,
                        'description' => $openTicket->description,
                    ] : null,
                ];
            });

        return Inertia::render('Forklift/Operations/Index', [
            'summary' => $this->analyticsService->liveSummary(),
            'charts' => $this->analyticsService->dashboardCharts(),
            'units' => $units,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'power_type' => $powerType,
                'only_overdue' => $onlyOverdue,
            ],
            'statuses' => Forklift::STATUSES,
            'powerTypes' => Forklift::POWER_TYPES,
        ]);
    }

    public function history(Request $request): Response
    {
        Gate::authorize('viewAny', ForkliftUsageLog::class);

        $filters = $this->historyFilters($request);
        $logs = $this->analyticsService->usageHistoryQuery($filters)
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Forklift/History/Index', [
            'logs' => $logs,
            'filters' => $filters,
            'forklifts' => Forklift::query()->orderBy('code')->get(['id', 'code', 'name', 'power_type']),
            'operators' => ForkliftOperator::query()->with('user:id,name')->orderBy('id')->get(['id', 'user_id', 'sio_number']),
            'shifts' => array_keys(ProductionPeriods::SHIFTS),
            'activities' => ForkliftUsageLog::ACTIVITY_TYPES,
            'statuses' => ForkliftUsageLog::STATUSES,
        ]);
    }

    public function exportHistory(Request $request): BinaryFileResponse
    {
        Gate::authorize('export', ForkliftUsageLog::class);

        $filters = $this->historyFilters($request);
        $query = $this->analyticsService->usageHistoryQuery($filters);

        return Excel::download(
            new ForkliftUsageHistoryExport($query),
            'forklift-usage-history-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    public function inspections(Request $request): Response
    {
        Gate::authorize('viewAny', ForkliftInspection::class);

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
            'forklift_id' => (string) $request->query('forklift_id', ''),
            'operator_id' => (string) $request->query('operator_id', ''),
            'shift' => (string) $request->query('shift', ''),
            'overall_result' => (string) $request->query('overall_result', ''),
        ];

        $inspections = $this->analyticsService->inspectionsQuery($filters)
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Forklift/Inspections/Index', [
            'inspections' => $inspections,
            'filters' => $filters,
            'forklifts' => Forklift::query()->orderBy('code')->get(['id', 'code', 'name']),
            'operators' => ForkliftOperator::query()->with('user:id,name')->orderBy('id')->get(['id', 'user_id', 'sio_number']),
            'shifts' => array_keys(ProductionPeriods::SHIFTS),
            'results' => [
                ForkliftInspection::RESULT_PASSED,
                ForkliftInspection::RESULT_PASSED_WITH_WARNING,
                ForkliftInspection::RESULT_FAILED,
            ],
        ]);
    }

    public function forceCheckout(Request $request, ForkliftUsageLog $usageLog): RedirectResponse
    {
        Gate::authorize('forceCheckout', $usageLog);

        $validated = $request->validate([
            'close_reason' => ['required', 'string', 'min:5', 'max:1000'],
            'hour_meter_end' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $this->sessionService->forceCheckOut($request->user(), $usageLog, $validated);
        } catch (ForkliftRuleException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Sesi pemakaian berhasil di-Force Check-out.'));
    }

    /** @return array<string, string> */
    private function historyFilters(Request $request): array
    {
        return [
            'search' => trim((string) $request->query('search', '')),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
            'forklift_id' => (string) $request->query('forklift_id', ''),
            'operator_id' => (string) $request->query('operator_id', ''),
            'shift' => (string) $request->query('shift', ''),
            'activity_type' => (string) $request->query('activity_type', ''),
            'status' => (string) $request->query('status', ''),
        ];
    }
}
