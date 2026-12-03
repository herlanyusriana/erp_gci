<?php

namespace App\Http\Controllers;

use App\Exports\LocalPoDetailExport;
use App\Exports\LocalPoExport;
use App\Models\IncomingArrival;
use App\Models\Part;
use App\Models\PartSubstitute;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Rules\PartTypeRule;
use App\Rules\UomCode;
use App\Support\PurchaseOrderLimit;
use App\Support\RowErrorKeys;
use App\Support\UomCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;

class LocalPoController extends Controller
{
    private function findLocalOrFail(PurchaseOrder $purchaseOrder): PurchaseOrder
    {
        $purchaseOrder->loadMissing('supplier:id,supplier_code,supplier_name,source');
        abort_unless($purchaseOrder->supplier?->source === Supplier::SOURCE_LOCAL, 404);

        return $purchaseOrder;
    }

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', PurchaseOrder::class);

        $q = strtoupper(trim((string) $request->query('search', '')));
        $supplierId = $request->query('supplier_id');

        $localPos = PurchaseOrder::query()
            ->whereHas('supplier', fn ($qa) => $qa->where('source', Supplier::SOURCE_LOCAL))
            ->with([
                'supplier:id,supplier_code,supplier_name,source',
                'items.part.uom',
                'arrivals' => fn ($qa) => $qa->with('items'),
            ])
            ->when($supplierId, fn ($qa) => $qa->where('supplier_id', $supplierId))
            ->when($q !== '', fn ($qa) => $qa->where(function ($inner) use ($q) {
                $inner->where('po_no', 'ilike', "%{$q}%")
                    ->orWhereHas('supplier', fn ($sq) => $sq->where('supplier_name', 'ilike', "%{$q}%"));
            }))
            ->orderByDesc('created_at')
            ->paginate(10)
            ->withQueryString();

        $localPos->getCollection()->transform(fn (PurchaseOrder $po) => $this->appendProgressMetrics($po));

