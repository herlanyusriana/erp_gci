<?php

namespace App\Http\Controllers;

use App\Events\MaterialIssueFifoOverrideUpdated;
use App\Models\ConfigMaster;
use App\Models\MaterialIssue;
use App\Models\MaterialIssueFifoOverride;
use App\Models\Part;
use App\Services\MaterialIssueFifoService;
use App\Services\MaterialIssueSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Issue Out Monitoring — **satu baris per Work Order**.
 *
 * Satu WO bisa punya beberapa slip (release per material, issue susulan OPP).
 * Ringkasan per WO berisi akumulasi material, rasio issued/required, dan tanggal
 * pengeluaran terakhir. Detail per slip dibuka lewat modal.
 */
class MaterialIssueController extends Controller
{
    public function __construct(private MaterialIssueSummaryService $summaryService) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', MaterialIssue::class);

        $today = now((string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta'))->toDateString();
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);
        $filters = array_merge([
            'date_from' => $today,
            'date_to' => $today,
        ], $validated);

        $rows = $this->attachModelsToRows($this->summaryService->byWorkOrder(
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null,
            $filters['search'] ?? null,
        ));

        $summary = [
            'work_order_count' => count($rows),
            'slip_count' => array_sum(array_column($rows, 'slip_count')),
            'tag_count' => collect($rows)->sum(fn (array $row): int => count($row['materials'])),
        ];

        $fifoService = app(MaterialIssueFifoService::class);
        $overrides = MaterialIssueFifoOverride::query()
            ->with([
                'workOrder:id,wo_no,part_id',
                'workOrder.part:id,part_number,part_name,model',
                'part:id,part_number,part_name,model',
                'requester:id,name',
                'decider:id,name',
            ])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (MaterialIssueFifoOverride $override): array => $fifoService->serializeOverride($override))
            ->values()
            ->all();

        $pendingOverrideCount = MaterialIssueFifoOverride::query()
            ->where('status', MaterialIssueFifoOverride::STATUS_PENDING)
            ->count();

