<?php

namespace App\Http\Controllers;

use App\Exports\ArrivalDetailExport;
use App\Exports\LocalPoExport;
use App\Models\IncomingArrival;
use App\Models\Part;
use App\Models\PartSubstitute;
use App\Models\Supplier;
use App\Rules\PartTypeRule;
use App\Rules\UomCode;
use App\Support\DocumentNumber;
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
    private function findLocalOrFail(IncomingArrival $arrival): IncomingArrival
    {
        abort_unless((bool) $arrival->is_local, 404);

        return $arrival;
    }

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', IncomingArrival::class);

        $q = strtoupper(trim((string) $request->query('search', '')));
        $supplierId = $request->query('supplier_id');

        $localPos = IncomingArrival::query()
            ->where('is_local', true)
            ->with(['supplier:id,supplier_code,supplier_name', 'items.receives'])
            ->when($supplierId, fn ($qa) => $qa->where('supplier_id', $supplierId))
            ->when($q !== '', fn ($qa) => $qa->where(function ($inner) use ($q) {
                $inner->where('po_no', 'ilike', "%{$q}%")
                    ->orWhere('invoice_no', 'ilike', "%{$q}%")
                    ->orWhere('arrival_no', 'ilike', "%{$q}%");
            }))
            ->orderByDesc('created_at')
            ->paginate(10)
            ->withQueryString();

        $localPos->getCollection()->transform(function (IncomingArrival $arrival) {
            $arrival->items_count = $arrival->items->count();
            $arrival->remaining_qty = $arrival->items->sum(function ($item) {
                $received = $item->receives->sum('qty');

                return max(0, (float) $item->qty_goods - (float) $received);
            });

            return $arrival;
        });

        return Inertia::render('Incoming/LocalPo/Index', [
            'localPos' => $localPos,
            'suppliers' => Supplier::select('id', 'supplier_code', 'supplier_name')
                ->orderBy('supplier_name')->get(),
            'filters' => $request->only('search', 'supplier_id'),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', IncomingArrival::class);

        return Inertia::render('Incoming/LocalPo/Form', [
            'arrival' => null,
            'suppliers' => Supplier::select('id', 'supplier_code', 'supplier_name', 'source')
                ->where('source', Supplier::SOURCE_LOCAL)
                ->where('is_active', true)->orderBy('supplier_name')->get(),
            'parts' => Part::select('id', 'part_number', 'part_name', 'model', 'size')
                ->where('is_active', true)
                ->whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))
                ->orderBy('part_number')->get(),
            'supplierParts' => PartSubstitute::supplierParts(),
            'uomCodes' => UomCatalog::codes(),
            'packingUnits' => UomCatalog::packingUnits(),
            'defaultUom' => UomCatalog::defaultCode(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', IncomingArrival::class);

        $request->merge(['po_no' => strtoupper(trim((string) $request->input('po_no', '')))]);
        $request->merge(['invoice_no' => strtoupper(trim((string) $request->input('invoice_no', ''))) ?: null]);

        $validated = $this->validateOrRemap($request, [
            'po_no' => ['required', 'string', 'max:255', Rule::unique('incoming_arrivals', 'po_no')],
            'invoice_no' => ['nullable', 'string', 'max:255'],
            'po_date' => ['required', 'date'],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('source', Supplier::SOURCE_LOCAL)],
            'currency' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.uid' => RowErrorKeys::rules(),
            'items.*.part_id' => ['required', 'exists:parts,id', PartTypeRule::notFg(), Rule::exists('part_substitutes', 'substitute_part_id')->where(fn ($q) => $q->where('supplier_id', (int) $request->input('supplier_id'))->where('is_active', true))],
            'items.*.size' => ['nullable', 'string', 'max:100'],
            'items.*.qty_goods' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_goods' => ['required', 'string', 'max:20', new UomCode],
            'items.*.qty_bundle' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_bundle' => ['nullable', 'string', 'max:20', Rule::in(UomCatalog::packingUnits())],
            'items.*.weight_nett' => ['nullable', 'numeric', 'min:0'],
            'items.*.weight_gross' => ['nullable', 'numeric', 'min:0'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        $currency = strtoupper(trim((string) ($validated['currency'] ?? 'IDR')));
        if ($currency === '') {
            $currency = 'IDR';
        }

        $createLocalPo = function () use ($validated, $request, $currency) {
            $arrival = IncomingArrival::create([
                'arrival_no' => IncomingArrival::generateArrivalNo('LPO'),
                'po_no' => $validated['po_no'],
                'invoice_no' => $validated['invoice_no'] ?? null,
                'invoice_date' => $validated['po_date'],
                'supplier_id' => $validated['supplier_id'],
                'currency' => $currency,
                'notes' => $validated['notes'] ?? null,
                'status' => 'pending',
                'is_local' => true,
                'arrival_type' => IncomingArrival::TYPE_LOCAL,
                'created_by' => $request->user()?->id,
            ]);

            foreach ($validated['items'] as $item) {
                $qtyGoods = (float) $item['qty_goods'];
                $unitGoods = UomCatalog::normalize((string) $item['unit_goods']);
                $weightNett = array_key_exists('weight_nett', $item) && $item['weight_nett'] !== null
                    ? (float) $item['weight_nett']
                    : (UomCatalog::isWeight($unitGoods) ? $qtyGoods : 0.0);
                $price = (float) ($item['price'] ?? 0);

                $arrival->items()->create([
                    'part_id' => (int) $item['part_id'],
                    // Size selalu diambil dari master; nilai kiriman hanya dipakai
                    // bila supplier + part belum punya size.
                    'size' => $this->resolveSize((int) $validated['supplier_id'], (int) $item['part_id'], $item['size'] ?? null),
                    'qty_goods' => $qtyGoods,
                    'unit_goods' => $unitGoods,
                    'qty_bundle' => (float) ($item['qty_bundle'] ?? 0),
                    'unit_bundle' => UomCatalog::normalize((string) ($item['unit_bundle'] ?? '')),
                    'weight_nett' => $weightNett,
                    'unit_weight' => UomCatalog::WEIGHT,
                    'weight_gross' => (float) ($item['weight_gross'] ?? 0),
                    'price' => $price,
                    'total_price' => $qtyGoods * $price,
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            return $arrival;
        };

        $arrival = DocumentNumber::retry(
            fn () => DB::transaction($createLocalPo),
            'incoming_arrivals_arrival_no_unique',
        );

        return redirect()->route('local-pos.show', $arrival)->with('success', __('Local PO created. Silakan lakukan receive.'));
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

    public function show(IncomingArrival $localPo): Response
    {
        $arrival = $this->findLocalOrFail($localPo);
        Gate::authorize('view', $arrival);

        $arrival->load(['supplier', 'items.part', 'items.receives']);

        $pending = collect($arrival->items)->map(function ($item) {
            $received = $item->receives->sum('qty');

            return [
                'item' => $item,
                'received' => (float) $received,
                'remaining' => max(0, (float) $item->qty_goods - (float) $received),
            ];
        });

        return Inertia::render('Incoming/LocalPo/Show', [
            'arrival' => $arrival,
            'pending' => $pending,
        ]);
    }

    public function edit(IncomingArrival $localPo): Response
    {
        $arrival = $this->findLocalOrFail($localPo);
        Gate::authorize('update', $arrival);

        $arrival->load(['supplier', 'items.part']);

        return Inertia::render('Incoming/LocalPo/Form', [
            'arrival' => $arrival,
            'suppliers' => Supplier::select('id', 'supplier_code', 'supplier_name', 'source')
                ->where('source', Supplier::SOURCE_LOCAL)
                ->where('is_active', true)->orderBy('supplier_name')->get(),
            'parts' => Part::select('id', 'part_number', 'part_name', 'model', 'size')
                ->where('is_active', true)
                ->whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))
                ->orderBy('part_number')->get(),
            'supplierParts' => PartSubstitute::supplierParts(),
            'uomCodes' => UomCatalog::codes(),
            'packingUnits' => UomCatalog::packingUnits(),
            'defaultUom' => UomCatalog::defaultCode(),
        ]);
    }

    public function update(Request $request, IncomingArrival $localPo): RedirectResponse
    {
        $arrival = $this->findLocalOrFail($localPo);
        Gate::authorize('update', $arrival);

        $hasInvoiceNo = $request->has('invoice_no');
        $request->merge(['po_no' => strtoupper(trim((string) $request->input('po_no', '')))]);
        if ($hasInvoiceNo) {
            $request->merge(['invoice_no' => strtoupper(trim((string) $request->input('invoice_no', ''))) ?: null]);
        }

        $validated = $this->validateOrRemap($request, [
            'po_no' => ['required', 'string', 'max:255', Rule::unique('incoming_arrivals', 'po_no')->ignore($arrival->id)],
            'invoice_no' => ['nullable', 'string', 'max:255'],
            'po_date' => ['required', 'date'],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('source', Supplier::SOURCE_LOCAL)],
            'currency' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.uid' => RowErrorKeys::rules(),
            'items.*.part_id' => ['required', 'exists:parts,id', PartTypeRule::notFg(), Rule::exists('part_substitutes', 'substitute_part_id')->where(fn ($q) => $q->where('supplier_id', (int) $request->input('supplier_id'))->where('is_active', true))],
            'items.*.size' => ['nullable', 'string', 'max:100'],
            'items.*.qty_goods' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_goods' => ['required', 'string', 'max:20', new UomCode],
            'items.*.qty_bundle' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_bundle' => ['nullable', 'string', 'max:20', Rule::in(UomCatalog::packingUnits())],
            'items.*.weight_nett' => ['nullable', 'numeric', 'min:0'],
            'items.*.weight_gross' => ['nullable', 'numeric', 'min:0'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        if ((int) $validated['supplier_id'] !== (int) $arrival->supplier_id) {
            throw ValidationException::withMessages([
                'supplier_id' => __('Pemasok tidak dapat diubah setelah PO disimpan.'),
            ]);
        }

        $blocked = DB::transaction(function () use ($arrival, $validated, $hasInvoiceNo) {
            $headerData = [
                'po_no' => $validated['po_no'],
                'invoice_date' => $validated['po_date'],
                'supplier_id' => $validated['supplier_id'],
                'currency' => strtoupper($validated['currency'] ?? 'IDR'),
                'notes' => $validated['notes'] ?? null,
            ];
            if ($hasInvoiceNo) {
                $headerData['invoice_no'] = $validated['invoice_no'] ?? null;
            }
            $arrival->update($headerData);

            $inputIds = collect($validated['items'])
                ->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

            $toDelete = $arrival->items()->whereNotIn('id', $inputIds)->get();
            foreach ($toDelete as $doomed) {
                if ($doomed->receives()->exists()) {
                    return __('Item :number sudah ada receive, tidak bisa dihapus via Edit.', ['number' => $doomed->part?->part_number]);
                }
                $doomed->delete();
            }

            foreach ($validated['items'] as $itemData) {
                $qtyGoods = (float) $itemData['qty_goods'];
                $unitGoods = UomCatalog::normalize((string) $itemData['unit_goods']);
                $price = (float) ($itemData['price'] ?? 0);

                $data = [
                    'part_id' => (int) $itemData['part_id'],
                    'size' => $this->resolveSize((int) $validated['supplier_id'], (int) $itemData['part_id'], $itemData['size'] ?? null),
                    'qty_goods' => $qtyGoods,
                    'unit_goods' => $unitGoods,
                    'unit_weight' => UomCatalog::WEIGHT,
                    'price' => $price,
                    'total_price' => $qtyGoods * $price,
                    'notes' => $itemData['notes'] ?? null,
                ];

                // Invoice No, Packing Qty, Packing Type, Net Weight, dan Gross Weight sudah tidak diisi
                // dari form. Jangan timpa nilai lama saat edit jika tidak dikirim di payload.
                if (array_key_exists('qty_bundle', $itemData)) {
                    $data['qty_bundle'] = (float) ($itemData['qty_bundle'] ?? 0);
                } elseif (empty($itemData['id'])) {
                    $data['qty_bundle'] = 0;
                }

                if (array_key_exists('unit_bundle', $itemData)) {
                    $data['unit_bundle'] = UomCatalog::normalize((string) ($itemData['unit_bundle'] ?? ''));
                } elseif (empty($itemData['id'])) {
                    $data['unit_bundle'] = null;
                }

                if (array_key_exists('weight_nett', $itemData) && $itemData['weight_nett'] !== null) {
                    $data['weight_nett'] = (float) $itemData['weight_nett'];
                } elseif (UomCatalog::isWeight($unitGoods)) {
                    $data['weight_nett'] = $qtyGoods;
                } elseif (empty($itemData['id'])) {
                    $data['weight_nett'] = 0;
                }

                if (array_key_exists('weight_gross', $itemData)) {
                    $data['weight_gross'] = (float) $itemData['weight_gross'];
                } elseif (empty($itemData['id'])) {
                    $data['weight_gross'] = 0;
                }

                if (! empty($itemData['id'])) {
                    $itemModel = $arrival->items()->findOrFail((int) $itemData['id']);
                    if ($itemModel->receives()->exists() && (int) $itemModel->part_id !== (int) $data['part_id']) {
                        return __('Item :number sudah ada receive, part tidak boleh diganti.', ['number' => $itemModel->part?->part_number]);
                    }
                    $itemModel->update($data);
                } else {
                    $arrival->items()->create($data);
                }
            }

            return null;
        });

        if ($blocked !== null) {
            return back()->withInput()->withErrors(['items' => $blocked]);
        }

        return redirect()->route('local-pos.index')->with('success', __('Local PO updated.'));
    }

    public function destroy(IncomingArrival $localPo): RedirectResponse
    {
        $arrival = $this->findLocalOrFail($localPo);
        Gate::authorize('delete', $arrival);

        if ($arrival->items()->whereHas('receives')->exists()) {
            return back()->with('error', __('Local PO tidak dapat dihapus karena sudah memiliki penerimaan. Hapus penerimaan terlebih dahulu.'));
        }

        DB::transaction(function () use ($arrival) {
            $arrival->items()->delete();
            $arrival->delete();
        });

        return redirect()->route('local-pos.index')->with('success', __('Local PO deleted.'));
    }

    public function export()
    {
        Gate::authorize('viewAny', IncomingArrival::class);

        return Excel::download(new LocalPoExport, 'local_po_'.date('Y-m-d_His').'.xlsx');
    }

    public function exportDetail(IncomingArrival $localPo)
    {
        $arrival = $this->findLocalOrFail($localPo);
        Gate::authorize('view', $arrival);

        $poNo = preg_replace('/[^A-Za-z0-9_-]/', '_', $arrival->po_no ?? $arrival->invoice_no ?? 'PO');

        return Excel::download(new ArrivalDetailExport($arrival), 'local_po_'.$poNo.'_'.date('Y-m-d').'.xlsx');
    }
}