        return Inertia::render('Incoming/LocalPo/Index', [
            'localPos' => $localPos,
            'suppliers' => Supplier::select('id', 'supplier_code', 'supplier_name')
                ->where('source', Supplier::SOURCE_LOCAL)
                ->orderBy('supplier_name')
                ->get(),
            'filters' => $request->only('search', 'supplier_id'),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', PurchaseOrder::class);

        return Inertia::render('Incoming/LocalPo/Form', $this->formProps());
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', PurchaseOrder::class);

        $request->merge(['po_no' => strtoupper(trim((string) $request->input('po_no', '')))]);

        $validated = $this->validateOrRemap($request, [
            'po_no' => ['required', 'string', 'max:255', Rule::unique('purchase_orders', 'po_no')->withoutTrashed()],
            'po_date' => ['required', 'date'],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('source', Supplier::SOURCE_LOCAL)->where('is_active', true)],
            'status' => ['nullable', 'in:draft,confirmed,cancelled'],
            'currency' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.uid' => RowErrorKeys::rules(),
            'items.*.part_id' => ['required', 'exists:parts,id', PartTypeRule::notFg(), Rule::exists('part_substitutes', 'substitute_part_id')->where(fn ($q) => $q->where('supplier_id', (int) $request->input('supplier_id'))->where('is_active', true))],
            'items.*.size' => ['nullable', 'string', 'max:100'],
            'items.*.qty_goods' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_goods' => ['required', 'string', 'max:20', new UomCode],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        $currency = $this->resolveCurrency($validated['currency'] ?? null);

        $po = DB::transaction(function () use ($validated, $request, $currency) {
            $po = PurchaseOrder::create([
                'po_no' => $validated['po_no'],
                'supplier_id' => (int) $validated['supplier_id'],
                'status' => $validated['status'] ?? 'confirmed',
                'currency' => $currency,
                'po_date' => $validated['po_date'],
                'expected_date' => null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $request->user()?->id,
            ]);

            foreach ($validated['items'] as $item) {
                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'part_id' => (int) $item['part_id'],
                    // Size selalu diambil dari master; nilai kiriman hanya dipakai
                    // bila supplier + part belum punya size.
                    'size' => $this->resolveSize((int) $validated['supplier_id'], (int) $item['part_id'], $item['size'] ?? null),
                    'qty' => (float) $item['qty_goods'],
                    'unit' => UomCatalog::normalize((string) $item['unit_goods']),
                    'price' => $item['price'] ?? null,
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            return $po;
        });

        return redirect()
            ->route('local-pos.show', $po)
            ->with('success', __('Local PO created. Silakan buat Arrival di menu Kedatangan.'));
    }

    public function show(PurchaseOrder $localPo): Response
    {
        $po = $this->findLocalOrFail($localPo);
        Gate::authorize('view', $po);

        $po->load([
            'supplier',
            'items.part.uom',
            'arrivals' => fn ($q) => $q->with('items')->orderByDesc('invoice_date')->orderByDesc('id'),
        ]);

        $this->appendProgressMetrics($po);

        $arrivalsSummary = $po->arrivals->map(fn (IncomingArrival $arv) => [
            'id' => $arv->id,
            'arrival_no' => $arv->arrival_no,
            'arrival_type' => $arv->resolvedArrivalType(),
            'is_local' => (bool) $arv->is_local,
            'invoice_date' => $arv->invoice_date?->toDateString() ?? (is_string($arv->invoice_date) ? substr($arv->invoice_date, 0, 10) : null),
            'invoice_no' => $arv->invoice_no,
            'delivery_note_no' => $arv->delivery_note_no,
            'status' => $arv->status,
            'iqc_status' => $arv->iqc_status,
            'items_count' => $arv->items->count(),
        ])->values()->all();

        return Inertia::render('Incoming/LocalPo/Show', [
            'purchaseOrder' => $po,
            'arrivals' => $arrivalsSummary,
        ]);
    }

    public function edit(PurchaseOrder $localPo): Response
    {
        $po = $this->findLocalOrFail($localPo);
        Gate::authorize('update', $po);

        $po->load(['supplier:id,supplier_code,supplier_name,source', 'items.part:id,part_number,part_name,model,size']);

        return Inertia::render('Incoming/LocalPo/Form', $this->formProps($po));
    }

    public function update(Request $request, PurchaseOrder $localPo): RedirectResponse
    {
        $po = $this->findLocalOrFail($localPo);
        Gate::authorize('update', $po);

        $request->merge(['po_no' => strtoupper(trim((string) $request->input('po_no', '')))]);

        $validated = $this->validateOrRemap($request, [
            'po_no' => ['required', 'string', 'max:255', Rule::unique('purchase_orders', 'po_no')->withoutTrashed()->ignore($po->id)],
            'po_date' => ['required', 'date'],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('source', Supplier::SOURCE_LOCAL)],
            'status' => ['nullable', 'in:draft,confirmed,cancelled'],
            'currency' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.uid' => RowErrorKeys::rules(),
            'items.*.part_id' => ['required', 'exists:parts,id', PartTypeRule::notFg(), Rule::exists('part_substitutes', 'substitute_part_id')->where(fn ($q) => $q->where('supplier_id', (int) $request->input('supplier_id'))->where('is_active', true))],
            'items.*.size' => ['nullable', 'string', 'max:100'],
            'items.*.qty_goods' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_goods' => ['required', 'string', 'max:20', new UomCode],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        if ((int) $validated['supplier_id'] !== (int) $po->supplier_id) {
            throw ValidationException::withMessages([
                'supplier_id' => __('Pemasok tidak dapat diubah setelah PO disimpan.'),
            ]);
        }

        $currency = $this->resolveCurrency($validated['currency'] ?? null);

        $blocked = DB::transaction(function () use ($po, $validated, $request, $currency) {
            $po->update([
                'po_no' => $validated['po_no'],
                'supplier_id' => (int) $validated['supplier_id'],
                'status' => $validated['status'] ?? $po->status,
                'currency' => $currency,
                'po_date' => $validated['po_date'],
                'notes' => $validated['notes'] ?? null,
                'updated_by' => $request->user()?->id,
            ]);

            $activeArrivedParts = $po->arrivals()
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
                ->with('items:id,arrival_id,part_id')
                ->get()
                ->flatMap(fn (IncomingArrival $arv) => $arv->items->pluck('part_id'))
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();

            $inputIds = collect($validated['items'])
                ->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

            foreach ($po->items()->with('part:id,part_number')->whereNotIn('id', $inputIds)->get() as $doomed) {
                if (in_array((int) $doomed->part_id, $activeArrivedParts, true)) {
                    return __('Item :number sudah ada kedatangan, tidak bisa dihapus via Edit.', ['number' => $doomed->part?->part_number]);
                }
                $doomed->delete();
            }

            foreach ($validated['items'] as $itemData) {
                $partId = (int) $itemData['part_id'];
                $attributes = [
                    'part_id' => $partId,
                    'size' => $this->resolveSize((int) $validated['supplier_id'], $partId, $itemData['size'] ?? null),
                    'qty' => (float) $itemData['qty_goods'],
                    'unit' => UomCatalog::normalize((string) $itemData['unit_goods']),
                    'price' => $itemData['price'] ?? null,
                    'notes' => $itemData['notes'] ?? null,
                ];

                if (! empty($itemData['id'])) {
                    $itemModel = $po->items()->with('part:id,part_number')->findOrFail((int) $itemData['id']);
                    if (in_array((int) $itemModel->part_id, $activeArrivedParts, true) && (int) $itemModel->part_id !== $partId) {
                        return __('Item :number sudah ada kedatangan, part tidak boleh diganti.', ['number' => $itemModel->part?->part_number]);
                    }
                    $itemModel->update($attributes);
                } else {
                    $po->items()->create($attributes);
                }
            }

            return null;
        });

        if ($blocked !== null) {
            return back()->withInput()->withErrors(['items' => $blocked]);
        }

        return redirect()->route('local-pos.show', $po)->with('success', __('Local PO updated.'));
    }

    public function destroy(PurchaseOrder $localPo): RedirectResponse
    {
        $po = $this->findLocalOrFail($localPo);
        Gate::authorize('delete', $po);

        $hasActiveArrivals = $po->arrivals()
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
            ->exists();
        $hasReceives = $po->arrivals()->whereHas('items.receives')->exists();

        if ($hasActiveArrivals || $hasReceives) {
            return back()->with('error', __('Local PO tidak dapat dihapus karena sudah memiliki kedatangan/penerimaan. Hapus kedatangan terlebih dahulu.'));
        }

        DB::transaction(function () use ($po) {
            $po->items()->delete();
            $po->delete();
        });

        return redirect()->route('local-pos.index')->with('success', __('Local PO deleted.'));
    }

    public function export()
    {
        Gate::authorize('viewAny', PurchaseOrder::class);

        return Excel::download(new LocalPoExport, 'local_po_'.date('Y-m-d_His').'.xlsx');
    }

    public function exportDetail(PurchaseOrder $localPo)
    {
        $po = $this->findLocalOrFail($localPo);
        Gate::authorize('view', $po);

        $poNo = preg_replace('/[^A-Za-z0-9_-]/', '_', $po->po_no ?? 'PO');

        return Excel::download(new LocalPoDetailExport($po), 'local_po_'.$poNo.'_'.date('Y-m-d').'.xlsx');
    }

    /**
     * Props bersama untuk form tambah/ubah Local PO.
     *
     * @return array<string, mixed>
     */
    private function formProps(?PurchaseOrder $purchaseOrder = null): array
    {
        return [
            'purchaseOrder' => $purchaseOrder,
            'suppliers' => Supplier::select('id', 'supplier_code', 'supplier_name', 'source')
                ->where('source', Supplier::SOURCE_LOCAL)
                ->where('is_active', true)
                ->orderBy('supplier_name')
                ->get(),
            'parts' => Part::select('id', 'part_number', 'part_name', 'model', 'size')
                ->where('is_active', true)
                ->whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))
                ->orderBy('part_number')
                ->get(),
            'supplierParts' => PartSubstitute::supplierParts(),
            'uomCodes' => UomCatalog::codes(),
            'defaultUom' => UomCatalog::defaultCode(),
        ];
    }

    /**
     * Hitung ringkasan tiba/sisa PO per item dan keseluruhan berdasarkan Arrival aktif.
     */
    private function appendProgressMetrics(PurchaseOrder $po): PurchaseOrder
    {
        $totalRemaining = 0.0;
        $totalArrived = 0.0;

        foreach ($po->items as $item) {
            $arrivedRounded = PurchaseOrderLimit::arrivedQtyFromArrivals($item, $po->arrivals);
            $remainingRounded = max(0.0, round((float) $item->qty - $arrivedRounded, 4));
            $item->setAttribute('arrived_qty', $arrivedRounded);
            $item->setAttribute('remaining_qty', $remainingRounded);

            $totalArrived += $arrivedRounded;
            $totalRemaining += $remainingRounded;
        }

        $po->setAttribute('items_count', $po->items->count());
        $po->setAttribute('arrived_qty', round($totalArrived, 4));
        $po->setAttribute('remaining_qty', round($totalRemaining, 4));

        return $po;
    }

    /**
     * Size final satu baris Local PO.
     *
     * Master menang supaya dokumen tidak menyimpang dari master data; nilai
     * kiriman hanya dipakai bila supplier + part belum punya size.
     */
    private function resolveSize(int $supplierId, int $partId, ?string $submitted): ?string
    {
        $fromMaster = PartSubstitute::resolveSize($supplierId, $partId);

        if ($fromMaster !== null) {
            return $fromMaster;
        }

        $value = trim((string) $submitted);

        return $value !== '' ? $value : null;
    }

    private function resolveCurrency(?string $submitted): string
    {
        $value = strtoupper(trim((string) $submitted));

        return $value !== '' ? $value : 'IDR';
    }

    /**
     * Validasi Local PO dengan key error per baris mengikuti `uid` baris.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validateOrRemap(Request $request, array $rules): array
    {
        try {
            return $request->validate($rules);
        } catch (ValidationException $exception) {
            RowErrorKeys::remap($exception, (array) $request->input('items', []));
        }
    }
}
