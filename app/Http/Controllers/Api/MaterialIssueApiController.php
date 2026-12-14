<?php

namespace App\Http\Controllers\Api;

use App\Events\MaterialIssueFifoOverrideUpdated;
use App\Http\Controllers\Controller;
use App\Models\ConfigMaster;
use App\Models\Machine;
use App\Models\MachineDowntime;
use App\Models\MaterialIssueFifoOverride;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Services\DailyScheduleService;
use App\Services\MaterialIssueBundleService;
use App\Services\MaterialIssueFifoService;
use App\Services\ProductionReceiptService;
use App\Services\ProductionResultService;
use App\Services\ProductionSessionService;
use App\Services\ProductionWipReceiptService;
use App\Services\ReceiveMaterialService;
use App\Services\ReleaseContextService;
use App\Services\WipIdentityService;
use App\Services\WoService;
use App\Support\ProductionPeriods;
use App\Support\UomCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * API mobile "issue out to production" — release WO lewat scan label.
 * Online-only; submit bersifat atomik + idempotent.
 */
class MaterialIssueApiController extends Controller
{
    public function __construct(
        private WoService $woService,
        private ProductionResultService $resultService,
        private ReceiveMaterialService $stockService,
        private ReleaseContextService $releaseContextService,
        private DailyScheduleService $schedule,
        private WipIdentityService $wipIdentity,
        private ProductionSessionService $sessionService,
        private MaterialIssueBundleService $bundleService,
        private ProductionReceiptService $receiptService,
    ) {}