        return Inertia::render('Outgoing/MaterialIssue/Index', [
            'rows' => $rows,
            'filters' => $filters,
            'summary' => $summary,
            'overrides' => $overrides,
            'pendingOverrideCount' => $pendingOverrideCount,
            'canApproveOverrides' => $request->user()?->hasPermission('stock.issue_approve') ?? false,
        ]);
    }

    public function approveOverride(Request $request, MaterialIssueFifoOverride $override): RedirectResponse
    {
        return $this->decideOverride($request, $override, MaterialIssueFifoOverride::STATUS_APPROVED);
    }

    public function rejectOverride(Request $request, MaterialIssueFifoOverride $override): RedirectResponse
    {
        return $this->decideOverride($request, $override, MaterialIssueFifoOverride::STATUS_REJECTED);
    }

    private function decideOverride(Request $request, MaterialIssueFifoOverride $override, string $decision): RedirectResponse
    {
        Gate::authorize('decide', $override);

        $data = $request->validate([
            'decision_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $notes = isset($data['decision_notes']) && trim((string) $data['decision_notes']) !== ''
            ? trim((string) $data['decision_notes'])
            : null;
        $actorId = $request->user()?->id;

        $processed = DB::transaction(function () use ($override, $decision, $notes, $actorId): bool {
            /** @var MaterialIssueFifoOverride $locked */
            $locked = MaterialIssueFifoOverride::query()->lockForUpdate()->findOrFail($override->id);
            if ($locked->status !== MaterialIssueFifoOverride::STATUS_PENDING) {
                return false;
            }

            $locked->update([
                'status' => $decision,
                'decided_by' => $actorId,
                'decided_at' => now(),
                'decision_notes' => $notes,
            ]);

            MaterialIssueFifoOverrideUpdated::dispatch(
                app(MaterialIssueFifoService::class)->serializeOverride($locked->fresh()),
            );

            return true;
        });

        if (! $processed) {
            return back()->with('error', __('Pengajuan override FIFO sudah diproses sebelumnya.'));
        }

        $message = $decision === MaterialIssueFifoOverride::STATUS_APPROVED
            ? __('Penggunaan invoice di luar FIFO disetujui.')
            : __('Pengajuan invoice di luar FIFO ditolak.');

        return back()->with('success', $message);
    }

    /** Satu baris ringkasan WO untuk penyegaran realtime. */
    public function row(Request $request, int $workOrder): JsonResponse
    {
        Gate::authorize('viewAny', MaterialIssue::class);

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $row = $this->summaryService->rowForWorkOrder(
            $workOrder,
            $validated['date_from'] ?? null,
            $validated['date_to'] ?? null,
        );

        return response()->json([
            'ok' => true,
            'data' => $row !== null ? $this->attachModelsToRows([$row])[0] : null,
        ]);
    }

    /** Detail slip per WO untuk modal (dipanggil lewat JSON). */
    public function detail(Request $request, int $workOrder): JsonResponse
    {
        Gate::authorize('viewAny', MaterialIssue::class);

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return response()->json([
            'ok' => true,
            'data' => $this->attachModelsToDetails($this->summaryService->detailsForWorkOrder(
                $workOrder,
                $validated['date_from'] ?? null,
                $validated['date_to'] ?? null,
            )),
        ]);
    }

    public function show(MaterialIssue $materialIssue): Response
    {
        Gate::authorize('view', $materialIssue);

        $materialIssue->load([
            'workOrder.part',
            'issuer:id,name',
            'items.part:id,part_number,part_name,model',
            'items.workOrderItem:id,child_part_name,uom_rm',
        ]);

        return Inertia::render('Outgoing/MaterialIssue/Show', [
            'issue' => $materialIssue,
        ]);
    }

    public function print(MaterialIssue $materialIssue)
    {
        Gate::authorize('view', $materialIssue);

        $materialIssue->load([
            'workOrder.part',
            'issuer:id,name',
            'items.part:id,part_number,part_name,model',
            'items.workOrderItem:id,child_part_name,uom_rm,qty_required',
        ]);

        return view('material-issues.print', [
            'issue' => $materialIssue,
            'companyName' => ConfigMaster::getValue('SYSTEM', 'company_name', 'PT Geum Cheon Indo'),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function attachModelsToRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $woIds = array_values(array_unique(array_column($rows, 'work_order_id')));
        $fgModels = DB::table('work_orders')
            ->leftJoin('parts', 'parts.id', '=', 'work_orders.part_id')
            ->whereIn('work_orders.id', $woIds)
            ->pluck('parts.model', 'work_orders.id');

        $partIds = collect($rows)
            ->flatMap(fn (array $row) => array_column($row['materials'] ?? [], 'part_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $partModels = $partIds === []
            ? collect()
            : Part::query()->whereIn('id', $partIds)->pluck('model', 'id');

        return array_map(function (array $row) use ($fgModels, $partModels): array {
            $row['fg_model'] = $fgModels[$row['work_order_id']] ?? null;
            $row['materials'] = array_map(function (array $material) use ($partModels): array {
                $material['model'] = $partModels[$material['part_id']] ?? null;

                return $material;
            }, $row['materials'] ?? []);

            return $row;
        }, $rows);
    }

    /**
     * @param  list<array<string, mixed>>  $details
     * @return list<array<string, mixed>>
     */
    private function attachModelsToDetails(array $details): array
    {
        if ($details === []) {
            return [];
        }

        $partIds = array_values(array_unique(array_filter(array_column($details, 'part_id'))));
        $partModels = $partIds === []
            ? collect()
            : Part::query()->whereIn('id', $partIds)->pluck('model', 'id');

        return array_map(function (array $detail) use ($partModels): array {
            $detail['model'] = $partModels[$detail['part_id']] ?? null;

            return $detail;
        }, $details);
    }
}
