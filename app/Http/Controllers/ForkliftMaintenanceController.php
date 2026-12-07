<?php

namespace App\Http\Controllers;

use App\Exceptions\ForkliftRuleException;
use App\Models\Forklift;
use App\Models\ForkliftMaintenanceLog;
use App\Services\ForkliftMaintenanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ForkliftMaintenanceController extends Controller
{
    public function __construct(
        private readonly ForkliftMaintenanceService $maintenanceService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ForkliftMaintenanceLog::class);

        $search = trim((string) $request->query('search', ''));
        $forkliftId = (string) $request->query('forklift_id', '');
        $status = trim((string) $request->query('status', ''));
        $severity = trim((string) $request->query('severity', ''));
        $source = trim((string) $request->query('source', ''));

        $tickets = ForkliftMaintenanceLog::query()
            ->with([
                'forklift:id,code,name,power_type,capacity_ton,status',
                'reportedByUser:id,name',
                'reportedByOperator:id,user_id,sio_number',
                'reportedByOperator.user:id,name',
                'resolvedBy:id,name',
                'inspection:id,overall_result,inspected_at',
                'usageLog:id,usage_no',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function ($sub) use ($like): void {
                    $sub->where('ticket_no', 'ilike', $like)
                        ->orWhere('description', 'ilike', $like)
                        ->orWhereHas('forklift', fn ($fq) => $fq->where('code', 'ilike', $like)->orWhere('name', 'ilike', $like));
                });
            })
            ->when($forkliftId !== '' && is_numeric($forkliftId), fn ($q) => $q->where('forklift_id', (int) $forkliftId))
            ->when(in_array($status, ForkliftMaintenanceLog::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when(in_array($severity, ForkliftMaintenanceLog::SEVERITIES, true), fn ($q) => $q->where('severity', $severity))
            ->when(in_array($source, ForkliftMaintenanceLog::SOURCES, true), fn ($q) => $q->where('source', $source))
            ->orderByRaw("CASE status WHEN 'open' THEN 1 WHEN 'in_progress' THEN 2 ELSE 3 END")
            ->orderByDesc('reported_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $maintenanceUnits = Forklift::query()
            ->where('status', Forklift::STATUS_MAINTENANCE)
            ->withCount([
                'openMaintenanceLogs as open_critical_count' => fn ($q) => $q->where('severity', ForkliftMaintenanceLog::SEVERITY_CRITICAL),
                'openMaintenanceLogs as open_minor_count' => fn ($q) => $q->where('severity', ForkliftMaintenanceLog::SEVERITY_MINOR),
            ])
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'power_type', 'capacity_ton', 'current_hour_meter', 'status']);

        return Inertia::render('Forklift/Maintenance/Index', [
            'tickets' => $tickets,
            'maintenanceUnits' => $maintenanceUnits,
            'forklifts' => Forklift::query()->orderBy('code')->get(['id', 'code', 'name', 'status', 'current_hour_meter']),
            'filters' => [
                'search' => $search,
                'forklift_id' => $forkliftId,
                'status' => $status,
                'severity' => $severity,
                'source' => $source,
            ],
            'statuses' => ForkliftMaintenanceLog::STATUSES,
            'severities' => ForkliftMaintenanceLog::SEVERITIES,
            'sources' => ForkliftMaintenanceLog::SOURCES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ForkliftMaintenanceLog::class);

        $validated = $request->validate([
            'forklift_id' => ['required', 'integer', 'exists:forklifts,id'],
            'severity' => ['required', 'string', Rule::in(ForkliftMaintenanceLog::SEVERITIES)],
            'description' => ['required', 'string', 'min:5', 'max:2000'],
            'hour_meter_at_report' => ['nullable', 'numeric', 'min:0'],
            'photos' => ['nullable', 'array', 'max:5'],
            'photos.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $forklift = Forklift::query()->findOrFail((int) $validated['forklift_id']);

        try {
            $this->maintenanceService->openTicket($request->user(), $forklift, $validated);
        } catch (ForkliftRuleException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Tiket maintenance forklift berhasil dibuat.'));
    }

    public function startRepair(Request $request, ForkliftMaintenanceLog $maintenanceLog): RedirectResponse
    {
        Gate::authorize('maintain', $maintenanceLog);

        try {
            $this->maintenanceService->startRepair($request->user(), $maintenanceLog);
        } catch (ForkliftRuleException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Status perbaikan dimulai (In Progress).'));
    }

    public function resolve(Request $request, ForkliftMaintenanceLog $maintenanceLog): RedirectResponse
    {
        Gate::authorize('maintain', $maintenanceLog);

        $validated = $request->validate([
            'resolution_notes' => ['required', 'string', 'min:5', 'max:2000'],
            'resolution_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'release_forklift' => ['nullable', 'boolean'],
        ]);

        try {
            $this->maintenanceService->resolveTicket($request->user(), $maintenanceLog, [
                'resolution_notes' => $validated['resolution_notes'],
                'resolution_photo' => $request->file('resolution_photo'),
                'release_forklift' => (bool) ($validated['release_forklift'] ?? false),
            ]);
        } catch (ForkliftRuleException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Tiket maintenance berhasil diselesaikan.'));
    }

    public function releaseForklift(Request $request, Forklift $forklift): RedirectResponse
    {
        Gate::authorize('releaseFromMaintenance', $forklift);

        try {
            $this->maintenanceService->releaseForkliftToAvailable($request->user(), $forklift);
        } catch (ForkliftRuleException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Unit :code kembali tersedia (Available).', ['code' => $forklift->code]));
    }
}
