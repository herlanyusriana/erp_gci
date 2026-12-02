<?php

namespace App\Services;

use App\Models\ConfigMaster;
use App\Models\Delivery;
use App\Models\DeliveryScan;
use App\Models\IncomingArrival;
use App\Models\IncomingReceive;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\ProductionResult;
use App\Models\WorkOrderConsumption;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class LabelHistoryService
{
    /**
     * Lacak riwayat lengkap produksi & asal bahan baku dari string QR / tag fisik.
     *
     * Mendukung:
     * - QR label produksi FG / WIP (`{type:"fg"|"wip", result_id, result_ids}`)
     * - QR label pengiriman lorry (`{type:"delivery_label", delivery_no, ...}`)
     * - QR label receive material (`{tag, receive_id, ...}`)
     * - Tag polos (`WO-...#PART#R19`, tag RM/coil, nomor DO)
     *
     * @return array<string, mixed>|null
     */
    public function resolve(string $rawCode): ?array
    {
        $trimmed = trim($rawCode);
        if ($trimmed === '') {
            return null;
        }

        $timezone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', config('app.timezone', 'Asia/Jakarta'));

        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return $this->resolveDecodedPayload($decoded, $trimmed, $timezone);
            }
        }

        return $this->resolvePlainCode($trimmed, $timezone);
    }

    /** @param  array<string, mixed>  $payload */
    private function resolveDecodedPayload(array $payload, string $rawCode, string $timezone): ?array
    {
        $type = strtolower(trim((string) ($payload['type'] ?? '')));

        if ($type === 'delivery_label') {
            $deliveryNo = trim((string) ($payload['delivery_no'] ?? ''));

            return $deliveryNo !== ''
                ? $this->resolveByDelivery($deliveryNo, $payload, $rawCode, $timezone)
                : null;
        }

        if ($type === 'fg' || $type === 'wip') {
            $ids = collect($payload['result_ids'] ?? [])
                ->when(isset($payload['result_id']), fn (Collection $c): Collection => $c->push($payload['result_id']))
                ->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();

            return $ids !== []
                ? $this->resolveByProductionIds($ids, $type, $rawCode, $timezone)
                : null;
        }

        $receiveId = isset($payload['receive_id']) ? (int) $payload['receive_id'] : 0;
        $tag = trim((string) ($payload['tag'] ?? ''));
        $partId = isset($payload['part_id']) ? (int) $payload['part_id'] : null;

        if ($receiveId > 0) {
            return $this->resolveByReceiveId($receiveId, $tag !== '' ? $tag : null, $rawCode, $timezone);
        }

        if ($tag !== '') {
            return $this->resolveByTag($tag, $partId, $rawCode, $timezone);
        }

        return null;
    }

    private function resolvePlainCode(string $code, string $timezone): ?array
    {
        if (str_starts_with(strtoupper($code), 'DO-')) {
            $delivery = $this->resolveByDelivery($code, [], $code, $timezone);
            if ($delivery !== null) {
                return $delivery;
            }
        }

        if (preg_match('/#R(\d+)$/i', $code, $matches) === 1) {
            $fromResult = $this->resolveByProductionIds([(int) $matches[1]], 'tag', $code, $timezone);
            if ($fromResult !== null) {
                return $fromResult;
            }
        }

        return $this->resolveByTag($code, null, $code, $timezone);
    }

    private function resolveByProductionIds(
        array $resultIds,
        string $scanType,
        string $rawCode,
        string $timezone,
        ?array $deliveryMeta = null,
        array $deliveryItems = [],
    ): ?array {
        $initial = ProductionResult::withTrashed()
            ->whereIn('id', $resultIds)
            ->get();

        if ($initial->isEmpty()) {
            return null;
        }

        $expandedIds = $initial->pluck('id')
            ->merge($initial->pluck('label_source_result_ids')->flatten())
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $results = $this->loadResults($expandedIds);

        if ($results->isEmpty()) {
            return null;
        }

        return $this->traceFromResults($results, $scanType, $rawCode, $timezone, $deliveryMeta, $deliveryItems);
    }

    /** @param  array<string, mixed>  $payload */
    private function resolveByDelivery(string $deliveryNo, array $payload, string $rawCode, string $timezone): ?array
    {
        $delivery = Delivery::withTrashed()
            ->with([
                'customer:id,customer_code,customer_name',
                'items.part:id,part_number,part_name,model,part_type_id',
                'items.part.partType:id,code',
                'scans',
            ])
            ->whereRaw('LOWER(delivery_no) = ?', [mb_strtolower(trim($deliveryNo))])
            ->first();

        if ($delivery === null) {
            return null;
        }

        $tagScans = $delivery->scans
            ->where('scan_type', DeliveryScan::TYPE_TAG)
            ->filter(fn (DeliveryScan $scan): bool => $scan->part_stock_id !== null)
            ->values();

        $stockIds = $tagScans->pluck('part_stock_id')
            ->merge($delivery->items->pluck('part_stock_id'))
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $stocks = $stockIds !== []
            ? PartStock::withTrashed()
                ->with(['part:id,part_number,part_name,model,part_type_id', 'part.partType:id,code'])
                ->whereIn('id', $stockIds)
                ->get()
                ->keyBy('id')
            : collect();

        $cardPartNos = collect($payload['parts'] ?? [])
            ->pluck('part_no')
            ->filter()
            ->map(fn ($no): string => mb_strtolower(trim((string) $no)))
            ->all();

        if ($cardPartNos !== []) {
            $stockIds = collect($stockIds)
                ->filter(fn (int $stockId): bool => in_array(
                    mb_strtolower(trim((string) ($stocks->get($stockId)?->part?->part_number ?? ''))),
                    $cardPartNos,
                    true,
                ))
                ->values()
                ->all();
        }

        $resultIds = $stockIds !== []
            ? ProductionResult::withTrashed()
                ->whereIn('output_part_stock_id', $stockIds)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all()
            : [];

        $trolleys = $delivery->scans
            ->where('scan_type', DeliveryScan::TYPE_TROLLEY)
            ->pluck('code')
            ->map(fn ($code): string => trim((string) $code))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $sequence = isset($payload['sequence']) ? (int) $payload['sequence'] : ($delivery->items->first()?->sequence);
        $deliveryMeta = [
            'delivery_no' => $delivery->delivery_no,
            'delivery_date' => $delivery->delivery_date?->toDateString(),
            'delivery_date_display' => $delivery->delivery_date?->format('d/m/Y') ?? '—',
            'customer_name' => $delivery->customer?->customer_name ?? '—',
            'trolleys' => $trolleys,
            'sequence' => $sequence,
            'lot_delivery' => $sequence !== null ? 'Seq '.$sequence : '—',
        ];

        $deliveryItems = $delivery->items
            ->filter(fn ($item): bool => $sequence === null || (int) $item->sequence === (int) $sequence)
            ->map(fn ($item): array => [
                'part_number' => $item->part?->part_number,
                'part_name' => $item->part?->part_name,
                'model' => $item->part?->model,
                'qty' => round((float) $item->qty, 4),
                'uom' => $item->qty_unit ?: 'PCS',
            ])
            ->values()
            ->all();

        if ($resultIds !== []) {
            return $this->resolveByProductionIds($resultIds, 'delivery_label', $rawCode, $timezone, $deliveryMeta, $deliveryItems);
        }

        $firstItem = $delivery->items->first();

        return [
            'scan_type' => 'delivery_label',
            'code' => $rawCode,
            'header' => [
                'part_number' => $firstItem?->part?->part_number,
                'part_name' => $firstItem?->part?->part_name,
                'part_type' => $firstItem?->part?->partType?->code ?? 'FG',
                'fg_part_number' => $firstItem?->part?->part_number,
                'fg_part_name' => $firstItem?->part?->part_name,
                'model' => $firstItem?->part?->model,
                'wo_no' => implode(', ', $payload['wo_nos'] ?? []),
                'wo_nos' => array_values($payload['wo_nos'] ?? []),
                'total_good' => round((float) $delivery->items->sum('qty'), 4),
                'total_reject' => 0.0,
                'uom' => $firstItem?->qty_unit ?: 'PCS',
                'delivery' => $deliveryMeta,
            ],
            'productions' => [],
            'upstream_productions' => [],
            'materials' => [],
            'delivery_items' => $deliveryItems,
        ];
    }

    private function resolveByTag(string $tag, ?int $partId, string $rawCode, string $timezone): ?array
    {
        $normalized = mb_strtolower(trim($tag));

        $stocks = PartStock::withTrashed()
            ->with([
                'part:id,part_number,part_name,model,size,part_type_id',
                'part.partType:id,code',
                'receive' => fn ($q) => $q->withTrashed()->with([
                    'arrivalItem' => fn ($aq) => $aq->withTrashed()->with([
                        'arrival' => fn ($arq) => $arq->withTrashed()->with('supplier:id,supplier_name'),
                    ]),
                ]),
            ])
            ->whereRaw("LOWER(COALESCE(tag, '')) = ?", [$normalized])
            ->when($partId !== null && $partId > 0, fn ($q) => $q->where('part_id', $partId))
            ->orderByDesc('id')
            ->get();

        if ($stocks->isNotEmpty()) {
            $stockIds = $stocks->pluck('id')->map(fn ($id): int => (int) $id)->all();

            $resultIds = ProductionResult::withTrashed()
                ->whereIn('output_part_stock_id', $stockIds)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($resultIds !== []) {
                return $this->resolveByProductionIds($resultIds, 'tag', $rawCode, $timezone);
            }

            return $this->traceFromMaterialStocks($stocks, $rawCode, $timezone);
        }

        $receive = IncomingReceive::withTrashed()
            ->whereRaw("LOWER(COALESCE(tag, '')) = ?", [$normalized])
            ->orderByDesc('id')
            ->first();

        return $receive !== null
            ? $this->resolveByReceiveId((int) $receive->id, $tag, $rawCode, $timezone)
            : null;
    }

    private function resolveByReceiveId(int $receiveId, ?string $fallbackTag, string $rawCode, string $timezone): ?array
    {
        $stocks = PartStock::withTrashed()
            ->with([
                'part:id,part_number,part_name,model,size,part_type_id',
                'part.partType:id,code',
                'receive' => fn ($q) => $q->withTrashed()->with([
                    'arrivalItem' => fn ($aq) => $aq->withTrashed()->with([
                        'arrival' => fn ($arq) => $arq->withTrashed()->with('supplier:id,supplier_name'),
                    ]),
                ]),
            ])
            ->where('receive_id', $receiveId)
            ->orderByDesc('id')
            ->get();

        if ($stocks->isNotEmpty()) {
            return $this->traceFromMaterialStocks($stocks, $rawCode, $timezone);
        }

        $receive = IncomingReceive::withTrashed()
            ->with([
                'part:id,part_number,part_name,model,size,part_type_id',
                'part.partType:id,code',
                'arrivalItem' => fn ($aq) => $aq->withTrashed()->with([
                    'arrival' => fn ($arq) => $arq->withTrashed()->with('supplier:id,supplier_name'),
                ]),
            ])
            ->find($receiveId);

        if ($receive === null) {
            return null;
        }

        $arrival = $receive->arrivalItem?->arrival;
        $arrivalCarbon = $receive->ata_date ?? $arrival?->eta_gci ?? $arrival?->eta;
        $invoiceNo = trim((string) ($receive->invoice_no ?: ($arrival?->invoice_no ?: ($arrival?->delivery_note_no ?: $arrival?->arrival_no))));
        $part = $receive->part;

        return [
            'scan_type' => 'material',
            'code' => $rawCode,
            'header' => [
                'part_number' => $part?->part_number,
                'part_name' => $part?->part_name,
                'part_type' => $part?->partType?->code ?? 'MATERIAL',
                'fg_part_number' => null,
                'fg_part_name' => null,
                'model' => $part?->model,
                'wo_no' => '',
                'wo_nos' => [],
                'total_good' => round((float) $receive->qty, 4),
                'total_reject' => 0.0,
                'uom' => $receive->qty_unit ?: 'PCS',
                'delivery' => null,
            ],
            'productions' => [],
            'upstream_productions' => [],
            'materials' => [[
                'part_id' => $part?->id,
                'material_part_number' => $part?->part_number ?? '—',
                'material_part_name' => $part?->part_name ?? '—',
                'model' => $part?->model,
                'invoice_no' => $invoiceNo !== '' ? $invoiceNo : '—',
                'arrival_date' => $arrivalCarbon !== null ? Carbon::parse($arrivalCarbon)->timezone($timezone)->toDateString() : null,
                'arrival_date_display' => $arrivalCarbon !== null ? Carbon::parse($arrivalCarbon)->timezone($timezone)->format('d/m/Y') : '—',
                'ata_date' => $receive->ata_date?->copy()->timezone($timezone)->toDateString(),
                'eta_gci' => $arrival?->eta_gci?->toDateString(),
                'arrival_no' => $arrival?->arrival_no,
                'supplier_name' => $arrival?->supplier?->supplier_name,
                'source_tag' => $receive->tag ?: $fallbackTag,
                'qty' => round((float) $receive->qty, 4),
                'uom' => $receive->qty_unit ?: 'KGM',
                'is_auxiliary' => false,
                'consumed_by_part_number' => null,
            ]],
            'delivery_items' => [],
        ];
    }

    /** @param  Collection<int, PartStock>  $stocks */
    private function traceFromMaterialStocks(Collection $stocks, string $rawCode, string $timezone): array
    {
        $first = $stocks->first();
        $part = $first->part;
        $stockIds = $stocks->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $materials = $stocks->map(function (PartStock $stock) use ($timezone): array {
            $receive = $stock->receive;
            $arrival = $receive?->arrivalItem?->arrival;
            $arrivalCarbon = $receive?->ata_date ?? $arrival?->eta_gci ?? $arrival?->eta ?? $stock->received_at;
            $invoiceNo = trim((string) ($receive?->invoice_no ?: ($arrival?->invoice_no ?: ($arrival?->delivery_note_no ?: $arrival?->arrival_no))));

            return [
                'part_id' => (int) $stock->part_id,
                'material_part_number' => $stock->part?->part_number ?? '—',
                'material_part_name' => $stock->part?->part_name ?? '—',
                'model' => $stock->part?->model,
                'invoice_no' => $invoiceNo !== '' ? $invoiceNo : '—',
                'arrival_date' => $arrivalCarbon !== null ? Carbon::parse($arrivalCarbon)->timezone($timezone)->toDateString() : null,
                'arrival_date_display' => $arrivalCarbon !== null ? Carbon::parse($arrivalCarbon)->timezone($timezone)->format('d/m/Y') : '—',
                'ata_date' => $receive?->ata_date?->copy()->timezone($timezone)->toDateString(),
                'eta_gci' => $arrival?->eta_gci?->toDateString(),
                'arrival_no' => $arrival?->arrival_no,
                'supplier_name' => $arrival?->supplier?->supplier_name,
                'source_tag' => $stock->tag,
                'qty' => round((float) $stock->qty, 4),
                'uom' => $stock->qty_unit ?: 'KGM',
                'is_auxiliary' => false,
                'consumed_by_part_number' => null,
            ];
        })->values()->all();

        $usedResultIds = WorkOrderConsumption::withTrashed()
            ->whereIn('part_stock_id', $stockIds)
            ->whereNotNull('production_result_id')
            ->pluck('production_result_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $usedResults = $usedResultIds !== []
            ? $this->loadResults($usedResultIds)
            : collect();

        $woNos = $usedResults->map(fn (ProductionResult $r): string => trim((string) ($r->workOrder?->wo_no ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'scan_type' => 'material',
            'code' => $rawCode,
            'header' => [
                'part_number' => $part?->part_number,
                'part_name' => $part?->part_name,
                'part_type' => $part?->partType?->code ?? 'MATERIAL',
                'fg_part_number' => null,
                'fg_part_name' => null,
                'model' => $part?->model,
                'wo_no' => implode(', ', $woNos),
                'wo_nos' => $woNos,
                'total_good' => round((float) $stocks->sum('qty'), 4),
                'total_reject' => 0.0,
                'uom' => $first->qty_unit ?: 'KGM',
                'delivery' => null,
            ],
            'productions' => $usedResults->map(fn (ProductionResult $r): array => $this->formatProductionRow($r, $timezone))->values()->all(),
            'upstream_productions' => [],
            'materials' => $materials,
            'delivery_items' => [],
        ];
    }

    /**
     * @param  Collection<int, ProductionResult>  $primaryResults
     * @return array<string, mixed>
     */
    private function traceFromResults(
        Collection $primaryResults,
        string $scanType,
        string $rawCode,
        string $timezone,
        ?array $deliveryMeta = null,
        array $deliveryItems = [],
    ): array {
        $sortedPrimary = $primaryResults->sortBy(fn (ProductionResult $r): array => [
            $r->result_date?->toDateString() ?? '',
            (string) ($r->period_start ?? ''),
            (int) $r->id,
        ])->values();

        $primaryIds = $sortedPrimary->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $visitedResultIds = array_fill_keys($primaryIds, true);
        $currentQueue = $primaryIds;

        $upstreamResults = collect();
        $rawMaterialEntries = [];
        $fallbackWipInvoices = [];

        for ($depth = 0; $depth < 12 && $currentQueue !== []; $depth++) {
            $parentResultIds = ProductionResult::withTrashed()
                ->whereIn('id', $currentQueue)
                ->pluck('parent_result_id')
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->all();

            $lookupIds = array_values(array_unique(array_merge($currentQueue, $parentResultIds)));

            $consumptions = WorkOrderConsumption::withTrashed()
                ->whereIn('production_result_id', $lookupIds)
                ->with([
                    'part:id,part_number,part_name,model,size,part_type_id',
                    'part.partType:id,code',
                    'workOrderItem:id,child_part_id,child_part_name',
                    'workOrderItem.childPart:id,part_number,part_name',
                    'productionResult:id,parent_part_id',
                    'productionResult.parentPart:id,part_number',
                    'productionMaterialReceipt:id,part_stock_id,invoice,supplier,received_at',
                ])
                ->orderBy('id')
                ->get();

            if ($consumptions->isEmpty()) {
                break;
            }

            $consumedStockIds = $consumptions->pluck('part_stock_id')
                ->merge($consumptions->map(fn (WorkOrderConsumption $c) => $c->productionMaterialReceipt?->part_stock_id))
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $consumedStocks = $consumedStockIds !== []
                ? PartStock::withTrashed()
                    ->whereIn('id', $consumedStockIds)
                    ->with([
                        'part:id,part_number,part_name,model,size',
                        'receive' => fn ($q) => $q->withTrashed()->with([
                            'arrivalItem' => fn ($aq) => $aq->withTrashed()->with([
                                'arrival' => fn ($arq) => $arq->withTrashed()->with('supplier:id,supplier_name'),
                            ]),
                        ]),
                    ])
                    ->get()
                    ->keyBy('id')
                : collect();

            $childResultsByStockId = $consumedStockIds !== []
                ? $this->loadResultsByOutputStocks($consumedStockIds)
                : collect();

            $fallbackInvoices = $consumptions->pluck('invoice_no')->filter()->unique()->values()->all();
            $arrivalsByInvoice = $fallbackInvoices !== []
                ? IncomingArrival::withTrashed()
                    ->with('supplier:id,supplier_name')
                    ->whereIn('invoice_no', $fallbackInvoices)
                    ->orderByDesc('id')
                    ->get()
                    ->keyBy(fn (IncomingArrival $a): string => mb_strtolower(trim((string) $a->invoice_no)))
                : collect();

            $fallbackTags = $consumptions->pluck('source_tag')->filter()->unique()->values()->all();
            $receivesByTag = $fallbackTags !== []
                ? IncomingReceive::withTrashed()
                    ->whereIn('tag', $fallbackTags)
                    ->with(['arrivalItem' => fn ($aq) => $aq->withTrashed()->with([
                        'arrival' => fn ($arq) => $arq->withTrashed()->with('supplier:id,supplier_name'),
                    ])])
                    ->orderByDesc('id')
                    ->get()
                    ->keyBy(fn (IncomingReceive $r): string => mb_strtolower(trim((string) $r->tag)))
                : collect();

            $nextQueue = [];

            foreach ($consumptions as $consumption) {
                $stockId = $consumption->part_stock_id ?? $consumption->productionMaterialReceipt?->part_stock_id;
                $stock = $stockId !== null ? $consumedStocks->get((int) $stockId) : null;

                $upstream = ($stockId !== null && $stock?->receive_id === null)
                    ? $childResultsByStockId->get((int) $stockId)
                    : null;

                if ($upstream !== null) {
                    if (! isset($visitedResultIds[(int) $upstream->id])) {
                        $visitedResultIds[(int) $upstream->id] = true;
                        $upstreamResults->push($upstream);
                        $nextQueue[] = (int) $upstream->id;
                    }

                    if ($consumption->invoice_no !== null && trim((string) $consumption->invoice_no) !== '') {
                        $fallbackWipInvoices[] = $this->buildMaterialEntry(
                            $consumption,
                            $stock,
                            $receivesByTag->get(mb_strtolower(trim((string) $consumption->source_tag))),
                            $arrivalsByInvoice->get(mb_strtolower(trim((string) $consumption->invoice_no))),
                            $timezone,
                        );
                    }

                    continue;
                }

                $receive = $stock?->receive
                    ?? ($consumption->source_tag ? $receivesByTag->get(mb_strtolower(trim((string) $consumption->source_tag))) : null);
                $arrival = $receive?->arrivalItem?->arrival
                    ?? ($consumption->invoice_no ? $arrivalsByInvoice->get(mb_strtolower(trim((string) $consumption->invoice_no))) : null);

                $rawMaterialEntries[] = $this->buildMaterialEntry($consumption, $stock, $receive, $arrival, $timezone);
            }

            $currentQueue = array_values(array_unique($nextQueue));
        }

        if ($rawMaterialEntries === [] && $fallbackWipInvoices !== []) {
            $rawMaterialEntries = $fallbackWipInvoices;
        }

        $materials = $this->deduplicateMaterials($rawMaterialEntries);

        $anchor = $sortedPrimary->first();
        $woNos = $sortedPrimary->map(fn (ProductionResult $r): string => trim((string) ($r->workOrder?->wo_no ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $fgPart = $anchor->workOrder?->part;
        $scannedPart = $anchor->parentPart;

        return [
            'scan_type' => $scanType,
            'code' => $rawCode,
            'header' => [
                'part_number' => $scannedPart?->part_number,
                'part_name' => $scannedPart?->part_name,
                'part_type' => $scannedPart?->partType?->code ?? 'FG',
                'fg_part_number' => $fgPart?->part_number ?? $scannedPart?->part_number,
                'fg_part_name' => $fgPart?->part_name ?? $scannedPart?->part_name,
                'model' => $fgPart?->model ?: $scannedPart?->model,
                'wo_no' => implode(', ', $woNos),
                'wo_nos' => $woNos,
                'total_good' => round((float) $sortedPrimary->sum('qty_good'), 4),
                'total_reject' => round((float) $sortedPrimary->sum('qty_reject'), 4),
                'uom' => $anchor->uom ?: 'PCS',
                'delivery' => $deliveryMeta,
            ],
            'productions' => $sortedPrimary->map(fn (ProductionResult $r): array => $this->formatProductionRow($r, $timezone))->values()->all(),
            'upstream_productions' => $upstreamResults
                ->sortBy(fn (ProductionResult $r): array => [
                    $r->result_date?->toDateString() ?? '',
                    (string) ($r->period_start ?? ''),
                    (int) $r->id,
                ])
                ->map(fn (ProductionResult $r): array => $this->formatProductionRow($r, $timezone))
                ->values()
                ->all(),
            'materials' => $materials,
            'delivery_items' => $deliveryItems,
        ];
    }

    private function buildMaterialEntry(
        WorkOrderConsumption $consumption,
        ?PartStock $stock,
        ?IncomingReceive $receive,
        ?IncomingArrival $arrival,
        string $timezone,
    ): array {
        $part = $consumption->part ?? $stock?->part ?? $consumption->workOrderItem?->childPart;
        $invoiceNo = trim((string) (
            $receive?->invoice_no
            ?: ($arrival?->invoice_no
                ?: ($consumption->invoice_no
                    ?: ($consumption->productionMaterialReceipt?->invoice
                        ?: ($arrival?->delivery_note_no ?: ($arrival?->arrival_no ?? '')))))
        ));

        $arrivalCarbon = $receive?->ata_date
            ?? $arrival?->eta_gci
            ?? $arrival?->eta
            ?? $stock?->received_at
            ?? $consumption->productionMaterialReceipt?->received_at;

        $arrivalDate = $arrivalCarbon !== null ? Carbon::parse($arrivalCarbon)->timezone($timezone) : null;

        $isAuxiliary = $consumption->workOrderItem !== null
            && ReleaseContextService::isAuxiliaryItem($consumption->workOrderItem);

        return [
            'part_id' => $part?->id ? (int) $part->id : (int) $consumption->part_id,
            'material_part_number' => $part?->part_number ?? ($consumption->workOrderItem?->child_part_name ?: '—'),
            'material_part_name' => $part?->part_name ?? ($consumption->workOrderItem?->child_part_name ?: '—'),
            'model' => $part?->model,
            'invoice_no' => $invoiceNo !== '' ? $invoiceNo : '—',
            'arrival_date' => $arrivalDate?->toDateString(),
            'arrival_date_display' => $arrivalDate?->format('d/m/Y') ?? '—',
            'ata_date' => $receive?->ata_date?->copy()->timezone($timezone)->toDateString(),
            'eta_gci' => $arrival?->eta_gci?->toDateString(),
            'arrival_no' => $arrival?->arrival_no,
            'supplier_name' => $consumption->supplier_name ?: ($arrival?->supplier?->supplier_name ?: $consumption->productionMaterialReceipt?->supplier),
            'source_tag' => $consumption->source_tag ?: ($stock?->tag ?? $receive?->tag),
            'qty' => round((float) $consumption->qty, 4),
            'uom' => $consumption->uom ?: ($stock?->qty_unit ?? 'KGM'),
            'is_auxiliary' => $isAuxiliary,
            'consumed_by_part_number' => $consumption->productionResult?->parentPart?->part_number,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function deduplicateMaterials(array $entries): array
    {
        $grouped = [];

        foreach ($entries as $entry) {
            $key = implode('|', [
                (string) ($entry['material_part_number'] ?? ''),
                (string) ($entry['invoice_no'] ?? ''),
                (string) ($entry['arrival_date'] ?? ''),
                (string) ($entry['source_tag'] ?? ''),
            ]);

            if (! isset($grouped[$key])) {
                $grouped[$key] = $entry;

                continue;
            }

            $grouped[$key]['qty'] = round((float) $grouped[$key]['qty'] + (float) $entry['qty'], 4);
        }

        $result = array_values($grouped);

        usort($result, static function (array $a, array $b): int {
            $auxCmp = ((int) $a['is_auxiliary']) <=> ((int) $b['is_auxiliary']);
            if ($auxCmp !== 0) {
                return $auxCmp;
            }

            return strcmp((string) $a['material_part_number'], (string) $b['material_part_number']);
        });

        return $result;
    }

    private function formatProductionRow(ProductionResult $result, string $timezone): array
    {
        $dateDisplay = $result->result_date?->format('d/m/Y') ?? '—';
        $shiftLabel = $result->shift !== null && trim((string) $result->shift) !== '' ? 'Shift '.trim((string) $result->shift) : null;
        $periodStart = $result->period_start ? substr(trim((string) $result->period_start), 0, 5) : null;
        $periodEnd = $result->period_end ? substr(trim((string) $result->period_end), 0, 5) : null;
        $periodLabel = ($periodStart && $periodEnd) ? $periodStart.'–'.$periodEnd : null;
        $timeParts = array_values(array_filter([$dateDisplay, $shiftLabel, $periodLabel]));

        $fgPart = $result->workOrder?->part;
        $scannedPart = $result->parentPart;
        $operatorName = trim((string) ($result->operator_name ?: $result->reporter?->name ?: ''));

        return [
            'result_id' => (int) $result->id,
            'wo_no' => $result->workOrder?->wo_no ?? '—',
            'part_number' => $scannedPart?->part_number ?? '—',
            'part_name' => $scannedPart?->part_name ?? '—',
            'part_type' => $scannedPart?->partType?->code ?? 'FG',
            'fg_part_number' => $fgPart?->part_number ?? $scannedPart?->part_number,
            'fg_part_name' => $fgPart?->part_name ?? $scannedPart?->part_name,
            'model' => $fgPart?->model ?: $scannedPart?->model,
            'machine_id' => $result->machine_id !== null ? (int) $result->machine_id : null,
            'machine_code' => $result->machine?->machine_code,
            'machine_name' => $result->machine?->machine_name ?? '—',
            'process_name' => $result->process?->process_name,
            'result_date' => $result->result_date?->toDateString(),
            'result_date_display' => $dateDisplay,
            'shift' => $result->shift,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'reported_at_display' => $result->created_at?->copy()->timezone($timezone)->format('d/m/Y H:i'),
            'production_time_display' => $timeParts !== [] ? implode(' · ', $timeParts) : '—',
            'operator_name' => $operatorName !== '' ? $operatorName : '—',
            'qty_good' => round((float) $result->qty_good, 4),
            'qty_reject' => round((float) $result->qty_reject, 4),
            'uom' => $result->uom ?: 'PCS',
            'is_backfilled' => (bool) $result->is_backfilled,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, ProductionResult>
     */
    private function loadResults(array $ids): Collection
    {
        return $this->resultsBaseQuery()
            ->whereIn('id', $ids)
            ->get();
    }

    /**
     * @param  list<int>  $stockIds
     * @return Collection<int, ProductionResult>
     */
    private function loadResultsByOutputStocks(array $stockIds): Collection
    {
        return $this->resultsBaseQuery()
            ->whereIn('output_part_stock_id', $stockIds)
            ->get()
            ->keyBy('output_part_stock_id');
    }

    private function resultsBaseQuery()
    {
        return ProductionResult::withTrashed()
            ->with([
                'workOrder' => fn ($q) => $q->withTrashed()->with('part:id,part_number,part_name,model,part_type_id'),
                'parentPart' => fn ($q) => $q->withTrashed()->with('partType:id,code'),
                'machine' => fn ($q) => $q->withTrashed(),
                'process:id,process_name',
                'reporter:id,name',
            ]);
    }
}
