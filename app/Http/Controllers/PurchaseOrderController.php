<?php

namespace App\Http\Controllers;

use App\Models\ConfigMaster;
use App\Models\IncomingArrival;
use App\Models\Part;
use App\Models\PartPrice;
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

class PurchaseOrderController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', PurchaseOrder::class);

        $purchaseOrders = PurchaseOrder::query()
            ->with(['supplier:id,supplier_code,supplier_name'])
            ->withCount('items')
            ->when($request->input('search'), fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('po_no', 'ilike', "%{$s}%")
                ->orWhereHas('supplier', fn ($sq) => $sq->where('supplier_name', 'ilike', "%{$s}%"))))
            ->orderByDesc('created_at')
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('Incoming/PurchaseOrder/Index', [
            'purchaseOrders' => $purchaseOrders,
            'filters' => $request->only('search'),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', PurchaseOrder::class);

        return Inertia::render('Incoming/PurchaseOrder/Form', [
            'purchaseOrder' => null,
            'suppliers' => Supplier::select('id', 'supplier_code', 'supplier_name', 'source')
                ->where('is_active', true)->orderBy('supplier_name')->get(),
            'parts' => Part::select('id', 'part_number', 'part_name', 'model', 'size')
                ->where('is_active', true)
                ->whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))
                ->orderBy('part_number')->get(),
            'uomCodes' => UomCatalog::codes(),
            'supplierParts' => PartSubstitute::supplierParts(),
            'activePrices' => $this->activePrices(),
        ]);
    }

    public function show(PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('view', $purchaseOrder);

        $purchaseOrder->load([
            'supplier',
            'items.part.uom',
            'arrivals' => fn ($q) => $q->with('items')->orderByDesc('invoice_date')->orderByDesc('id'),
        ]);

        $arrivalItemsByPart = $purchaseOrder->arrivals
            ->reject(fn (IncomingArrival $arrival) => $arrival->status === 'cancelled')
            ->flatMap(fn (IncomingArrival $arrival) => $arrival->items)
            ->groupBy('part_id');

        foreach ($purchaseOrder->items as $item) {
            $poUnit = UomCatalog::normalize($item->unit)
                ?? UomCatalog::normalize($item->part?->uom?->code)
                ?? UomCatalog::WEIGHT;

            $arrived = 0.0;
            foreach ($arrivalItemsByPart->get($item->part_id, collect()) as $arrItem) {
                $contribution = PurchaseOrderLimit::itemContributionForPoUnit(
                    (float) $arrItem->qty_goods,
                    $arrItem->unit_goods,
                    $arrItem->weight_nett !== null ? (float) $arrItem->weight_nett : null,
                    $arrItem->unit_weight,
                    $poUnit,
                );
                if ($contribution !== null) {
                    $arrived += $contribution;
                }
            }

            $arrivedRounded = round($arrived, 4);
            $item->setAttribute('arrived_qty', $arrivedRounded);
            $item->setAttribute('remaining_qty', max(0.0, round((float) $item->qty - $arrivedRounded, 4)));
        }

        $arrivalsSummary = $purchaseOrder->arrivals->map(fn (IncomingArrival $arv) => [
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

        return Inertia::render('Incoming/PurchaseOrder/Show', [
            'purchaseOrder' => $purchaseOrder,
            'arrivals' => $arrivalsSummary,
        ]);
    }

    public function print(PurchaseOrder $purchaseOrder)
    {
        Gate::authorize('view', $purchaseOrder);

        $purchaseOrder->load([
            'supplier',
            'creator:id,name',
            'items.part',
        ]);

        $totalQty = (float) $purchaseOrder->items->sum('qty');
        $totalAmount = (float) $purchaseOrder->items->sum(fn ($item) => (float) $item->qty * (float) ($item->price ?? 0));
        $currency = $this->resolveCurrency($purchaseOrder->currency, $purchaseOrder->supplier?->source);
        $companyName = (string) ConfigMaster::getValue('SYSTEM', 'company_name', 'PT. GEUM CHEON INDO');

        return view('purchase-orders.print', compact(
            'purchaseOrder',
            'totalQty',
            'totalAmount',
            'currency',
            'companyName',
        ));
    }

    public function edit(PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('update', $purchaseOrder);

        $purchaseOrder->load(['items']);

        return Inertia::render('Incoming/PurchaseOrder/Form', [
            'purchaseOrder' => $purchaseOrder,
            'suppliers' => Supplier::select('id', 'supplier_code', 'supplier_name', 'source')
                ->where('is_active', true)->orderBy('supplier_name')->get(),
            'parts' => Part::select('id', 'part_number', 'part_name', 'model', 'size')
                ->where('is_active', true)
                ->whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))
                ->orderBy('part_number')->get(),
            'uomCodes' => UomCatalog::codes(),
            'supplierParts' => PartSubstitute::supplierParts(),
            'activePrices' => $this->activePrices(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', PurchaseOrder::class);

        $data = $this->validateOrRemap($request);

        $currency = $this->resolveCurrency(
            $data['currency'] ?? null,
            Supplier::query()->whereKey((int) $data['supplier_id'])->value('source'),
        );

        $po = DB::transaction(function () use ($data, $request, $currency) {
            $po = PurchaseOrder::create([
                'po_no' => $data['po_no'],
                'supplier_id' => $data['supplier_id'],
                'status' => $data['status'],
                'currency' => $currency,
                'po_date' => $data['po_date'] ?? null,
                'expected_date' => $data['expected_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()?->id,
            ]);

            foreach ($data['items'] as $item) {
                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'part_id' => $item['part_id'] ?? null,
                    // Size selalu diambil dari master; nilai kiriman hanya dipakai
                    // bila master belum punya size sama sekali.
                    'size' => $this->resolveSize((int) $data['supplier_id'], (int) $item['part_id'], $item['size'] ?? null),
                    'qty' => $item['qty'],
                    'unit' => $item['unit'] ?? null,
                    'price' => $item['price'] ?? null,
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            return $po;
        });

        return redirect()->route('purchase-orders.show', $po)->with('success', __('Purchase order created.'));
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('update', $purchaseOrder);

        $data = $this->validateOrRemap($request, $purchaseOrder);

        if ((int) $data['supplier_id'] !== (int) $purchaseOrder->supplier_id) {
            throw ValidationException::withMessages([
                'supplier_id' => __('Pemasok tidak dapat diubah setelah PO disimpan.'),
            ]);
        }

        $currency = $this->resolveCurrency(
            $data['currency'] ?? null,
            Supplier::query()->whereKey((int) $data['supplier_id'])->value('source'),
        );

        DB::transaction(function () use ($purchaseOrder, $data, $request, $currency) {
            $purchaseOrder->update([
                'po_no' => $data['po_no'],
                'supplier_id' => $data['supplier_id'],
                'status' => $data['status'],
                'currency' => $currency,
                'po_date' => $data['po_date'] ?? null,
                'expected_date' => $data['expected_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'updated_by' => $request->user()?->id,
            ]);

            $purchaseOrder->items()->delete();
            foreach ($data['items'] as $item) {
                PurchaseOrderItem::create([
                    'purchase_order_id' => $purchaseOrder->id,
                    'part_id' => $item['part_id'] ?? null,
                    'size' => $this->resolveSize((int) $data['supplier_id'], (int) $item['part_id'], $item['size'] ?? null),
                    'qty' => $item['qty'],
                    'unit' => $item['unit'] ?? null,
                    'price' => $item['price'] ?? null,
                    'notes' => $item['notes'] ?? null,
                ]);
            }
        });

        return redirect()->route('purchase-orders.show', $purchaseOrder)->with('success', __('Purchase order updated.'));
    }

    public function destroy(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('delete', $purchaseOrder);

        $purchaseOrder->delete();

        return redirect()->route('purchase-orders.index')->with('success', __('Purchase order deleted.'));
    }

    /**
     * Aturan validasi PO, dipakai bersama store/update.
     *
     * @return array<string, mixed>
     */
    private function rules(Request $request, ?PurchaseOrder $purchaseOrder = null): array
    {
        $unique = $purchaseOrder
            ? Rule::unique('purchase_orders', 'po_no')->withoutTrashed()->ignore($purchaseOrder->id)
            : Rule::unique('purchase_orders', 'po_no')->withoutTrashed();

        $supplierId = (int) $request->input('supplier_id');

        return [
            'po_no' => ['required', 'string', 'max:255', $unique],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where(fn ($q) => $q->where('is_active', true))],
            'po_date' => ['nullable', 'date'],
            'expected_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'status' => ['required', 'in:draft,confirmed,cancelled'],
            'currency' => ['nullable', 'string', 'max:10'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.uid' => RowErrorKeys::rules(),
            'items.*.part_id' => ['required', 'exists:parts,id', PartTypeRule::notFg(), Rule::exists('part_substitutes', 'substitute_part_id')->where(fn ($q) => $q->where('supplier_id', $supplierId)->where('is_active', true))],
            'items.*.size' => ['nullable', 'string', 'max:100'],
            'items.*.qty' => ['required', 'numeric', 'min:0'],
            'items.*.unit' => ['nullable', 'string', 'max:20', UomCode::optional()],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ];
    }

    /**
     * Validasi PO dengan key error per baris mengikuti `uid` baris.
     *
     * @return array<string, mixed>
     */
    private function validateOrRemap(Request $request, ?PurchaseOrder $purchaseOrder = null): array
    {
        if ($request->has('po_no')) {
            $request->merge(['po_no' => trim((string) $request->input('po_no', ''))]);
        }

        try {
            return $request->validate($this->rules($request, $purchaseOrder));
        } catch (ValidationException $exception) {
            RowErrorKeys::remap($exception, (array) $request->input('items', []));
        }
    }

    /**
     * Size final satu baris PO.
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

    /**
     * Mata uang final sebuah PO.
     *
     * Isian operator menang; bila kosong, nilai mengikuti sumber supplier
     * (import -> USD, sisanya IDR). Aturan cadangan ini sama dengan yang dulu
     * dipakai halaman cetak, sehingga PO lama tetap tercetak seperti sebelumnya.
     */
    private function resolveCurrency(?string $submitted, ?string $supplierSource): string
    {
        $value = strtoupper(trim((string) $submitted));

        if ($value !== '') {
            return $value;
        }

        return $supplierSource === 'import' ? 'USD' : 'IDR';
    }

    /**
     * Harga aktif per (supplier, part): baris `part_prices` dengan `valid_from`
     * terbaru yang tidak melewati hari ini.
     *
     * @return list<array{supplier_id:int, part_id:int, price:float, currency:string}>
     */
    private function activePrices(): array
    {
        return PartPrice::query()
            ->where('is_active', true)
            ->whereDate('valid_from', '<=', now()->toDateString())
            ->orderBy('valid_from')
            ->get(['supplier_id', 'part_id', 'price', 'currency'])
            ->groupBy(fn (PartPrice $r) => $r->supplier_id.'|'.$r->part_id)
            ->map(fn ($group) => [
                'supplier_id' => (int) $group->last()->supplier_id,
                'part_id' => (int) $group->last()->part_id,
                'price' => (float) $group->last()->price,
                'currency' => (string) $group->last()->currency,
            ])
            ->values()
            ->all();
    }
}
