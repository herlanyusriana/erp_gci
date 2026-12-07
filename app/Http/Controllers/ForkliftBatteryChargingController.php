<?php

namespace App\Http\Controllers;

use App\Exceptions\ForkliftRuleException;
use App\Exports\ForkliftBatteryChargingExport;
use App\Models\Forklift;
use App\Models\ForkliftBatteryCharging;
use App\Services\ForkliftBatteryChargingService;
use App\Services\ForkliftSessionService;
use App\Support\ProductionPeriods;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ForkliftBatteryChargingController extends Controller
{
    public function __construct(
        private readonly ForkliftBatteryChargingService $chargingService,
        private readonly ForkliftSessionService $sessionService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ForkliftBatteryCharging::class);

        $filters = $this->filters($request);
        $records = $this->chargingService->reportQuery($filters)
            ->paginate(25)
            ->withQueryString();

        $activeChargings = ForkliftBatteryCharging::query()
            ->with([
                'forklift:id,code,name,power_type,capacity_ton,status',
                'startedByOperator.user:id,name',
                'startedByUser:id,name',
            ])
            ->where('status', ForkliftBatteryCharging::STATUS_CHARGING)
            ->orderBy('started_at')
            ->get();

        $electricUnits = Forklift::query()
            ->where('power_type', Forklift::POWER_ELECTRIC)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'status']);

        $knownAreas = ForkliftBatteryCharging::query()
            ->select('charging_area')
            ->distinct()
            ->pluck('charging_area')
            ->merge(ForkliftBatteryCharging::AREAS)
            ->filter(fn ($v): bool => is_string($v) && trim($v) !== '')
            ->unique()
            ->sort()
            ->values();

        return Inertia::render('Forklift/Charging/Index', [
            'records' => $records,
            'activeChargings' => $activeChargings,
            'filters' => $filters,
            'electricUnits' => $electricUnits,
            'chargingAreas' => $knownAreas,
            'shifts' => array_keys(ProductionPeriods::SHIFTS),
            'statuses' => ForkliftBatteryCharging::STATUSES,
            'finalStatuses' => ForkliftBatteryCharging::FINAL_STATUSES,
            'sheWarningCountMonth' => ForkliftBatteryCharging::query()
                ->where('has_she_warning', true)
                ->when(
                    preg_match('/^\d{4}-\d{2}$/', $filters['month']) === 1,
                    function ($q) use ($filters): void {
                        $m = Carbon::createFromFormat('Y-m', $filters['month']);
                        $q->whereBetween('work_date', [
                            $m->copy()->startOfMonth()->toDateString(),
                            $m->copy()->endOfMonth()->toDateString(),
                        ]);
                    },
                )
                ->count(),
        ]);
    }

    public function printSheet(Request $request): View
    {
        Gate::authorize('printSheet', ForkliftBatteryCharging::class);

        $filters = $this->filters($request);
        $plantNow = $this->sessionService->plantNow();
        $timezone = $this->sessionService->plantZone();

        $month = preg_match('/^\d{4}-\d{2}$/', $filters['month']) === 1
            ? $filters['month']
            : $plantNow->format('Y-m');
        $filters['month'] = $month;

        $monthStart = Carbon::createFromFormat('Y-m', $month, $timezone)->startOfMonth();
        $daysInMonth = $monthStart->daysInMonth;

        $entries = $this->chargingService->reportQuery($filters)
            ->reorder()
            ->orderBy('work_date')
            ->orderBy('started_at')
            ->orderBy('id')
            ->get();

        $selectedUnit = $filters['forklift_id']
            ? Forklift::query()->find((int) $filters['forklift_id'])
            : null;
        $showUnitColumn = $selectedUnit === null;

        $entriesByDay = $entries->groupBy(fn (ForkliftBatteryCharging $row): int => (int) $row->work_date->day);

        $sheetRows = [];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $dayEntries = $entriesByDay->get($day);
            if ($dayEntries === null || $dayEntries->isEmpty()) {
                $sheetRows[] = [
                    'day' => $day,
                    'forklift_code' => '',
                    'shift' => '',
                    'jam_mulai' => ':',
                    'jam_selesai' => ':',
                    'initial_battery_pct' => '%',
                    'final_status' => '',
                    'socket_cable_status' => '',
                    'battery_water_status' => '',
                    'area_cleanliness_status' => '',
                    'pic_label' => '',
                ];

                continue;
            }

            foreach ($dayEntries as $idx => $entry) {
                $picStart = $entry->startedByUser?->name ?? $entry->startedByOperator?->user?->name ?? '-';
                $picEnd = $entry->finishedByUser?->name ?? $entry->finishedByOperator?->user?->name;

                $sheetRows[] = [
                    'day' => $idx === 0 ? $day : '',
                    'forklift_code' => $entry->forklift?->code ?? '-',
                    'shift' => $entry->shift,
                    'jam_mulai' => $entry->started_at?->copy()->setTimezone($timezone)->format('H:i') ?? ':',
                    'jam_selesai' => $entry->ended_at?->copy()->setTimezone($timezone)->format('H:i') ?? ':',
                    'initial_battery_pct' => $entry->initial_battery_pct.'%',
                    'final_status' => $entry->final_status ? strtoupper($entry->final_status) : ($entry->status === ForkliftBatteryCharging::STATUS_BLOCKED_SOCKET_NG ? 'NG BLOCK' : 'CHARGING'),
                    'socket_cable_status' => strtoupper($entry->socket_cable_status),
                    'battery_water_status' => strtoupper($entry->battery_water_status),
                    'area_cleanliness_status' => strtoupper($entry->area_cleanliness_status),
                    'pic_label' => $picEnd ? ($picStart.' / '.$picEnd) : $picStart,
                ];
            }
        }

        $remarksList = $entries
            ->filter(fn (ForkliftBatteryCharging $row): bool => $row->has_she_warning || $row->socket_cable_status === ForkliftBatteryCharging::CHECK_NG)
            ->map(function (ForkliftBatteryCharging $row): string {
                return sprintf(
                    '%s %s: %s',
                    $row->work_date->format('d/m'),
                    $row->forklift?->code ?? '',
                    $row->notes ?? ($row->battery_water_status === 'tambah' ? 'Tambah Air Aki' : 'Ventilasi/Area NG'),
                );
            })
            ->values()
            ->all();

        $forkliftLabel = $selectedUnit
            ? sprintf('%s - %s', $selectedUnit->code, $selectedUnit->name)
            : 'Semua Unit Forklift Elektrik';
        $uniqueAreas = $entries->pluck('charging_area')
            ->filter(fn ($v): bool => is_string($v) && trim($v) !== '')
            ->unique()
            ->values();
        $areaLabel = $filters['charging_area'] !== ''
            ? $filters['charging_area']
            : ($uniqueAreas->isNotEmpty() ? $uniqueAreas->implode(', ') : 'Semua Area Charging');

        return view('forklifts.charging-sheet', [
            'monthLabel' => $monthStart->translatedFormat('F Y'),
            'forkliftLabel' => $forkliftLabel,
            'areaLabel' => $areaLabel,
            'showUnitColumn' => $showUnitColumn,
            'sheetRows' => $sheetRows,
            'remarksList' => $remarksList,
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('export', ForkliftBatteryCharging::class);

        $filters = $this->filters($request);
        $query = $this->chargingService->reportQuery($filters);
        $timezone = $this->sessionService->plantZone();

        return Excel::download(
            new ForkliftBatteryChargingExport($query, $timezone),
            'FM-SHE-FL-01-battery-charging-'.now()->format('Ymd-His').'.xlsx',
        );
    }

    public function forceFinish(Request $request, ForkliftBatteryCharging $charging): RedirectResponse
    {
        Gate::authorize('forceFinish', $charging);

        $validated = $request->validate([
            'final_status' => ['required', 'string', Rule::in(ForkliftBatteryCharging::FINAL_STATUSES)],
            'final_battery_pct' => ['nullable', 'integer', 'min:0', 'max:100'],
            'close_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $this->chargingService->forceFinishCharging($request->user(), $charging, $validated);
        } catch (ForkliftRuleException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Sesi pengisian daya aki berhasil diselesaikan oleh supervisor.'));
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $defaultMonth = $this->sessionService->plantNow()->format('Y-m');
        $monthParam = $request->has('month')
            ? trim((string) $request->query('month', ''))
            : $defaultMonth;

        return [
            'search' => trim((string) $request->query('search', '')),
            'month' => $monthParam,
            'forklift_id' => $request->query('forklift_id', ''),
            'charging_area' => trim((string) $request->query('charging_area', '')),
            'shift' => trim((string) $request->query('shift', '')),
            'status' => trim((string) $request->query('status', '')),
            'only_warnings' => $request->boolean('only_warnings'),
        ];
    }
}
