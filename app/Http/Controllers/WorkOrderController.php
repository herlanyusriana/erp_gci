<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\ProductionPlanItem;
use App\Models\ProductionResult;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Services\ProductionResultService;
use App\Services\ReceiveMaterialService;
use App\Services\WoService;
use App\Support\ReinforceSharedBlankSetup;
use App\Support\UomCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WorkOrderController extends Controller
{
    public function __construct(
        protected WoService $woService,
        protected ReceiveMaterialService $receiveService,
        protected ProductionResultService $resultService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', WorkOrder::class);

        $workOrders = WorkOrder::query()
            ->with([
                'part:id,part_number,part_name,model,part_type_id',
                'part.partType:id,code,name',
                'parentWorkOrder:id,wo_no,part_id,status',
                'parentWorkOrder.part:id,part_number,model',
                'childWorkOrders:id,parent_work_order_id,wo_no,part_id,status',
                'childWorkOrders.part:id,part_number,model',
            ])
            ->withCount('items')
            ->when($request->input('search'), function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('wo_no', 'ilike', "%{$search}%")
                        ->orWhereHas('part', function ($w) use ($search) {
                            $w->where('part_number', 'ilike', "%{$search}%")
                                ->orWhere('part_name', 'ilike', "%{$search}%");
                        })
                        ->orWhereHas('parentWorkOrder', fn ($p) => $p->where('wo_no', 'ilike', "%{$search}%"))
                        ->orWhereHas('childWorkOrders', fn ($c) => $c->where('wo_no', 'ilike', "%{$search}%"));
                });
            })
            ->when($request->input('status'), fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('Production/WorkOrder/Index', [
            'workOrders' => $workOrders,
            'filters' => $request->only(['search', 'status']),
            'statuses' => WorkOrder::STATUSES,
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', WorkOrder::class);

        // FG dan part WIP yang memiliki BOM aktif (mis. blank bersama Press L+R).
        $fgParts = Part::query()
            ->where('is_active', true)
            ->whereHas('bom', fn ($b) => $b->where('is_active', true))
            ->whereHas('partType', fn ($t) => $t->whereRaw('LOWER(code) IN (?, ?)', ['fg', 'wip']))
            ->orderBy('part_number')
            ->get(['id', 'part_number', 'part_name', 'model', 'part_type_id']);

        return Inertia::render('Production/WorkOrder/Create', [
            'fgParts' => $fgParts,
            'reinforceMetadata' => ReinforceSharedBlankSetup::activePairMetadataByPartId(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', WorkOrder::class);

        $validated = $request->validate([
            'part_id' => ['required', 'integer', 'exists:parts,id'],
            'qty' => ['required', 'numeric', 'min:0.0001'],
            'planned_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'single_side' => ['sometimes', 'boolean'],
        ]);

        $canProduce = Part::query()
            ->whereKey($validated['part_id'])
            ->where(function ($q) {
                $q->whereHas('partType', fn ($t) => $t->whereRaw('LOWER(code) = ?', ['fg']))
                    ->orWhereHas('bom', fn ($b) => $b->where('is_active', true));
            })
            ->exists();
        if (! $canProduce) {
            throw ValidationException::withMessages(['part_id' => __('Work Order hanya untuk part FG atau WIP yang memiliki BOM aktif.')]);
        }

        if ($this->woService->activeBomFor((int) $validated['part_id']) === null) {
            throw ValidationException::withMessages(['part_id' => __('Belum ada BOM aktif untuk part ini.')]);
        }

        $result = $this->woService->createReinforcePackageOrSingle(
            (int) $validated['part_id'],
            (float) $validated['qty'],
            $validated['planned_date'] ?? null,
            $validated['remarks'] ?? null,
            (int) auth()->id(),
            (bool) ($validated['single_side'] ?? false),
        );

        $workOrderId = $result['primary_id'];
        $warnings = $result['warnings'];
        $packageNos = collect($result['work_orders'])->pluck('wo_no')->implode(', ');

        if (count($warnings) > 0) {
            return redirect()
                ->route('work-orders.show', $workOrderId)
                ->with('error', __($result['is_package']
                    ? 'Paket WO Reinforce (:nos) dibuat, tapi ada kekurangan stok: :details'
                    : 'WO dibuat, tapi ada kekurangan stok: :details', [
                        'nos' => $packageNos,
                        'details' => implode(' · ', array_slice($warnings, 0, 5)).(count($warnings) > 5 ? ' …' : ''),
                    ]));
        }

        return redirect()
            ->route('work-orders.show', $workOrderId)
            ->with('success', $result['is_package']
                ? __('Paket 3 WO Reinforce dibuat: :nos.', ['nos' => $packageNos])
                : __('Work Order dibuat.'));
    }

    public function show(WorkOrder $workOrder): Response
    {
        Gate::authorize('view', $workOrder);

        $workOrder->load([
            'part' => fn ($q) => $q->with('partType', 'uom'),
            'items' => fn ($q) => $q->with(['process', 'machine', 'parentPart', 'childPart.partSubstitutes.substitutePart', 'selectedPart', 'allocations.part']),
            'consumptions',
        ]);

        $familyMembers = $workOrder->familyWorkOrders();
        $familyIds = $familyMembers->pluck('id')->all();

        $activePlanRows = ProductionPlanItem::query()
            ->whereIn('work_order_id', $familyIds)
            ->where('target_d', '>', 0)
            ->with(['plan:id,plan_date', 'machine:id,machine_name'])
            ->get();

        $activePlans = $activePlanRows
            ->map(fn ($pi): ?array => $pi->plan?->plan_date ? [
                'work_order_id' => (int) $pi->work_order_id,
                'date' => $pi->plan->plan_date->toDateString(),
                'machine_name' => $pi->machine?->machine_name,
                'qty' => (float) $pi->target_d,
            ] : null)
            ->filter()
            ->sortBy('date')
            ->values()
            ->all();

        $reinforceFamily = [];
        if ($familyMembers->count() > 1) {
            $familyMembers->loadMissing(['part:id,part_number,part_name,model']);
            $producedByWoPart = ProductionResult::query()
                ->whereIn('work_order_id', $familyIds)
                ->selectRaw('work_order_id, parent_part_id, SUM(qty_good) AS produced')
                ->groupBy('work_order_id', 'parent_part_id')
                ->get()
                ->groupBy('work_order_id');

            $activePlansByWo = $activePlanRows->groupBy('work_order_id');

            $reinforceFamily = $familyMembers->map(function (WorkOrder $member) use ($producedByWoPart, $activePlansByWo, $workOrder): array {
                $pairInfo = ReinforceSharedBlankSetup::findPairByPartNumber($member->part?->part_number);
                $role = $pairInfo['role'] ?? ($member->parent_work_order_id === null ? 'blank' : 'fg');
                $memberProducedRows = $producedByWoPart->get($member->id, collect());
                $produced = $role === 'blank'
                    ? (float) ($memberProducedRows->max('produced') ?? 0)
                    : (float) ($memberProducedRows->firstWhere('parent_part_id', $member->part_id)?->produced ?? 0);

                return [
                    'id' => (int) $member->id,
                    'wo_no' => $member->wo_no,
                    'role' => $role,
                    'status' => $member->status,
                    'qty' => (float) $member->qty,
                    'produced_qty' => round($produced, 4),
                    'active_plans_count' => $activePlansByWo->get($member->id, collect())->count(),
                    'is_current' => (int) $member->id === (int) $workOrder->id,
                    'part' => $member->part ? [
                        'id' => (int) $member->part->id,
                        'part_number' => $member->part->part_number,
                        'part_name' => $member->part->part_name,
                        'model' => $member->part->model,
                    ] : null,
                ];
            })->sortBy(fn (array $row): array => [
                match ($row['role']) {
                    'blank' => 0,
                    'left' => 1,
                    'right' => 2,
                    default => 3,
                },
                $row['id'],
            ])->values()->all();
        }

        $machines = Machine::query()->where('is_active', true)->orderBy('machine_name')->get(['id', 'machine_code', 'machine_name']);

        return Inertia::render('Production/WorkOrder/Show', [
            'workOrder' => $workOrder,
            'machines' => $machines,
            'activePlans' => $activePlans,
            'reinforceFamily' => $reinforceFamily,
            'can' => [
                'release' => Gate::allows('release', $workOrder),
                'complete' => Gate::allows('update', $workOrder),
                'cancel' => Gate::allows('update', $workOrder),
                'delete' => Gate::allows('delete', $workOrder),
            ],
        ]);
    }

    public function editItem(WorkOrder $workOrder, WorkOrderItem $item): Response
    {
        Gate::authorize('update', $workOrder);
        abort_unless($item->work_order_id === $workOrder->id && $workOrder->status === 'planned', 403, __('Item WO tidak dapat diubah.'));

        $item->load([
            'process',
            'machine',
            'childPart.partSubstitutes.substitutePart',
            'selectedPart',
            'allocations',
        ]);

        $machines = Machine::query()->where('is_active', true)->orderBy('machine_name')->get(['id', 'machine_code', 'machine_name']);

        $options = $this->materialOptionsWithStock($item);
        $tagsByPart = $this->stockTagsForParts(array_column($options, 'id'), $item->uom_rm);

        return Inertia::render('Production/WorkOrder/ItemEdit', [
            'workOrder' => $workOrder->only(['id', 'wo_no']),
            'item' => $item,
            'machines' => $machines,
            'materialOptions' => array_map(
                fn ($option) => $option + ['tags' => $tagsByPart[(int) $option['id']] ?? []],
                $options,
            ),
            'allocations' => $item->allocations
                ->map(fn ($a) => ['part_id' => (int) $a->part_id, 'qty' => (float) $a->qty])
                ->values(),
        ]);
    }

    /**
     * Tag stok aktif per part (FIFO: received_at ASC NULLS LAST, lalu id),
     * difilter UOM material item. Dipakai panel "tag" di halaman alokasi.
     *
     * @param  list<int|string>  $partIds
     * @return array<int, list<array{tag:string|null, qty:float, uom:string|null, received_at:string|null, invoice:string|null, supplier:string|null}>>
     */
    private function stockTagsForParts(array $partIds, ?string $uom): array
    {
        $partIds = array_values(array_unique(array_map('intval', $partIds)));
        if ($partIds === []) {
            return [];
        }

        $equivalent = UomCatalog::equivalentCodes($uom);

        return PartStock::query()
            ->whereIn('part_id', $partIds)
            ->where('qty', '>', 0)
            ->when($equivalent !== [], fn ($q) => $q->whereIn(DB::raw('UPPER(COALESCE(qty_unit, \'\'))'), $equivalent))
            ->with([
                'receive:id,invoice_no,arrival_item_id',
                'receive.arrivalItem:id,arrival_id',
                'receive.arrivalItem.arrival:id,supplier_id',
                'receive.arrivalItem.arrival.supplier:id,supplier_name',
            ])
            ->orderByRaw('received_at ASC NULLS LAST')
            ->orderBy('id')
            ->get(['id', 'part_id', 'tag', 'qty', 'qty_unit', 'received_at', 'receive_id'])
            ->groupBy('part_id')
            ->map(fn ($rows) => $rows->map(fn ($stock) => [
                'tag' => $stock->tag,
                'qty' => round((float) $stock->qty, 4),
                'uom' => UomCatalog::canonical((string) $stock->qty_unit),
                'received_at' => $stock->received_at?->toIso8601String(),
                'invoice' => $stock->receive?->invoice_no,
                'supplier' => $stock->receive?->arrivalItem?->arrival?->supplier?->supplier_name,
            ])->values()->all())
            ->all();
    }

    /**
     * Opsi material untuk sebuah item WO: main material BOM (acuan, tanpa stok)
     * + substitute aktif yang memegang stok. Stok diambil sekali (batch) agar
     * tidak N+1 walau substitute puluhan.
     *
     * @return list<array{id:int, part_number:string, part_name:string, kind:string, stock:float}>
     */
    private function materialOptionsWithStock(WorkOrderItem $item): array
    {
        $main = $item->childPart;
        $subs = collect($main?->partSubstitutes ?? [])
            ->map(fn ($s) => $s->substitutePart)
            ->filter()
            ->unique('id')
            ->values();

        $uuids = collect([$main?->id, ...$subs->pluck('id')->all()])->filter()->unique();
        $stocks = $this->receiveService->availableFifoBatch($uuids, $item->uom_rm);

        $rows = [];
        if ($main !== null) {
            $rows[] = [
                'id' => (int) $main->id,
                'part_number' => (string) $main->part_number,
                'part_name' => (string) $main->part_name,
                'kind' => 'mainMaterial',
                'stock' => (float) ($stocks[$main->id] ?? 0),
            ];
        }

        foreach ($subs as $sub) {
            $rows[] = [
                'id' => (int) $sub->id,
                'part_number' => (string) $sub->part_number,
                'part_name' => (string) $sub->part_name,
                'kind' => 'substitute',
                'stock' => (float) ($stocks[$sub->id] ?? 0),
            ];
        }

        return $rows;
    }

    public function updateItem(Request $request, WorkOrder $workOrder, WorkOrderItem $item): RedirectResponse
    {
        Gate::authorize('update', $workOrder);
        abort_unless($item->work_order_id === $workOrder->id && $workOrder->status === 'planned', 422, __('Item WO tidak dapat diubah.'));

        $data = $request->validate([
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.part_id' => ['required', 'integer', 'exists:parts,id', 'distinct'],
            'allocations.*.qty' => ['required', 'numeric', 'gt:0'],
            'machine_id' => ['nullable', 'integer', 'exists:machines,id'],
        ]);

        $allowedIds = collect($this->materialOptionsWithStock($item))->pluck('id')->all();
        foreach ($data['allocations'] as $index => $row) {
            if (! in_array((int) $row['part_id'], $allowedIds, true)) {
                throw ValidationException::withMessages([
                    "allocations.{$index}.part_id" => __('Part bukan main material atau substitute aktif untuk material BOM ini.'),
                ]);
            }
        }

        // Boleh sebagian (sisanya jadi shortage saat release), tapi tidak boleh
        // melebihi kebutuhan.
        $allocatedTotal = collect($data['allocations'])->sum(fn ($row) => (float) $row['qty']);
        if ($allocatedTotal > (float) $item->qty_required + 1e-9) {
            throw ValidationException::withMessages([
                'allocations' => __('Total alokasi (:total) melebihi kebutuhan (:required).', [
                    'total' => rtrim(rtrim(number_format($allocatedTotal, 4, '.', ''), '0'), '.'),
                    'required' => rtrim(rtrim(number_format((float) $item->qty_required, 4, '.', ''), '0'), '.'),
                ]),
            ]);
        }

        DB::transaction(function () use ($item, $data) {
            $item->update(['machine_id' => $data['machine_id'] ?? null]);
            $item->allocations()->delete();
            $item->allocations()->createMany(
                collect($data['allocations'])->map(fn ($row) => [
                    'part_id' => (int) $row['part_id'],
                    'qty' => (float) $row['qty'],
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ])->all(),
            );

            // selected_part_id dipertahankan untuk kompatibilitas tampilan lama:
            // pakai alokasi terbesar.
            $primary = collect($data['allocations'])->sortByDesc('qty')->first();
            $item->update(['selected_part_id' => (int) $primary['part_id']]);
        });

        return redirect()
            ->route('work-orders.show', $workOrder)->with('success', __('Routing WO diperbarui.'));
    }

    public function release(WorkOrder $workOrder): RedirectResponse
    {
        Gate::authorize('release', $workOrder);

        [$workOrder, $shortages] = $this->woService->releaseWorkOrder($workOrder, (int) auth()->id());

        if (count($shortages) > 0) {
            $lines = array_map(
                fn ($s) => __(':name (:number) kurang :short :unit', ['name' => $s['child_part_name'], 'number' => $s['child_part_no'], 'short' => $s['short'], 'unit' => $s['uom']]),
                $shortages,
            );

            return redirect()
                ->route('work-orders.show', $workOrder)
                ->with('error', __('WO di-release, tapi ada kekurangan: :details', ['details' => implode(' · ', array_slice($lines, 0, 5)).(count($lines) > 5 ? ' …' : '')]));
        }

        return redirect()
            ->route('work-orders.show', $workOrder)->with('success', __('WO di-release, material RM di-booking. Stok berkurang saat material diterima di mesin. Hasil produksi baru bisa dilaporkan setelah material di-issue dari APK.'));
    }

    public function complete(WorkOrder $workOrder): RedirectResponse
    {
        Gate::authorize('update', $workOrder);

        [$workOrder, $produced] = DB::transaction(function () use ($workOrder) {
            $workOrder = WorkOrder::query()->lockForUpdate()->findOrFail($workOrder->id);
            $produced = $this->resultService->fgProduced($workOrder);

            return [$this->woService->complete($workOrder, (int) auth()->id()), $produced];
        });

        if ($produced + 1e-9 < (float) $workOrder->qty) {
            return redirect()
                ->route('work-orders.show', $workOrder)
                ->with('error', __('WO ditutup dengan kekurangan output FG: :produced dari :qty.', [
                    'produced' => rtrim(rtrim(number_format($produced, 4, '.', ''), '0'), '.'),
                    'qty' => rtrim(rtrim(number_format((float) $workOrder->qty, 4, '.', ''), '0'), '.'),
                ]));
        }

        return redirect()
            ->route('work-orders.show', $workOrder)->with('success', __('WO selesai.'));
    }

    public function cancel(WorkOrder $workOrder): RedirectResponse
    {
        Gate::authorize('update', $workOrder);

        $family = $workOrder->familyWorkOrders();
        $this->woService->cancel($workOrder, (int) auth()->id());

        return redirect()
            ->route('work-orders.show', $workOrder)
            ->with('success', $family->count() > 1
                ? __('Paket WO Reinforce dibatalkan (:nos).', ['nos' => $family->pluck('wo_no')->implode(', ')])
                : __('WO dibatalkan.'));
    }

    public function destroy(WorkOrder $workOrder): RedirectResponse
    {
        Gate::authorize('delete', $workOrder);

        $deletedNos = '';

        // WO soft-delete → FK cascade tidak jalan, jadi lepas booking manual
        // supaya stok tidak terkunci selamanya. Untuk paket Reinforce, hapus 1 paket sekaligus.
        $blockedMessage = DB::transaction(function () use ($workOrder, &$deletedNos): ?string {
            $lockedTarget = WorkOrder::query()->lockForUpdate()->findOrFail($workOrder->id);
            $familyIds = $lockedTarget->familyWorkOrders()->pluck('id')->all();
            $members = WorkOrder::query()
                ->whereIn('id', $familyIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $activePlanItems = ProductionPlanItem::query()
                ->whereIn('work_order_id', $familyIds)
                ->where('target_d', '>', 0)
                ->with(['workOrder:id,wo_no', 'plan:id,plan_date', 'machine:id,machine_name'])
                ->get();

            if ($activePlanItems->isNotEmpty()) {
                $planSummary = $activePlanItems
                    ->groupBy(fn ($pi): string => ($pi->workOrder?->wo_no ? $pi->workOrder->wo_no.' @ ' : '').($pi->plan?->plan_date?->toDateString() ?? '?'))
                    ->map(function ($group, string $label): string {
                        $machines = $group->pluck('machine.machine_name')->filter()->unique()->implode(', ');

                        return $machines !== '' ? "{$label} ({$machines})" : $label;
                    })
                    ->values()
                    ->implode('; ');

                return __('WO :number tidak dapat dihapus karena masih memiliki rencana di Production Plan (:plans). Hapus rencana di Production Plan terlebih dahulu.', [
                    'number' => $members->pluck('wo_no')->implode(', '),
                    'plans' => $planSummary,
                ]);
            }

            $deletedNos = $members->pluck('wo_no')->implode(', ');
            foreach ($members as $member) {
                $member->planItems()->delete();
                $this->receiveService->releaseBookings($member->id, null, (int) auth()->id());
                $member->delete();
            }

            return null;
        });

        if ($blockedMessage !== null) {
            return back()->with('error', $blockedMessage);
        }

        return redirect()->route('work-orders.index')->with('success', str_contains($deletedNos, ',')
            ? __('Paket WO Reinforce dihapus (:nos).', ['nos' => $deletedNos])
            : __('WO dihapus.'));
    }
}