    /**
     * Daftar WO yang dijadwalkan pada tanggal pabrik berjalan.
     *
     * Kolom Production Plan yang dibaca bergeser sesuai jarak tanggal:
     * `target_d` pada `plan_date`, `target_d1` sehari sesudahnya, `target_d2` dua
     * hari sesudahnya. Qty hari itu diambil dari nilai terbesar antar baris mesin.
     */
    public function workOrders(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', WorkOrder::class);

        $today = $this->schedule->plantToday();
        $waiting = $this->schedule->waitingForPlan($today);

        $page = WorkOrder::query()
            ->with(['part:id,part_number,part_name,model,uom_id', 'part.uom:id,code'])
            ->joinSub($this->schedule->scheduledQuantities($today), 'schedule', 'schedule.work_order_id', '=', 'work_orders.id')
            ->leftJoinSub($this->schedule->issuedQuantities(), 'issued', 'issued.work_order_id', '=', 'work_orders.id')
            ->whereIn('work_orders.status', ['planned', 'in_progress'])
            ->when($request->input('status'), fn ($q, $status) => $q->where('work_orders.status', $status))
            ->when($request->input('search'), function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    $q->where('work_orders.wo_no', 'ilike', "%{$search}%")
                        ->orWhereHas('part', fn ($p) => $p->where('part_number', 'ilike', "%{$search}%"));
                });
            })
            ->orderByRaw('schedule.step_sequence ASC NULLS LAST')
            ->orderBy('work_orders.wo_no')
            ->select('work_orders.*')
            ->selectRaw('schedule.planned_qty AS schedule_planned_qty')
            ->selectRaw('schedule.plan_date AS schedule_plan_date')
            ->selectRaw('COALESCE(issued.issued_qty, 0) AS issued_total')
            // Kelengkapan material dihitung per item, bukan dari planned - issued
            // yang mencampur satuan FG (pcs) dengan satuan material (KGM/SHEET).
            ->selectRaw('NOT EXISTS (
                SELECT 1 FROM work_order_items woi
                WHERE woi.work_order_id = work_orders.id
                  AND woi.child_part_id IS NOT NULL
                  AND NOT EXISTS (
                      SELECT 1 FROM work_order_items sib
                      WHERE sib.work_order_id = woi.work_order_id
                        AND sib.parent_part_id = woi.child_part_id
                        AND UPPER(COALESCE(sib.source, \'\')) <> \'SUBCON\'
                  )
                  AND woi.qty_required > GREATEST(0, COALESCE((
                      SELECT SUM(mii.qty) FROM material_issue_items mii
                      JOIN material_issues mi ON mi.id = mii.material_issue_id
                      WHERE mi.status = \'posted\' AND mii.work_order_item_id = woi.id
                  ), 0) - COALESCE((
                      SELECT SUM(COALESCE(mr.received_qty, mr.qty)) FROM material_returns mr
                      WHERE mr.work_order_item_id = woi.id
                        AND mr.deleted_at IS NULL
                        AND mr.status <> \'cancelled\'
                        AND (mr.replacement_requested = true OR mr.status IN (\'received_ok\', \'received_ng\'))
                  ), 0)) + 1e-9
            ) AS material_complete')
            ->selectRaw('COALESCE((
                SELECT SUM(GREATEST(0, mr.qty - mr.replacement_fulfilled_qty))
                FROM material_returns mr
                WHERE mr.work_order_id = work_orders.id
                  AND mr.deleted_at IS NULL
                  AND mr.status <> \'cancelled\'
                  AND mr.replacement_requested = true
            ), 0) AS ng_replacement_qty')
            ->paginate(min(max((int) $request->input('per_page', 200), 1), 500));

        return response()->json([
            'ok' => true,
            'data' => collect($page->items())->map(function (WorkOrder $wo) {
                $planned = round((float) $wo->schedule_planned_qty, 4);
                $issued = round((float) $wo->issued_total, 4);
                $materialComplete = (bool) $wo->material_complete;
                $machineSurplusQty = 0.0;
                $canReleaseWithMachineStock = false;
                $machineSurplusItems = [];

                if (! $materialComplete) {
                    $ctxItems = $this->releaseContextService->forWorkOrder($wo);
                    $ms = $this->releaseContextService->machineStockSummary($wo, $ctxItems);
                    $machineSurplusQty = $ms['machine_surplus_qty'];
                    $canReleaseWithMachineStock = $ms['can_release_with_machine_stock'];
                    $machineSurplusItems = $ms['machine_surplus_items'];

                    // Jika WO sudah in_progress dan seluruh kebutuhan utama sudah
                    // tertutup oleh issued + stok sisa di mesin, tandai selesai agar
                    // tidak terus muncul meminta material di Tugas Gudang.
                    $nonAux = collect($ctxItems)->reject(fn (array $r): bool => (bool) ($r['is_auxiliary'] ?? false));
                    if ($wo->status === 'in_progress'
                        && $nonAux->isNotEmpty()
                        && $nonAux->every(fn (array $r): bool => (float) ($r['remaining'] ?? 0) <= 1e-9)) {
                        $materialComplete = true;
                    }
                }

                return [
                    'id' => $wo->id,
                    'wo_no' => $wo->wo_no,
                    'status' => $wo->status,
                    'qty' => (float) $wo->qty,
                    'uom' => $wo->part?->uom?->code ?? 'PCS',
                    'planned_date' => $wo->planned_date?->toDateString(),
                    'plan_date' => $wo->schedule_plan_date,
                    'planned_qty' => $planned,
                    'issued_qty' => $issued,
                    'remaining_qty' => round(max(0.0, $planned - $issued), 4),
                    'material_complete' => $materialComplete,
                    'machine_surplus_qty' => $machineSurplusQty,
                    'can_release_with_machine_stock' => $canReleaseWithMachineStock,
                    'machine_surplus_items' => $machineSurplusItems,
                    'ng_replacement_qty' => round((float) ($wo->ng_replacement_qty ?? 0), 4),
                    'has_ng_replacement' => ((float) ($wo->ng_replacement_qty ?? 0)) > 1e-6,
                    'part' => $wo->part ? [
                        'id' => $wo->part->id,
                        'part_number' => $wo->part->part_number,
                        'part_name' => $wo->part->part_name,
                        'model' => $wo->part->model,
                    ] : null,
                ];
            })->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'waiting_for_plan' => $waiting->count(),
                'waiting_work_orders' => $waiting->map(fn (WorkOrder $wo) => [
                    'id' => $wo->id,
                    'wo_no' => $wo->wo_no,
                    'qty' => (float) $wo->qty,
                    'status' => $wo->status,
                    'part' => $wo->part ? [
                        'part_number' => $wo->part->part_number,
                        'part_name' => $wo->part->part_name,
                        'model' => $wo->part->model,
                    ] : null,
                ])->values()->all(),
            ],
        ]);
    }

    /**
     * Kebutuhan material per item + rekomendasi tag FIFO untuk di-scan.
     */
    public function releaseContext(WorkOrder $workOrder): JsonResponse
    {
        Gate::authorize('issue', $workOrder);

        $workOrder->load(['part:id,part_number,part_name,model']);
        $wip = $this->releaseContextService->wipSummary($workOrder);
        $items = $this->releaseContextService->items($workOrder);
        $machineStock = $this->releaseContextService->machineStockSummary($workOrder, $items);

        return response()->json([
            'ok' => true,
            'data' => [
                'work_order' => [
                    'id' => $workOrder->id,
                    'wo_no' => $workOrder->wo_no,
                    'status' => $workOrder->status,
                    'qty' => (float) $workOrder->qty,
                    'wip_available_qty' => $wip['wip_available_qty'],
                    'can_release_with_wip' => $wip['can_release_with_wip'],
                    'wip_stocks' => $wip['wip_stocks'],
                    'machine_surplus_qty' => $machineStock['machine_surplus_qty'],
                    'machine_surplus_packings' => $machineStock['machine_surplus_packings'],
                    'machine_surplus_items' => $machineStock['machine_surplus_items'],
                    'can_release_with_machine_stock' => $machineStock['can_release_with_machine_stock'],
                    'part' => $workOrder->part ? [
                        'id' => $workOrder->part->id,
                        'part_number' => $workOrder->part->part_number,
                        'part_name' => $workOrder->part->part_name,
                        'model' => $workOrder->part->model,
                    ] : null,
                ],
                'items' => $items,
            ],
        ]);
    }

    /**
     * Resolve satu tag hasil scan → info part & stok tersedia.
     */
    public function resolveTag(Request $request): JsonResponse
    {
        // Resolusi tag mengungkap stok, harga, invoice, dan supplier — batasi ke
        // peran yang memang menjalankan alur issue material, sama dengan
        // penjaga rute issue-plan.
        abort_unless(
            $request->user()?->hasAnyPermission(['stock.issue', 'production.update', 'work_order.update']) ?? false,
            403,
            __('Tidak berwenang mengakses data stok.'),
        );

        $data = $request->validate([
            'tag' => ['required', 'string', 'max:255'],
            'part_id' => ['nullable', 'integer', 'exists:parts,id'],
            'receive_id' => ['nullable', 'integer'],
            'part_stock_id' => ['nullable', 'integer'],
        ]);

        $candidates = PartStock::query()
            ->usable()
            ->with(['part:id,part_number,part_name,model', 'receive.arrivalItem.arrival.supplier:id,supplier_name'])
            ->whereRaw('LOWER(COALESCE(tag, \'\')) = ?', [mb_strtolower(trim($data['tag']))])
            ->where('qty', '>', 0)
            ->when(isset($data['part_id']), fn ($q) => $q->where('part_id', (int) $data['part_id']))
            ->when(isset($data['receive_id']), fn ($q) => $q->where('receive_id', (int) $data['receive_id']))
            ->when(isset($data['part_stock_id']), fn ($q) => $q->where('id', (int) $data['part_stock_id']))
            ->orderByRaw('received_at ASC NULLS LAST')
            ->orderBy('id')
            ->get();

        // Nomor tag tidak unik antar part (mis. tag 16 dipakai dua substitusi).
        // Menebak satu baris bisa membooking part yang salah, jadi tag yang
        // ambigu dikembalikan sebagai kandidat untuk dipilih operator.
        $booked = $this->stockService->bookedQtyByStock($candidates->pluck('id')->all());

        $available = $candidates
            ->filter(fn (PartStock $stock): bool => (float) $stock->qty - ($booked[$stock->id] ?? 0) > 1e-9)
            ->values();

        if ($available->isEmpty()) {
            return response()->json([
                'ok' => false,
                'message' => __('Tag tidak ditemukan atau stok habis.'),
            ], 404);
        }

        if ($available->count() > 1) {
            return response()->json([
                'ok' => false,
                'message' => __('Tag ini dipakai beberapa part. Pilih part yang benar.'),
                'candidates' => $available->map(function (PartStock $stock) use ($booked): array {
                    $part = $stock->part;
                    $stockBooked = (float) ($booked[$stock->id] ?? 0);

                    return [
                        'part_stock_id' => (int) $stock->id,
                        'receive_id' => $stock->receive_id !== null ? (int) $stock->receive_id : null,
                        'part_id' => (int) $stock->part_id,
                        'part_number' => $part?->part_number,
                        'part_name' => $part?->part_name,
                        'model' => $part?->model,
                        'qty' => (float) $stock->qty,
                        'available_qty' => max(0.0, (float) $stock->qty - $stockBooked),
                        'uom' => UomCatalog::canonical((string) $stock->qty_unit),
                        'tag' => $stock->tag,
                        'invoice' => $stock->receive?->invoice_no,
                        'supplier' => $stock->receive?->arrivalItem?->arrival?->supplier?->supplier_name,
                    ];
                })->all(),
            ], 409);
        }

        $stock = $available->first();
        $stockBooked = (float) ($booked[$stock->id] ?? 0);

        $part = $stock->part;
        $receive = $stock->receive;

        return response()->json([
            'ok' => true,
            'data' => [
                'part_stock_id' => (int) $stock->id,
                'receive_id' => $stock->receive_id !== null ? (int) $stock->receive_id : null,
                'tag' => $stock->tag,
                'part_id' => (int) $stock->part_id,
                'part_number' => $part?->part_number,
                'part_name' => $part?->part_name,
                'model' => $part?->model,
                'qty' => (float) $stock->qty,
                'booked' => $stockBooked,
                'available_qty' => max(0.0, (float) $stock->qty - $stockBooked),
                'uom' => UomCatalog::canonical((string) $stock->qty_unit),
                'price' => $stock->price !== null ? (float) $stock->price : null,
                'invoice' => $receive?->invoice_no,
                'supplier' => $receive?->arrivalItem?->arrival?->supplier?->supplier_name,
                // Rak yang tercatat saat penerimaan; APK memakainya untuk
                // memperingatkan bila operator memindai rak yang berbeda.
                'location_code' => $receive?->location_code,
                'received_at' => $stock->received_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Rencana issue satu tag: daftar bundle, packing qty per bundle, kebutuhan
     * bersih item WO, dan bundle yang otomatis dicentang.
     *
     * Dipanggil tepat setelah operator memindai tag material.
     */
    public function issuePlan(Request $request, WorkOrder $workOrder, WorkOrderItem $item): JsonResponse
    {
        Gate::authorize('issue', $workOrder);

        abort_unless((int) $item->work_order_id === (int) $workOrder->id, 404);

        $data = $request->validate([
            'tag' => ['nullable', 'string', 'max:255'],
            'part_stock_id' => ['nullable', 'integer', 'exists:part_stocks,id'],
        ]);

        $item->loadMissing(['childPart', 'allocations']);

        if (! empty($data['part_stock_id'])) {
            $plan = $this->bundleService->forStock($item, $workOrder, (int) $data['part_stock_id']);

            if ($plan === null) {
                return response()->json([
                    'ok' => false,
                    'message' => __('Tag tidak ditemukan atau bukan material untuk item ini.'),
                ], 404);
            }
        } else {
            $plan = $this->bundleService->forTag($item, $workOrder, (string) $data['tag']);
        }

        return response()->json(['ok' => true, 'data' => $plan]);
    }

    /**
     * Sisa qty yang boleh di-issue untuk satu item WO (dipakai layar bundle
     * untuk memperingatkan kelebihan sebelum Confirm).
     */
    public function issueRemaining(WorkOrder $workOrder, WorkOrderItem $item): JsonResponse
    {
        Gate::authorize('issue', $workOrder);

        abort_unless((int) $item->work_order_id === (int) $workOrder->id, 404);

        $item->loadMissing(['childPart', 'allocations']);

        return response()->json([
            'ok' => true,
            'data' => $this->bundleService->netRequirement($item, $workOrder),
        ]);
    }

    /**
     * Resolve QR label MESIN hasil scan → info mesin + step yang bisa dilaporkan.
     */
    public function resolveMachine(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', WorkOrder::class);

        $data = $request->validate([
            'machine_code' => ['nullable', 'string', 'max:80'],
            'machine_id' => ['nullable', 'integer', 'exists:machines,id'],
        ]);

        $machineId = $data['machine_id'] ?? null;
        $machineCode = trim((string) ($data['machine_code'] ?? ''));

        if ($machineId === null && $machineCode === '') {
            return response()->json([
                'ok' => false,
                'message' => __('Mesin tidak ditemukan.'),
            ], 404);
        }

        $machine = Machine::query()
            ->when($machineId !== null, fn ($q) => $q->whereKey($machineId))
            ->when($machineId === null && $machineCode !== '', fn ($q) => $q->whereRaw('LOWER(machine_code) = ?', [mb_strtolower($machineCode)]))
            ->where('is_active', true)
            ->first();

        if ($machine === null) {
            return response()->json([
                'ok' => false,
                'message' => __('Mesin tidak ditemukan.'),
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'data' => [
                'id' => (int) $machine->id,
                'machine_code' => $machine->machine_code,
                'machine_name' => $machine->machine_name,
                'pending_receipts' => $this->receiptService->pendingForMachine($machine),
                'pending_wip_receipts' => app(ProductionWipReceiptService::class)->pendingForMachine($machine),
            ],
        ]);
    }

    /**
     * Konteks sesi produksi di sebuah mesin: shift berjalan, periode yang boleh
     * dilaporkan, dan part hasil dari Production Plan.
     */
    public function productionSession(Request $request, Machine $machine): JsonResponse
    {
        Gate::authorize('viewAny', WorkOrder::class);

        if (! $machine->is_active) {
            return response()->json([
                'ok' => false,
                'message' => __('Mesin tidak aktif.'),
            ], 404);
        }

        $data = $request->validate([
            'shift' => ['nullable', 'string', 'in:1,2,3'],
        ]);

        return response()->json([
            'ok' => true,
            'data' => $this->sessionService->context($machine, $data['shift'] ?? null),
        ]);
    }

    /**
     * Catat kejadian QDC atau Downtime mesin dari rentang jam mulai-selesai.
     */
    public function storeDowntime(Request $request, Machine $machine): JsonResponse
    {
        Gate::authorize('viewAny', WorkOrder::class);

        if (! $machine->is_active) {
            return response()->json([
                'ok' => false,
                'message' => __('Mesin tidak aktif.'),
            ], 404);
        }

        $data = $request->validate([
            'shift' => ['nullable', 'string', 'in:1,2,3'],
            'category' => ['required', 'string', Rule::in(MachineDowntime::CATEGORIES)],
            'reason' => ['nullable', 'string', Rule::in(MachineDowntime::REASONS)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'work_order_id' => ['nullable', 'integer', 'exists:work_orders,id'],
            'part_id' => ['nullable', 'integer', 'exists:parts,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'operator_name' => ['nullable', 'string', 'max:120'],
        ]);

        $zone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta');
        $nowLocal = $this->sessionService->plantNow();
        $shift = $data['shift'] ?? $this->sessionService->currentShift($nowLocal);

        $duration = MachineDowntime::calculateDurationMinutes(
            (string) $data['start_time'],
            (string) $data['end_time'],
            (string) $shift,
        );

        if ($duration <= 0 || $duration > 480) {
            throw ValidationException::withMessages([
                'end_time' => __('Jam selesai harus setelah jam mulai dalam shift yang dipilih.'),
            ]);
        }

        $sessionDate = ProductionPeriods::sessionDate((string) $shift, now(), $zone)?->toDateString()
            ?? $nowLocal->toDateString();

        $reason = $data['category'] === MachineDowntime::CATEGORY_QDC
            ? 'qdc'
            : ($data['reason'] ?? 'other');

        $operatorName = isset($data['operator_name']) && trim((string) $data['operator_name']) !== ''
            ? trim((string) $data['operator_name'])
            : null;

        $downtime = MachineDowntime::create([
            'machine_id' => $machine->id,
            'work_order_id' => $data['work_order_id'] ?? null,
            'part_id' => $data['part_id'] ?? null,
            'downtime_date' => $sessionDate,
            'shift' => (string) $shift,
            'category' => $data['category'],
            'reason' => $reason,
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'duration_minutes' => $duration,
            'notes' => $data['notes'] ?? null,
            'reported_by' => $request->user()?->id,
            'operator_name' => $operatorName,
        ]);

        return response()->json([
            'ok' => true,
            'message' => __('Catatan QDC / Downtime tersimpan.'),
            'data' => [
                'id' => (int) $downtime->id,
                'category' => (string) $downtime->category,
                'reason' => (string) $downtime->reason,
                'start_time' => substr((string) $downtime->start_time, 0, 5),
                'end_time' => substr((string) $downtime->end_time, 0, 5),
                'duration_minutes' => (int) $downtime->duration_minutes,
                'notes' => $downtime->notes,
                'operator_name' => $downtime->operator_name,
                'work_order_id' => $downtime->work_order_id !== null ? (int) $downtime->work_order_id : null,
                'part_id' => $downtime->part_id !== null ? (int) $downtime->part_id : null,
            ],
        ]);
    }

    /**
     * Hapus catatan QDC / Downtime mesin.
     */
    public function destroyDowntime(Request $request, Machine $machine, MachineDowntime $downtime): JsonResponse
    {
        Gate::authorize('viewAny', WorkOrder::class);

        abort_if((int) $downtime->machine_id !== (int) $machine->id, 404);

        $downtime->delete();

        return response()->json([
            'ok' => true,
            'message' => __('Catatan QDC / Downtime dihapus.'),
        ]);
    }

    /**
     * Kandidat WO yang menyediakan WIP berstok untuk sebuah part.
     *
     * Dipakai APK sebagai pengaman FIFO: bila hanya satu kandidat, konsumsi
     * berjalan otomatis; bila lebih dari satu, operator harus memilih WO.
     */
    public function wipCandidates(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', WorkOrder::class);

        $data = $request->validate([
            'part_id' => ['required', 'integer', 'exists:parts,id'],
        ]);

        $candidates = $this->wipIdentity->candidatesForPart((int) $data['part_id']);

        return response()->json([
            'ok' => true,
            'data' => [
                'candidates' => $candidates,
                'is_ambiguous' => count($candidates) > 1,
            ],
        ]);
    }

    /**
     * Step yang bisa dilaporkan + progres (mode WIP per proses).
     */
    public function resultContext(WorkOrder $workOrder): JsonResponse
    {
        Gate::authorize('update', $workOrder);

        if ($workOrder->status !== 'in_progress') {
            return response()->json([
                'ok' => false,
                'message' => __('WO belum di-release.'),
            ], 422);
        }

        $workOrder->load(['part:id,part_number,part_name,model,uom_id', 'part.uom:id,code']);

        // Status label per part hasil: dipakai APK untuk menandai WIP yang
        // labelnya belum diantar ke mesin (peringatan, bukan blokir).
        $labelStatus = $workOrder->results()
            ->selectRaw("parent_part_id, MIN(CASE WHEN label_status = 'delivered' THEN 1 ELSE 0 END) AS all_delivered")
            ->whereNotNull('period_start')
            ->groupBy('parent_part_id')
            ->pluck('all_delivered', 'parent_part_id');

        $produced = $workOrder->results()
            ->selectRaw('parent_part_id, SUM(qty_good) AS good, SUM(qty_reject) AS reject')
            ->groupBy('parent_part_id')
            ->get()
            ->keyBy('parent_part_id');

        $items = $workOrder->items()
            ->with([
                'parentPart:id,part_number,part_name,model',
                'parentPart.partType:id,code',
                'process:id,process_name',
                'machine:id,machine_code,machine_name',
            ])
            ->get();

        $steps = $items
            ->groupBy('parent_part_id')
            ->map(function ($rows, $parentId) use ($workOrder, $produced, $labelStatus) {
                $first = $rows->sortBy(fn ($r) => [$r->sequence ?? 0, $r->id])->first();
                $done = $produced[$parentId] ?? null;

                return [
                    'parent_part_id' => (int) $parentId,
                    'part_number' => $first->parentPart?->part_number,
                    'part_name' => $first->parentPart?->part_name,
                    'model' => $first->parentPart?->model,
                    'part_type' => strtoupper((string) $first->parentPart?->partType?->code),
                    'process' => $first->process?->process_name,
                    'machine' => $first->machine?->machine_name,
                    'sequence' => $first->sequence,
                    'target_qty' => (float) $workOrder->qty,
                    'produced_qty' => (float) ($done->good ?? 0),
                    'reject_qty' => (float) ($done->reject ?? 0),
                    'uom' => $first->parent_uom ?: ($workOrder->part?->uom?->code ?? 'PCS'),
                    'label_delivered' => $labelStatus->has($parentId)
                        ? (bool) $labelStatus[$parentId]
                        : null,
                ];
            })
            ->sortBy(fn ($s) => [$s['sequence'] ?? 0, $s['parent_part_id']])
            ->values();

        return response()->json([
            'ok' => true,
            'data' => [
                'work_order' => [
                    'id' => $workOrder->id,
                    'wo_no' => $workOrder->wo_no,
                    'qty' => (float) $workOrder->qty,
                    'uom' => $workOrder->part?->uom?->code ?? 'PCS',
                    'status' => $workOrder->status,
                    'part' => $workOrder->part ? [
                        'id' => $workOrder->part->id,
                        'part_number' => $workOrder->part->part_number,
                        'part_name' => $workOrder->part->part_name,
                        'model' => $workOrder->part->model,
                    ] : null,
                ],
                'steps' => $steps,
            ],
        ]);
    }

    /**
     * Submit hasil produksi satu step (WIP per proses).
     */
    public function storeResult(Request $request, WorkOrder $workOrder): JsonResponse
    {
        Gate::authorize('update', $workOrder);

        $data = $request->validate([
            'parent_part_id' => ['required', 'integer', 'exists:parts,id'],
            // 0 sah bila seluruh hasil reject; service menolak bila keduanya 0.
            'qty_good' => ['required', 'numeric', 'min:0'],
            'qty_reject' => ['nullable', 'numeric', 'min:0'],
            'result_date' => ['nullable', 'date'],
            'shift' => ['nullable', 'string', 'max:20'],
            'period_start' => ['nullable', 'date_format:H:i', 'required_with:period_end'],
            // `after:period_start` tidak dipakai: shift 3 melewati tengah malam,
            // sehingga 00:30 sah sebagai akhir dari periode 23:30. Urutan jam
            // divalidasi setelah shift diketahui (lihat di bawah).
            'period_end' => ['nullable', 'date_format:H:i', 'required_with:period_start'],
            'machine_id' => ['nullable', 'integer', 'exists:machines,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'operator_name' => ['nullable', 'string', 'max:120'],
            'is_rollover' => ['nullable', 'boolean'],
            // Opsional: form web belum mengirim key. APK wajib mengirimnya.
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);

        // Periode tidak boleh berada di masa depan: laporan hanya untuk jam yang
        // sudah terjadi. Baris tanpa periode (data lama) tidak terkena aturan ini.
        if (! empty($data['period_start']) && ! empty($data['period_end'])) {
            $zone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta');
            $shift = isset($data['shift']) && array_key_exists((string) $data['shift'], ProductionPeriods::SHIFTS)
                ? (string) $data['shift']
                : null;

            $start = substr((string) $data['period_start'], 0, 5);
            $end = substr((string) $data['period_end'], 0, 5);
            $sessionDay = $shift !== null ? ProductionPeriods::sessionDate($shift, now(), $zone) : null;
            $crossesMidnight = $shift !== null && ProductionPeriods::crossesMidnight($shift, $sessionDay);
            $ordered = ($crossesMidnight || $end === '00:00') ? $start !== $end : strcmp($end, $start) > 0;

            if (! $ordered) {
                throw ValidationException::withMessages([
                    'period_end' => __('period end harus berupa tanggal setelah period start.'),
                ]);
            }

            // Shift 3 melewati tengah malam, jadi jam periode dinihari berada di
            // hari berikutnya dan tidak boleh dinilai dengan tanggal hari ini.
            if ($shift !== null) {
                $ended = ProductionPeriods::hasEnded($shift, $data['period_end'], now(), $zone);
            } else {
                $nowLocal = now()->setTimezone($zone);
                $ended = $nowLocal->gte($nowLocal->copy()->setTimeFromTimeString($data['period_end']));
            }

            if (! $ended) {
                throw ValidationException::withMessages([
                    'period_start' => __('Periode ini belum terjadi.'),
                ]);
            }
        }

        $result = $this->resultService->report(
            $workOrder,
            (int) $data['parent_part_id'],
            $data,
            (int) $request->user()->id,
        );

        // Cari step berikutnya berdasarkan sequence.
        $currentSeq = $workOrder->items()
            ->where('parent_part_id', $data['parent_part_id'])
            ->min('sequence') ?? 0;

        $nextStep = $workOrder->items()
            ->with(['parentPart:id,part_number,part_name,model', 'process:id,process_name', 'machine:id,machine_name'])
            ->where('sequence', '>', $currentSeq)
            ->whereNotNull('parent_part_id')
            ->orderBy('sequence')
            ->first();

        return response()->json([
            'ok' => true,
            'message' => __('Hasil produksi tersimpan.'),
            'data' => [
                'id' => $result->id,
                'parent_part_id' => (int) $result->parent_part_id,
                'qty_good' => (float) $result->qty_good,
                'qty_reject' => (float) $result->qty_reject,
                'is_rollover' => (bool) $result->is_rollover,
                'label_status' => (string) $result->label_status,
                'operator_name' => $result->operator_name,
                'next_step' => $nextStep ? [
                    'parent_part_id' => (int) $nextStep->parent_part_id,
                    'part_number' => $nextStep->parentPart?->part_number,
                    'part_name' => $nextStep->parentPart?->part_name,
                    'model' => $nextStep->parentPart?->model,
                    'process' => $nextStep->process?->process_name,
                    'machine' => $nextStep->machine?->machine_name,
                    'sequence' => (int) $nextStep->sequence,
                ] : null,
            ],
        ]);
    }

    /**
     * Submit release WO dengan tag hasil scan (atomik + idempotent).
     */
    public function release(Request $request, WorkOrder $workOrder): JsonResponse
    {
        Gate::authorize('issue', $workOrder);

        $allowWipRelease = $request->boolean('use_wip')
            && $this->releaseContextService->wipSummary($workOrder)['can_release_with_wip'];
        $allowMachineStockRelease = $request->boolean('use_machine_stock')
            && $this->releaseContextService->machineStockSummary(
                $workOrder,
                $this->releaseContextService->items($workOrder),
            )['can_release_with_machine_stock'];
        $allowEmptyItems = $allowWipRelease || $allowMachineStockRelease;

        $data = $request->validate([
            'issue_date' => ['nullable', 'date'],
            'operator_name' => ['nullable', 'string', 'max:120'],
            'received_by' => ['nullable', 'string', 'max:255'],
            // Lokasi rak bersifat opsional: satu data rak yang basi tidak boleh
            // menghentikan pengeluaran material.
            'location_code' => ['nullable', 'string', 'max:40', Rule::exists('locations', 'code')->where('is_active', true)],
            // Wajib: mencegah Issue Out ganda saat APK retry setelah jaringan putus.
            'idempotency_key' => ['required', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'use_wip' => ['nullable', 'boolean'],
            'use_machine_stock' => ['nullable', 'boolean'],
            'items' => $allowEmptyItems ? ['nullable', 'array'] : ['required', 'array', 'min:1'],
            'items.*.work_order_item_id' => ['required', 'integer'],
            'items.*.scans' => ['required', 'array', 'min:1'],
            'items.*.scans.*.tag' => ['required', 'string', 'max:255'],
            'items.*.scans.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.scans.*.part_id' => ['nullable', 'integer', 'exists:parts,id'],
            'items.*.scans.*.part_stock_id' => ['nullable', 'integer', 'exists:part_stocks,id'],
            'items.*.scans.*.packing_nos' => ['nullable', 'array'],
            'items.*.scans.*.packing_nos.*' => ['string', 'max:100'],
            // Penanda dari layar bundle: total issue harus ≤ kebutuhan bersih (dengan toleransi 1 kemasan utuh).
            'items.*.bundle_plan' => ['nullable', 'boolean'],
        ]);

        [$wo, $shortages, $issue] = $this->woService->releaseWithScans(
            $workOrder,
            $data['items'] ?? [],
            [
                'issue_date' => $data['issue_date'] ?? null,
                'operator_name' => $data['operator_name'] ?? null,
                'received_by' => $data['received_by'] ?? null,
                'location_code' => $data['location_code'] ?? null,
                'idempotency_key' => $data['idempotency_key'],
                'notes' => $data['notes'] ?? null,
            ],
            (int) $request->user()->id,
        );

        $wo->loadMissing('part:id,part_number,part_name,model');

        return response()->json([
            'ok' => true,
            'message' => count($shortages) > 0
                ? __('WO di-release dengan kekurangan material.')
                : __('WO di-release.'),
            'data' => [
                'issue_no' => $issue->issue_no,
                'work_order_id' => $wo->id,
                'wo_no' => $wo->wo_no,
                'status' => $wo->status,
                'operator_name' => $issue->operator_name,
                'part' => $wo->part ? [
                    'part_number' => $wo->part->part_number,
                    'part_name' => $wo->part->part_name,
                    'model' => $wo->part->model,
                ] : null,
                'shortages' => $shortages,
            ],
        ]);
    }

    /**
     * Ajukan persetujuan penggunaan invoice di luar rekomendasi FIFO ("Propose Pakai").
     */
    public function proposeFifoOverride(Request $request, WorkOrder $workOrder): JsonResponse
    {
        Gate::authorize('issue', $workOrder);

        $data = $request->validate([
            'work_order_item_id' => ['required', 'integer'],
            'tag' => ['required', 'string', 'max:255'],
            'part_id' => ['nullable', 'integer', 'exists:parts,id'],
            'reason' => ['nullable', 'string', 'max:500'],
            'operator_name' => ['nullable', 'string', 'max:120'],
        ]);

        /** @var WorkOrderItem $item */
        $item = WorkOrderItem::query()
            ->with(['allocations'])
            ->findOrFail((int) $data['work_order_item_id']);

        abort_unless((int) $item->work_order_id === (int) $workOrder->id, 404);

        $allowedIds = $this->woService->allowedPartIdsForItem($item);
        $tagTrimmed = trim((string) $data['tag']);
        $partId = isset($data['part_id']) && $data['part_id'] !== null ? (int) $data['part_id'] : null;

        if ($partId !== null && ! in_array($partId, $allowedIds, true)) {
            throw ValidationException::withMessages([
                'tag' => __('Tag tidak sesuai material item ini.'),
            ]);
        }

        $fifoService = app(MaterialIssueFifoService::class);
        $pool = $fifoService->candidatePoolForItem($workOrder, $item, $allowedIds);

        $tagKey = mb_strtolower($tagTrimmed);
        $matched = $pool->filter(fn (array $entry): bool => $entry['tag_key'] === $tagKey
            && ($partId === null || $entry['part_id'] === $partId))->values();

        if ($matched->isEmpty()) {
            $fallback = PartStock::query()
                ->usable()
                ->with('receive:id,invoice_no')
                ->whereRaw('LOWER(COALESCE(tag, \'\')) = ?', [$tagKey])
                ->where('qty', '>', 0)
                ->whereIn('part_id', $allowedIds)
                ->when($partId !== null, fn ($q) => $q->where('part_id', $partId))
                ->orderByRaw('received_at ASC NULLS LAST')
                ->orderBy('id')
                ->first();

            if ($fallback === null) {
                throw ValidationException::withMessages([
                    'tag' => __('Tag tidak ditemukan atau tidak tersedia untuk item ini.'),
                ]);
            }

            $stockId = (int) $fallback->id;
            $resolvedPartId = (int) $fallback->part_id;
            $resolvedTag = (string) $fallback->tag;
            $requestedInvoice = MaterialIssueFifoService::normalizeInvoiceDisplay($fallback->receive?->invoice_no);
        } else {
            $firstMatch = $matched->first();
            $stockId = (int) $firstMatch['part_stock_id'];
            $resolvedPartId = (int) $firstMatch['part_id'];
            $resolvedTag = (string) $firstMatch['tag'];
            $requestedInvoice = $firstMatch['invoice'];
        }

        $requestedKey = MaterialIssueFifoOverride::invoiceKey($requestedInvoice);
        $earliest = $pool->first();
        $suggestedInvoice = $earliest !== null ? $earliest['invoice'] : null;

        if ($earliest !== null && $earliest['invoice_key'] === $requestedKey) {
            return response()->json([
                'ok' => true,
                'already_allowed' => true,
                'message' => __('Invoice tag ini sudah sesuai rekomendasi FIFO.'),
            ]);
        }

        $reason = isset($data['reason']) && trim((string) $data['reason']) !== '' ? trim((string) $data['reason']) : null;
        $operatorName = isset($data['operator_name']) && trim((string) $data['operator_name']) !== ''
            ? trim((string) $data['operator_name'])
            : null;
        $actorId = $request->user()?->id;

        [$override, $state] = DB::transaction(function () use (
            $workOrder,
            $item,
            $resolvedPartId,
            $stockId,
            $resolvedTag,
            $requestedInvoice,
            $requestedKey,
            $suggestedInvoice,
            $reason,
            $operatorName,
            $actorId
        ): array {
            $existing = MaterialIssueFifoOverride::query()
                ->where('work_order_item_id', $item->id)
                ->where('requested_invoice_key', $requestedKey)
                ->whereIn('status', [MaterialIssueFifoOverride::STATUS_APPROVED, MaterialIssueFifoOverride::STATUS_PENDING])
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();

            if ($existing !== null) {
                if ($existing->status === MaterialIssueFifoOverride::STATUS_PENDING && $reason !== null && $existing->reason === null) {
                    $existing->update(['reason' => $reason]);
                }

                return [$existing->fresh(), $existing->status];
            }

            $created = MaterialIssueFifoOverride::create([
                'work_order_id' => $workOrder->id,
                'work_order_item_id' => $item->id,
                'part_id' => $resolvedPartId,
                'part_stock_id' => $stockId,
                'requested_tag' => $resolvedTag,
                'requested_invoice' => $requestedInvoice,
                'requested_invoice_key' => $requestedKey,
                'suggested_invoice' => $suggestedInvoice,
                'status' => MaterialIssueFifoOverride::STATUS_PENDING,
                'reason' => $reason,
                'requested_by' => $actorId,
                'requested_operator_name' => $operatorName,
                'requested_at' => now(),
            ]);

            MaterialIssueFifoOverrideUpdated::dispatch(
                app(MaterialIssueFifoService::class)->serializeOverride($created),
            );

            return [$created, 'created'];
        });

        $serialized = $fifoService->serializeOverride($override);

        if ($state === MaterialIssueFifoOverride::STATUS_APPROVED) {
            return response()->json([
                'ok' => true,
                'already_approved' => true,
                'message' => __('Penggunaan invoice ini sudah disetujui di web.'),
                'data' => $serialized,
            ]);
        }

        if ($state === MaterialIssueFifoOverride::STATUS_PENDING) {
            return response()->json([
                'ok' => true,
                'already_pending' => true,
                'message' => __('Pengajuan sudah dikirim dan menunggu approval di web.'),
                'data' => $serialized,
            ]);
        }

        return response()->json([
            'ok' => true,
            'message' => __('Pengajuan Propose Pakai terkirim. Menunggu approval di web.'),
            'data' => $serialized,
        ], 201);
    }
}
