<?php

namespace App\Http\Controllers;

use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\Location;
use App\Models\PartSubstitute;
use App\Rules\UomCode;
use App\Services\ReceiveMaterialService;
use App\Support\DocumentNumber;
use App\Support\PurchaseOrderLimit;
use App\Support\QrSvg;
use App\Support\UomCatalog;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReceiveController extends Controller
{
    public function __construct(protected ReceiveMaterialService $receiveService) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', IncomingReceive::class);

        $arrivalType = (string) $request->input('arrival_type', '');
        $arrivalType = in_array($arrivalType, IncomingArrival::TYPES, true) ? $arrivalType : '';

        $arrivals = IncomingArrival::query()
            ->with([
                'supplier:id,supplier_code,supplier_name',
                'subcontractor:id,subcontractor_code,subcontractor_name',
                'customer:id,customer_code,customer_name',
                'items.receives',
            ])
            ->when($arrivalType !== '', fn ($q) => $q->where('arrival_type', $arrivalType))
            ->get()
            ->map(function (IncomingArrival $arrival) {
                $remaining = $arrival->items->sum(fn ($item) => $this->receiveService->remainingQty($item));
                $arrival->remaining_qty = $remaining;
                $arrival->pending_items_count = $arrival->items->filter(fn ($item) => $this->receiveService->remainingQty($item) > 0)->count();

                return $arrival;
            })
            ->filter(fn ($arrival) => $arrival->remaining_qty > 0)
            ->values();

        return Inertia::render('Incoming/Receive/Index', [
            'pendingArrivals' => $arrivals,
            'filters' => [
                'arrival_type' => $arrivalType !== '' ? $arrivalType : null,
            ],
        ]);
    }

    public function show(IncomingArrival $arrival): Response
    {
        Gate::authorize('viewAny', IncomingReceive::class);

        $arrival->load([
            'supplier',
            'subcontractor',
            'customer',
            'trucking',
            'purchaseOrder',
            'items.part',
            'items.receives',
            'containers.inspection',
        ]);

        $this->attachMaterialGroupLabels($arrival);

        $pending = collect($arrival->items)->map(function ($item) {
            return [
                'item' => $item,
                'planned' => $this->receiveService->plannedQuantity($item),
                'received' => $this->receiveService->receivedQuantity($item),
                'remaining' => $this->receiveService->remainingQty($item),
            ];
        });

        return Inertia::render('Incoming/Receive/Show', [
            'arrival' => $arrival,
            'pending' => $pending,
            'weightUnit' => UomCatalog::WEIGHT,
        ]);
    }

    public function create(IncomingArrivalItem $arrivalItem): Response|RedirectResponse
    {
        Gate::authorize('create', IncomingReceive::class);

        $arrivalItem->load(['part.uom', 'arrival.supplier', 'arrival.subcontractor', 'arrival.customer', 'arrival.purchaseOrder', 'receives']);
        $this->attachMaterialGroupLabel($arrivalItem);

        if ($arrivalItem->iqc_status === 'rejected' || $arrivalItem->arrival?->iqc_status === 'rejected') {
            abort(422, __('Material ini ditolak oleh tim Quality.'));
        }

        if ($arrivalItem->iqc_status === 'pending' && $arrivalItem->arrival?->iqc_status === 'pending') {
            // Ditandai untuk info, tetap izinkan receive pada alur development/legacy test
        }

        $remaining = $this->receiveService->remainingQty($arrivalItem);
        $totalReceived = $this->receiveService->receivedQuantity($arrivalItem);
        $poLimit = PurchaseOrderLimit::receiveLimit($arrivalItem);
        $maxReceivable = $poLimit === null ? $remaining : min($remaining, $poLimit['remaining']);

        if ($remaining <= 1e-9 || $maxReceivable <= 1e-9) {
            return redirect()
                ->route('receive.show', $arrivalItem->arrival_id)
                ->with('error', __('Item ini sudah selesai diterima seluruhnya.'));
        }

        return Inertia::render('Incoming/Receive/Form', [
            'arrivalItem' => $arrivalItem,
            'remainingQty' => $remaining,
            'remainingGoodsQty' => $this->receiveService->remainingGoodsQty($arrivalItem),
            'remainingNetWeight' => $this->receiveService->remainingNetWeight($arrivalItem),
            'poLimit' => $poLimit,
            'maxReceivable' => $maxReceivable,
            'totalPlanned' => $this->receiveService->plannedQuantity($arrivalItem),
            'totalReceived' => $totalReceived,
            'weightBasis' => $this->receiveService->usesWeightBasis($arrivalItem),
            'requiresNetWeight' => $this->receiveService->requiresNetWeight($arrivalItem),
            'isLocal' => (bool) $arrivalItem->arrival?->is_local,
            'uomCodes' => UomCatalog::codes(),
            'packingUnits' => UomCatalog::packingUnits(),
            'packingTypes' => UomCatalog::packingTypes(),
            'weightUnit' => UomCatalog::WEIGHT,
            'locations' => $this->activeLocations(),
            'defaultLocation' => $this->bulkAreaCode(),
            'section1Prefill' => $this->resolveSection1Prefill($arrivalItem),
        ]);
    }

    public function store(Request $request, IncomingArrivalItem $arrivalItem): RedirectResponse
    {
        $arrivalItem->loadMissing(['arrival', 'part']);
        Gate::authorize('create', IncomingReceive::class);

        if ($arrivalItem->iqc_status === 'rejected' || $arrivalItem->arrival?->iqc_status === 'rejected') {
            return back()->withInput()->withErrors([
                'tags' => __('Material ini ditolak oleh tim Quality.'),
            ]);
        }

        $weightBasis = $this->receiveService->usesWeightBasis($arrivalItem);
        $requiresNetWeight = $this->receiveService->requiresNetWeight($arrivalItem);

        $validated = $request->validate([
            'receive_date' => ['required', 'date'],
            'invoice_no' => ['nullable', 'string', 'max:255'],
            'truck_no' => ['required', 'string', 'max:1000'],
            'driver_name' => ['nullable', 'string', 'max:1000'],
            'location_code' => $this->locationRule(),
            'pen_no' => ['nullable', 'string', 'max:255'],
            'pen_date' => ['nullable', 'date'],
            'aju_no' => ['nullable', 'string', 'max:255'],
            'aju_date' => ['nullable', 'date'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            'tags' => ['required', 'array', 'min:1'],
            'tags.*.tag' => ['nullable', 'string', 'max:255'],
            'tags.*.qty' => ['required', 'numeric', 'min:0.0001'],
            'tags.*.bundle_count' => ['nullable', 'numeric', 'min:0'],
            'tags.*.bundle_qty' => ['nullable', 'numeric', 'min:0'],
            'tags.*.bundle_unit' => ['nullable', 'string', 'max:50'],
            'tags.*.packing_count' => ['nullable', 'numeric', 'min:0'],
            'tags.*.packing_type' => ['nullable', 'string', 'max:50'],
            'tags.*.packing_qty' => ['nullable', 'numeric', 'min:0'],
            'tags.*.net_weight' => $requiresNetWeight
                ? ['required', 'numeric', 'min:0.0001']
                : ['nullable', 'numeric'],
            'tags.*.gross_weight' => ['nullable', 'numeric'],
            'tags.*.qty_unit' => ['required', 'string', 'max:20', new UomCode],
            'tags.*.packings' => ['nullable', 'array'],
            'tags.*.packings.*.packing_no' => ['nullable', 'string', 'max:100'],
            'tags.*.packings.*.sequence' => ['nullable', 'integer'],
            'tags.*.packings.*.qty' => ['nullable', 'numeric', 'min:0'],
            'tags.*.packings.*.uom' => ['nullable', 'string', 'max:20'],
            'tags.*.packings.*.net_weight' => ['nullable', 'numeric', 'min:0'],
            'tags.*.packings.*.gross_weight' => ['nullable', 'numeric', 'min:0'],
            // Baris packing kosong (tanpa qty dan tanpa berat) tidak boleh
            // tersimpan: label dan layar issue membacanya sebagai packing nyata,
            // sehingga bundle berisi 3 coil bisa tercetak "8 COIL".
            'tags.*.packings.*' => [function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_array($value)) {
                    return;
                }

                $qty = (float) ($value['qty'] ?? 0);
                $netWeight = is_numeric($value['net_weight'] ?? null) ? (float) $value['net_weight'] : 0.0;

                if ($qty <= 0 && $netWeight <= 0) {
                    $fail(__('Baris packing tanpa qty dan tanpa berat bersih tidak boleh disimpan.'));
                }
            }],
        ]);

        // Total yang diminta sesuai basis item (KGM untuk incoming, qty untuk local).
        $totalRequested = $weightBasis
            ? collect($validated['tags'])->sum(fn ($t) => (float) ($t['net_weight'] ?? $t['qty']))
            : collect($validated['tags'])->sum('qty');
        $unitLabel = $weightBasis
            ? UomCatalog::WEIGHT
            : (UomCatalog::normalize($arrivalItem->unit_goods) ?? 'qty');

        $goodsUnit = UomCatalog::normalize($arrivalItem->unit_goods) ?? UomCatalog::WEIGHT;
        $receiveAt = Carbon::parse($validated['receive_date'])->setTimeFromTimeString(now()->format('H:i:s'));
        $truckNo = $this->normalizeMultiValues($validated['truck_no'] ?? null, true);
        if ($truckNo === null) {
            throw ValidationException::withMessages([
                'truck_no' => __('No. Truk wajib diisi.'),
            ]);
        }
        $driverName = $this->normalizeMultiValues($validated['driver_name'] ?? null, false);
        $locationCode = $this->normalizeLocationCode($validated['location_code'] ?? null);
        $idempotencyKey = trim((string) ($validated['idempotency_key'] ?? ''));
        $idempotencyKey = $idempotencyKey !== '' ? $idempotencyKey : null;

        DB::transaction(function () use ($validated, $arrivalItem, $goodsUnit, $receiveAt, $truckNo, $driverName, $weightBasis, $locationCode, $totalRequested, $unitLabel, $idempotencyKey) {
            $arrivalItem = IncomingArrivalItem::query()
                ->with(['arrival', 'part', 'receives'])
                ->lockForUpdate()
                ->findOrFail($arrivalItem->id);

            if ($idempotencyKey !== null) {
                $alreadySaved = IncomingReceive::query()
                    ->where('arrival_item_id', $arrivalItem->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->exists();

                if ($alreadySaved) {
                    return;
                }
            }

            $remainingQty = $this->receiveService->remainingQty($arrivalItem);
            if ($remainingQty <= 1e-9) {
                throw ValidationException::withMessages([
                    'tags' => __('Item ini sudah selesai diterima seluruhnya.'),
                ]);
            }

            $this->receiveService->ensureTagsUniqueForArrivalItem($arrivalItem, $validated['tags'], 'tags');

            if ($totalRequested > $remainingQty + 1e-9) {
                throw ValidationException::withMessages([
                    'tags' => __('Total (:total :unit) melebihi sisa (:remaining :unit).', ['total' => $totalRequested, 'unit' => $unitLabel, 'remaining' => $remainingQty]),
                ]);
            }

            $poLimit = PurchaseOrderLimit::receiveLimit($arrivalItem);
            if ($poLimit !== null && $totalRequested > $poLimit['remaining'] + 1e-9) {
                throw ValidationException::withMessages([
                    'tags' => __('Total (:total :unit) melebihi qty PO (:po :unit). Sisa yang boleh diterima :remaining :unit.', [
                        'total' => $totalRequested,
                        'unit' => $unitLabel,
                        'po' => $poLimit['po_qty'],
                        'remaining' => $poLimit['remaining'],
                    ]),
                ]);
            }

            $partId = $this->receiveService->resolvePartId($arrivalItem);
            $submittedInvoice = trim((string) ($validated['invoice_no'] ?? ''));
            $invoiceNo = ($arrivalItem->arrival?->is_local && blank($arrivalItem->arrival?->invoice_no) && $submittedInvoice !== '')
                ? strtoupper($submittedInvoice)
                : $arrivalItem->arrival?->invoice_no;

            foreach ($validated['tags'] as $tagData) {
                if (! UomCatalog::areEquivalent((string) $tagData['qty_unit'], $goodsUnit)) {
                    throw ValidationException::withMessages([
                        'tags' => __('Unit qty tidak sesuai. Item ini menggunakan unit :unit.', ['unit' => $goodsUnit]),
                    ]);
                }

                // Berat bersih (KGM): jika diisi pakai nilai input, jika kosong dihitung dari
                // ((Total Net Weight Part / Total Qty Barang) × Qty)
                $netWeight = isset($tagData['net_weight']) && $tagData['net_weight'] !== null && $tagData['net_weight'] !== ''
                    ? (float) $tagData['net_weight']
                    : ($this->calculateNetWeightFromQty($arrivalItem, (float) $tagData['qty']) ?? ($weightBasis ? (float) $tagData['qty'] : null));

                $tag = $this->receiveService->normalizeTag($tagData['tag'] ?? null);

                $receive = $arrivalItem->receives()->create([
                    'part_id' => $partId,
                    'tag' => $tag,
                    'qty' => $tagData['qty'],
                    'bundle_count' => $tagData['bundle_count'] ?? $tagData['bundle_qty'] ?? null,
                    'bundle_qty' => $tagData['bundle_count'] ?? $tagData['bundle_qty'] ?? null,
                    'bundle_unit' => UomCatalog::normalize($tagData['bundle_unit'] ?? null),
                    'packing_count' => $tagData['packing_count'] ?? 1,
                    'packing_type' => UomCatalog::normalize($tagData['packing_type'] ?? null),
                    'packing_qty' => $tagData['packing_qty'] ?? null,
                    'weight' => $netWeight,
                    'net_weight' => $netWeight,
                    'gross_weight' => $tagData['gross_weight'] ?? null,
                    'qty_unit' => $goodsUnit,
                    'qc_status' => 'pass',
                    'idempotency_key' => $idempotencyKey,
                    'invoice_no' => $invoiceNo,
                    'truck_no' => $truckNo,
                    'driver_name' => $driverName,
                    'location_code' => $locationCode,
                    'ata_date' => $receiveAt,
                ]);

                $resolved = $this->receiveService->resolveReceiveTag($tag, (int) $receive->id, $receiveAt);
                if ($resolved !== null && $receive->tag !== $resolved) {
                    $receive->update(['tag' => $resolved]);
                }

                if (! empty($tagData['packings']) && is_array($tagData['packings'])) {
                    $currentTag = $receive->tag ?: 'TAG';
                    foreach ($tagData['packings'] as $pIdx => $pData) {
                        $seq = (int) ($pData['sequence'] ?? ($pIdx + 1));
                        $rawNo = ! empty($pData['packing_no']) ? trim((string) $pData['packing_no']) : '';
                        $pNo = ($rawNo === '' || $rawNo === "{$currentTag}/{$seq}")
                            ? "{$currentTag}-{$seq}"
                            : $rawNo;

                        $packingQty = (float) ($pData['qty'] ?? 0);
                        $packingNetWeight = isset($pData['net_weight']) && $pData['net_weight'] !== '' && $pData['net_weight'] !== null
                            ? (float) $pData['net_weight']
                            : $this->calculateNetWeightFromQty($arrivalItem, $packingQty);

                        $receive->packings()->create([
                            'packing_no' => $pNo,
                            'sequence' => $seq,
                            'qty' => $packingQty,
                            'uom' => ! empty($pData['uom']) ? UomCatalog::normalize($pData['uom']) : $goodsUnit,
                            'net_weight' => $packingNetWeight,
                            'gross_weight' => isset($pData['gross_weight']) && $pData['gross_weight'] !== '' ? (float) $pData['gross_weight'] : null,
                        ]);
                    }
                }

                $this->receiveService->postStock($receive);
            }

            // PEN/AJU diisi saat penerimaan, tetapi tetap milik dokumen kedatangan.
            $arrival = $arrivalItem->arrival;
            if ($arrival !== null) {
                $arrival->update([
                    'pen_no' => array_key_exists('pen_no', $validated) ? $validated['pen_no'] : $arrival->pen_no,
                    'pen_date' => array_key_exists('pen_date', $validated) ? $validated['pen_date'] : $arrival->pen_date,
                    'aju_no' => array_key_exists('aju_no', $validated) ? $validated['aju_no'] : $arrival->aju_no,
                    'aju_date' => array_key_exists('aju_date', $validated) ? $validated['aju_date'] : $arrival->aju_date,
                ]);
            }
        });

        $arrival = $arrivalItem->arrival()->with('items.receives')->first();
        if ($arrival) {
            $isComplete = ! $this->receiveService->hasPendingReceives($arrival);
            if ($isComplete && empty($arrival->transaction_no)) {
                DocumentNumber::retry(function () use ($arrival, $receiveAt): void {
                    $arrival->transaction_no = IncomingArrival::generateTransactionNo($receiveAt->toDateString());
                    $arrival->save();
                }, 'incoming_arrivals_transaction_no_unique');
            }
            $message = $isComplete
                ? __('Invoice complete receive. Transaction No: :number', ['number' => $arrival->transaction_no])
                : __('TAG tersimpan. Masih ada pending.');

            return redirect()
                ->route('receive.show', $arrival)->with('success', $message);
        }

        return redirect()->route('receive.index')->with('success', __('TAG tersimpan.'));
    }

    public function printLabel(IncomingReceive $receive)
    {
        Gate::authorize('view', $receive);

        $receive->load([
            'arrivalItem.part',
            'arrivalItem.arrival.supplier',
            'arrivalItem.arrival.subcontractor',
            'arrivalItem.arrival.customer',
            'packings' => fn ($query) => $query->orderBy('sequence'),
        ]);

        $arrivalItem = $receive->arrivalItem;
        $arrival = $arrivalItem?->arrival;
        $part = $arrivalItem?->part;

        $receivedAt = $receive->ata_date ?? now();
        $monthNumber = (int) $receivedAt->format('m');

        $goodsUnit = UomCatalog::normalize($arrivalItem?->unit_goods ?? $receive->qty_unit) ?? UomCatalog::PIECE;
        $weightBasis = $this->receiveService->usesWeightOnLabel($receive);

        // Payload QR — standar scan app: identify part + tag + receive.
        $payload = [
            'tag' => (string) ($receive->tag ?? ''),
            'receive_id' => (int) $receive->id,
            'part_id' => (int) ($arrivalItem?->part_id ?? 0),
            'part_no' => (string) ($part?->part_number ?? ''),
            'part_name' => (string) ($part?->part_name ?? ''),
            'qty' => (float) $receive->qty,
            'net_weight' => (float) ($receive->net_weight ?? 0),
            'qty_unit' => (string) ($receive->qty_unit ?? $arrivalItem?->unit_goods ?? ''),
            'invoice' => (string) ($receive->invoice_no ?: $arrival?->invoice_no ?? '-'),
            'supplier' => (string) ($arrival?->senderName() ?? '-'),
            'arrival_type' => (string) ($arrival?->resolvedArrivalType() ?? IncomingArrival::TYPE_IMPORT),
        ];

        $qrSvg = QrSvg::make(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 390, 0);

        return view('receives.label', compact('receive', 'arrivalItem', 'arrival', 'part', 'qrSvg', 'monthNumber', 'goodsUnit', 'weightBasis'));
    }

    public function edit(IncomingReceive $receive): Response
    {
        Gate::authorize('update', $receive);

        $receive->load(['arrivalItem.part', 'arrivalItem.arrival.supplier', 'arrivalItem.arrival.subcontractor', 'arrivalItem.arrival.customer']);

        return Inertia::render('Incoming/Receive/Edit', [
            'receive' => $receive,
            'arrivalItem' => $receive->arrivalItem,
            'weightBasis' => $this->receiveService->usesWeightBasisItem($receive),
            'requiresNetWeight' => $this->receiveService->requiresNetWeightItem($receive),
            'isLocal' => (bool) $receive->arrivalItem?->arrival?->is_local,
            'uomCodes' => UomCatalog::codes(),
            'packingUnits' => UomCatalog::packingUnits(),
            'packingTypes' => UomCatalog::packingTypes(),
            'weightUnit' => UomCatalog::WEIGHT,
            'locations' => $this->activeLocations(),
        ]);
    }

    public function update(Request $request, IncomingReceive $receive): RedirectResponse
    {
        $receive->load(['arrivalItem.arrival', 'arrivalItem.part']);
        Gate::authorize('update', $receive);

        $weightBasis = $this->receiveService->usesWeightBasisItem($receive);
        $requiresNetWeight = $this->receiveService->requiresNetWeightItem($receive);

        $validated = $request->validate([
            'receive_date' => ['required', 'date'],
            'invoice_no' => ['nullable', 'string', 'max:255'],
            'tag' => ['nullable', 'string', 'max:255'],
            'truck_no' => ['nullable', 'string', 'max:1000'],
            'driver_name' => ['nullable', 'string', 'max:1000'],
            'location_code' => $this->locationRule(),
            'pen_no' => ['nullable', 'string', 'max:255'],
            'pen_date' => ['nullable', 'date'],
            'aju_no' => ['nullable', 'string', 'max:255'],
            'aju_date' => ['nullable', 'date'],
            'qty' => ['required', 'numeric', 'min:0.0001'],
            'bundle_count' => ['nullable', 'numeric', 'min:0'],
            'bundle_qty' => ['nullable', 'numeric', 'min:0'],
            'bundle_unit' => ['nullable', 'string', 'max:50'],
            'packing_count' => ['nullable', 'numeric', 'min:0'],
            'packing_type' => ['nullable', 'string', 'max:50'],
            'packing_qty' => ['nullable', 'numeric', 'min:0'],
            'net_weight' => $requiresNetWeight
                ? ['required', 'numeric', 'min:0.0001']
                : ['nullable', 'numeric'],
            'gross_weight' => ['nullable', 'numeric'],
        ]);

        $arrivalItem = $receive->arrivalItem;
        $goodsUnit = UomCatalog::normalize($arrivalItem->unit_goods) ?? UomCatalog::WEIGHT;

        $tag = $this->receiveService->normalizeTag($validated['tag'] ?? null);
        if ($tag !== null) {
            $this->receiveService->ensureTagsUniqueForArrivalItem($arrivalItem, [['tag' => $tag]], 'tag', (int) $receive->id);
        }

        $receiveAt = Carbon::parse($validated['receive_date'])->setTimeFromTimeString(now()->format('H:i:s'));
        $netWeight = isset($validated['net_weight']) && $validated['net_weight'] !== null && $validated['net_weight'] !== ''
            ? (float) $validated['net_weight']
            : ($this->calculateNetWeightFromQty($arrivalItem, (float) $validated['qty']) ?? ($weightBasis ? (float) $validated['qty'] : null));

        $requestedQty = $weightBasis ? (float) $netWeight : (float) $validated['qty'];
        $poLimit = PurchaseOrderLimit::receiveLimit($arrivalItem, (int) $receive->id);
        if ($poLimit !== null && $requestedQty > $poLimit['remaining'] + 1e-9) {
            return back()->withInput()->withErrors([
                'qty' => __('Total (:total :unit) melebihi qty PO (:po :unit). Sisa yang boleh diterima :remaining :unit.', [
                    'total' => $requestedQty,
                    'unit' => $weightBasis ? UomCatalog::WEIGHT : $goodsUnit,
                    'po' => $poLimit['po_qty'],
                    'remaining' => $poLimit['remaining'],
                ]),
            ]);
        }

        DB::transaction(function () use ($receive, $validated, $tag, $goodsUnit, $receiveAt, $netWeight, $arrivalItem) {
            // Reverse old stock contribution before mutating.
            $this->receiveService->reverseStock($receive);

            $receive->update([
                ...(array_key_exists('location_code', $validated)
                    ? ['location_code' => $this->normalizeLocationCode($validated['location_code'])]
                    : []),
                ...(array_key_exists('invoice_no', $validated) && $arrivalItem->arrival?->is_local && blank($arrivalItem->arrival?->invoice_no)
                    ? ['invoice_no' => trim((string) ($validated['invoice_no'] ?? '')) !== '' ? strtoupper(trim((string) $validated['invoice_no'])) : null]
                    : []),
                'tag' => $tag,
                'qty' => $validated['qty'],
                'bundle_count' => $validated['bundle_count'] ?? $validated['bundle_qty'] ?? null,
                'bundle_qty' => $validated['bundle_count'] ?? $validated['bundle_qty'] ?? null,
                'bundle_unit' => UomCatalog::normalize($validated['bundle_unit'] ?? null),
                'packing_count' => $validated['packing_count'] ?? 1,
                'packing_type' => UomCatalog::normalize($validated['packing_type'] ?? null),
                'packing_qty' => $validated['packing_qty'] ?? null,
                'weight' => $netWeight,
                'net_weight' => $netWeight,
                'gross_weight' => $validated['gross_weight'] ?? null,
                'qty_unit' => $goodsUnit,
                'qc_status' => 'pass',
                'truck_no' => $this->normalizeMultiValues($validated['truck_no'] ?? null, true),
                ...(array_key_exists('driver_name', $validated)
                    ? ['driver_name' => $this->normalizeMultiValues($validated['driver_name'], false)]
                    : []),
                'ata_date' => $receiveAt,
            ]);

            $resolved = $this->receiveService->resolveReceiveTag($tag, (int) $receive->id, $receiveAt);
            if ($resolved !== null && $receive->tag !== $resolved) {
                $receive->update(['tag' => $resolved]);
            }

            $currentTag = $receive->tag ?: 'TAG';
            foreach ($receive->packings()->get() as $packing) {
                $expectedNo = "{$currentTag}-{$packing->sequence}";
                if ($packing->packing_no !== $expectedNo) {
                    $packing->update(['packing_no' => $expectedNo]);
                }
            }

            $this->receiveService->postStock($receive);

            $arrival = $arrivalItem->arrival;
            if ($arrival !== null) {
                $arrival->update([
                    'pen_no' => array_key_exists('pen_no', $validated) ? $validated['pen_no'] : $arrival->pen_no,
                    'pen_date' => array_key_exists('pen_date', $validated) ? $validated['pen_date'] : $arrival->pen_date,
                    'aju_no' => array_key_exists('aju_no', $validated) ? $validated['aju_no'] : $arrival->aju_no,
                    'aju_date' => array_key_exists('aju_date', $validated) ? $validated['aju_date'] : $arrival->aju_date,
                ]);
            }
        });

        return redirect()
            ->route('receive.show', $arrivalItem->arrival)->with('success', __('Receive updated.'));
    }

    public function destroy(IncomingReceive $receive): RedirectResponse
    {
        $receive->load(['arrivalItem.arrival']);
        Gate::authorize('delete', $receive);

        DB::transaction(function () use ($receive) {
            $this->receiveService->reverseStock($receive);
            $receive->delete();
        });

        return redirect()
            ->route('receive.show', $receive->arrivalItem->arrival)->with('success', __('Receive :tag deleted.', ['tag' => $receive->tag]));
    }

    /**
     * Lokasi aktif untuk dropdown penerimaan.
     *
     * @return list<array{code: string, name: string}>
     */
    private function activeLocations(): array
    {
        return Location::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['code', 'name'])
            ->map(fn (Location $location) => ['code' => $location->code, 'name' => $location->name])
            ->all();
    }

    /** Lokasi bersifat opsional dan harus ada di master serta masih aktif. */
    private function locationRule(): array
    {
        return ['nullable', 'string', 'max:40', Rule::exists('locations', 'code')->where('is_active', true)];
    }

    /**
     * Lengkapi label kelompok material untuk halaman detail penerimaan.
     *
     * Kelompok material ("STEEL IN SHEET", "STEEL IN COIL", ...) berasal dari
     * pemetaan substitute supplier, bukan dari part number. Data lama sempat
     * menyimpan part number di kolom `material_group`, jadi nilainya diganti
     * bila kosong atau sama dengan part number.
     */
    private function attachMaterialGroupLabels(IncomingArrival $arrival): void
    {
        $supplierId = $arrival->supplier_id;

        $partIds = $arrival->items
            ->pluck('part_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $groups = $partIds === [] || $supplierId === null
            ? collect()
            : PartSubstitute::query()
                ->where('is_active', true)
                ->where('supplier_id', $supplierId)
                ->whereIn('substitute_part_id', $partIds)
                ->orderByRaw("NULLIF(TRIM(COALESCE(material_group, '')), '') IS NULL")
                ->get(['substitute_part_id', 'material_group'])
                ->mapWithKeys(fn (PartSubstitute $mapping): array => [
                    (int) $mapping->substitute_part_id => trim((string) $mapping->material_group),
                ]);

        foreach ($arrival->items as $item) {
            $item->setAttribute('material_group_label', $this->resolveMaterialGroupLabel($item, $groups));
        }
    }

    /** Versi satu item, dipakai form penerimaan. */
    private function attachMaterialGroupLabel(IncomingArrivalItem $item): void
    {
        $supplierId = $item->arrival?->supplier_id;

        $mapped = $supplierId === null || $item->part_id === null
            ? ''
            : trim((string) PartSubstitute::query()
                ->where('is_active', true)
                ->where('supplier_id', $supplierId)
                ->where('substitute_part_id', $item->part_id)
                ->orderByRaw("NULLIF(TRIM(COALESCE(material_group, '')), '') IS NULL")
                ->value('material_group'));

        $item->setAttribute('material_group_label', $this->resolveMaterialGroupLabel($item, collect([
            (int) $item->part_id => $mapped,
        ])));
    }

    /**
     * Label kelompok: pakai nilai tersimpan bila bukan part number, jika tidak
     * pakai hasil pemetaan supplier.
     */
    private function resolveMaterialGroupLabel(IncomingArrivalItem $item, Collection $groups): ?string
    {
        $stored = trim((string) ($item->material_group ?? ''));
        $partNumber = trim((string) ($item->part?->part_number ?? ''));
        $mapped = (string) $groups->get((int) $item->part_id, '');

        $label = $stored !== '' && $stored !== $partNumber ? $stored : $mapped;

        return $label !== '' ? $label : null;
    }

    /**
     * Lokasi penampungan awal. Default BULK-AREA; kalau master belum punya,
     * biarkan kosong agar validasi lokasi tidak memblokir penerimaan.
     */
    private function bulkAreaCode(): ?string
    {
        return Location::query()
            ->where('code', 'BULK-AREA')
            ->where('is_active', true)
            ->value('code');
    }

    private function normalizeLocationCode(?string $code): ?string
    {
        $trimmed = trim((string) $code);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Normalisasi nilai teks multi-entri (dipisah koma / titik koma / baris baru).
     */
    private function normalizeMultiValues(?string $raw, bool $uppercase = false): ?string
    {
        if ($raw === null) {
            return null;
        }

        $parts = preg_split('/[,;\r\n]+/', $raw) ?: [];
        $normalized = [];
        $seen = [];

        foreach ($parts as $part) {
            $item = trim(preg_replace('/\s+/', ' ', $part) ?? '');
            if ($item === '') {
                continue;
            }
            if ($uppercase) {
                $item = strtoupper($item);
                $dedupeKey = $item;
                if (isset($seen[$dedupeKey])) {
                    continue;
                }
                $seen[$dedupeKey] = true;
            }
            $normalized[] = $item;
        }

        return $normalized === [] ? null : implode(', ', $normalized);
    }

    /**
     * Nilai bawaan Bagian 1 (Informasi Penerimaan) dari receive terakhir
     * pada kedatangan / nomor faktur yang sama agar operator tidak mengetik ulang.
     *
     * @return array{
     *     prefilled: bool,
     *     receive_date: ?string,
     *     truck_no: string,
     *     driver_name: string,
     *     location_code: ?string,
     *     pen_no: string,
     *     pen_date: string,
     *     aju_no: string,
     *     aju_date: string,
     * }
     */
    private function resolveSection1Prefill(IncomingArrivalItem $arrivalItem): array
    {
        $arrival = $arrivalItem->arrival;

        $latest = IncomingReceive::query()
            ->whereHas('arrivalItem', fn ($q) => $q->where('arrival_id', $arrivalItem->arrival_id))
            ->with('arrivalItem.arrival')
            ->orderByDesc('id')
            ->first();

        $invoiceNo = trim((string) ($arrival?->invoice_no ?? ''));
        if ($latest === null && $invoiceNo !== '') {
            $needle = mb_strtolower($invoiceNo);
            $latest = IncomingReceive::query()
                ->where(function ($q) use ($needle) {
                    $q->whereRaw("LOWER(TRIM(COALESCE(invoice_no, ''))) = ?", [$needle])
                        ->orWhereHas('arrivalItem.arrival', fn ($a) => $a->whereRaw("LOWER(TRIM(COALESCE(invoice_no, ''))) = ?", [$needle]));
                })
                ->with('arrivalItem.arrival')
                ->orderByDesc('id')
                ->first();
        }

        $latestArrival = $latest?->arrivalItem?->arrival;

        return [
            'prefilled' => $latest !== null,
            'receive_date' => $latest?->ata_date?->toDateString(),
            'truck_no' => (string) ($latest?->truck_no ?? ''),
            'driver_name' => (string) ($latest?->driver_name ?? ''),
            'location_code' => $latest?->location_code ?? $this->bulkAreaCode(),
            'pen_no' => (string) ($arrival?->pen_no ?? $latestArrival?->pen_no ?? ''),
            'pen_date' => $arrival?->pen_date?->toDateString()
                ?? $latestArrival?->pen_date?->toDateString()
                ?? '',
            'aju_no' => (string) ($arrival?->aju_no ?? $latestArrival?->aju_no ?? ''),
            'aju_date' => $arrival?->aju_date?->toDateString()
                ?? $latestArrival?->aju_date?->toDateString()
                ?? '',
        ];
    }

    /**
     * Hitung net weight proporsional dari qty:
     * ((Total Net Weight per Part No / Total Qty Barang) × Qty).
     */
    private function calculateNetWeightFromQty(IncomingArrivalItem $arrivalItem, float $qty): ?float
    {
        if ($qty <= 0) {
            return null;
        }

        $totalNet = (float) ($arrivalItem->weight_nett ?? 0);
        $totalQty = (float) ($arrivalItem->qty_goods ?? 0);

        if ($totalNet > 0 && $totalQty > 0) {
            return round(($totalNet / $totalQty) * $qty, 4);
        }

        return null;
    }
}
