<?php

namespace App\Services;

use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\MaterialIssueItem;
use App\Models\PartStock;
use App\Models\ProductionMaterialReceipt;
use App\Models\ProductionResult;
use App\Models\WorkOrderConsumption;
use App\Models\WorkOrderMaterialBooking;
use App\Support\UomCatalog;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceiveMaterialService
{
    /**
     * Normalize a receive tag: uppercase + trim, empty → null.
     */
    public function normalizeTag(?string $tag): ?string
    {
        $tag = trim((string) $tag);
        if ($tag === '') {
            return null;
        }

        return strtoupper($tag);
    }

    /**
     * Resolve system tag when a physical tag is missing (local no-tag receive).
     */
    public function resolveReceiveTag(?string $tag, ?int $receiveId = null, $receivedAt = null): ?string
    {
        $tag = $this->normalizeTag($tag);
        if ($tag !== null) {
            return $tag;
        }
        if ($receiveId === null) {
            return null;
        }

        $receivedAt ??= now();

        return 'AUTO-'.$receivedAt->format('ymd').'-'.str_pad((string) $receiveId, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Ensure tags are unique within a single arrival item.
     */
    public function ensureTagsUniqueForArrivalItem(
        IncomingArrivalItem $arrivalItem,
        array $tags,
        string $errorKey = 'tags',
        ?int $ignoreReceiveId = null
    ): void {
        $seen = [];
        $normalizedTags = [];
        foreach ($tags as $idx => $tagData) {
            $tag = $this->normalizeTag($tagData['tag'] ?? null);
            $normalizedTags[$idx] = $tag;
            if ($tag === null) {
                continue;
            }
            $key = $errorKey.'.'.$idx.'.tag';
            if (isset($seen[$tag])) {
                throw ValidationException::withMessages([
                    $key => __("TAG ':tag' duplikat dalam item ini.", ['tag' => $tag]),
                ]);
            }
            $seen[$tag] = true;
        }

        if ($seen === []) {
            return;
        }

        $existingTags = array_flip(
            IncomingReceive::query()
                ->where('arrival_item_id', $arrivalItem->id)
                ->whereIn('tag', array_keys($seen))
                ->when($ignoreReceiveId !== null, fn ($q) => $q->where('id', '!=', $ignoreReceiveId))
                ->pluck('tag')
                ->all()
        );

        foreach ($normalizedTags as $idx => $tag) {
            if ($tag !== null && isset($existingTags[$tag])) {
                throw ValidationException::withMessages([
                    $errorKey.'.'.$idx.'.tag' => __("TAG ':tag' sudah dipakai pada item ini.", ['tag' => $tag]),
                ]);
            }
        }
    }

    /**
     * Berat (KGM) yang diposting ke stok dari sebuah receive.
     * Basis keputusan: net_weight ?? weight ?? qty (fallback; semua dalam KGM).
     */
    public function postedWeight(IncomingReceive $receive): float
    {
        return (float) ($receive->net_weight ?? $receive->weight ?? $receive->qty ?? 0);
    }

    /**
     * Apakah item ini pakai basis berat (KGM)?
     *
     * Hanya berlaku bila item memiliki `weight_nett > 0` DAN satuannya memang
     * berbasis berat (KGM/KG) atau kemasan COIL (`unit_goods`/`unit_bundle` = COIL).
     * Material non-berat (ROLL/PCS/SHEET/BAG/...) tetap memakai `qty_goods`
     * sesuai UOM aslinya meskipun `weight_nett` wajib diisi di Local PO / Arrival.
     */
    public function isCoilUnit(IncomingArrivalItem $item): bool
    {
        return UomCatalog::normalize($item->unit_goods) === 'COIL'
            || UomCatalog::normalize($item->unit_bundle) === 'COIL';
    }

    public function usesWeightBasis(IncomingArrivalItem $item): bool
    {
        if ((float) $item->weight_nett <= 0) {
            return false;
        }

        $goodsUnit = UomCatalog::normalize($item->unit_goods);
        if ($goodsUnit === null || UomCatalog::isWeight($goodsUnit)) {
            return true;
        }

        return $this->isCoilUnit($item);
    }

    /**
     * Apakah form Receive wajib mengisi Net Weight (KGM)?
     * Berlaku untuk item berbasis berat dan item COIL (termasuk Local PO COIL
     * yang dibuat tanpa Net Weight di awal).
     */
    public function requiresNetWeight(IncomingArrivalItem $item): bool
    {
        return $this->usesWeightBasis($item) || $this->isCoilUnit($item);
    }

    public function requiresNetWeightItem(IncomingReceive $receive): bool
    {
        if ($receive->arrivalItem !== null) {
            return $this->requiresNetWeight($receive->arrivalItem);
        }

        return $this->usesWeightBasisItem($receive)
            || UomCatalog::normalize($receive->qty_unit) === 'COIL';
    }

    /**
     * Apakah sebuah receive berasal dari item ber-basis berat (KGM)?
     * Dipakai untuk menentukan unit yang diposting ke stok.
     */
    public function usesWeightBasisItem(IncomingReceive $receive): bool
    {
        $item = $receive->arrivalItem;
        if ($item === null) {
            // Tanpa item: asumsikan KGM bila ada net_weight.
            return (float) ($receive->net_weight ?? 0) > 0;
        }

        return $this->usesWeightBasis($item);
    }

    public function usesWeightOnLabel(IncomingReceive $receive): bool
    {
        $goodsUnit = UomCatalog::normalize($receive->arrivalItem?->unit_goods ?? $receive->qty_unit);
        if (UomCatalog::isWeight($goodsUnit)) {
            return true;
        }

        $isCoil = in_array('COIL', [
            UomCatalog::normalize($receive->packing_type),
            UomCatalog::normalize($receive->bundle_unit),
            $goodsUnit,
        ], true);

        if (! $isCoil) {
            return false;
        }

        return $this->usesWeightBasisItem($receive) || (float) ($receive->net_weight ?? 0) > 0;
    }

    /**
     * Total yang sudah direceive untuk satu item, sesuai basis item.
     */
    public function receivedQuantity(IncomingArrivalItem $item): float
    {
        if ($this->usesWeightBasis($item)) {
            return $this->receivedWeight($item);
        }

        return $this->receivedGoodsQty($item);
    }

    /**
     * Total berat bersih (KGM) yang sudah direceive untuk satu item.
     */
    public function receivedWeight(IncomingArrivalItem $item): float
    {
        return (float) $item->receives->sum(fn (IncomingReceive $r) => $this->postedWeight($r));
    }

    /**
     * Total qty barang yang sudah direceive, dalam satuan barang (unit_goods).
     * Berbeda dari receivedQuantity() yang memakai basis berat untuk item KGM.
     */
    public function receivedGoodsQty(IncomingArrivalItem $item): float
    {
        return (float) $item->receives->sum('qty');
    }

    /**
     * Sisa qty barang (unit_goods) yang belum diterima.
     */
    public function remainingGoodsQty(IncomingArrivalItem $item): float
    {
        return max(0, (float) $item->qty_goods - $this->receivedGoodsQty($item));
    }

    /**
     * Sisa berat bersih (KGM) yang belum diterima. Nol bila item tidak
     * merencanakan berat (Local PO non-berat).
     */
    public function remainingNetWeight(IncomingArrivalItem $item): float
    {
        return max(0, (float) $item->weight_nett - $this->receivedWeight($item));
    }

    /**
     * Total rencana (planned) untuk satu item, sesuai basis item.
     */
    public function plannedQuantity(IncomingArrivalItem $item): float
    {
        if ($this->usesWeightBasis($item)) {
            return (float) $item->weight_nett;
        }

        return (float) $item->qty_goods;
    }

    /**
     * Sisa yang bisa diterima untuk satu arrival item (basis KGM atau qty_goods).
     */
    public function remainingQty(IncomingArrivalItem $item): float
    {
        return max(0, $this->plannedQuantity($item) - $this->receivedQuantity($item));
    }

    /**
     * Whether an arrival has no pending receives / missing inspection / missing tag.
     */
    public function hasPendingReceives(IncomingArrival $arrival): bool
    {
        $arrival->loadMissing(['items.receives']);

        foreach ($arrival->items as $item) {
            if ($this->remainingQty($item) > 0) {
                return true;
            }
        }

        foreach ($arrival->items as $item) {
            foreach ($item->receives as $receive) {
                if ($receive->tag === null || trim((string) $receive->tag) === '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Kontribusi & satuan stok untuk sebuah receive.
     *
     * Material non-berat (mis. SHEET/PCS/ROLL) diposting sebesar `qty` sesuai
     * satuannya, bukan beratnya — supaya satuan stok sama dengan `uom_rm` BOM
     * dan bisa dicocokkan saat alokasi/release. Satuan berbasis berat (KGM/KG)
     * tetap memakai berat (net_weight ?? weight ?? qty).
     *
     * @return array{0: float, 1: string}
     */
    public function stockContribution(IncomingReceive $receive): array
    {
        $unit = UomCatalog::canonical($receive->qty_unit ?? $receive->arrivalItem?->unit_goods);
        $qty = (float) $receive->qty;
        $item = $receive->arrivalItem;
        $isCoilStock = $unit === 'COIL' || ($item !== null && $this->isCoilUnit($item));

        if ($isCoilStock || $this->usesWeightBasisItem($receive)) {
            $weight = $this->postedWeight($receive);
            if ($weight > 0) {
                return [$weight, UomCatalog::WEIGHT];
            }
        }

        if ($unit !== null && ! UomCatalog::isWeight($unit) && $qty > 0) {
            return [$qty, $unit];
        }

        return [$this->postedWeight($receive), $unit ?? UomCatalog::PIECE];
    }

    /**
     * Post a receive into the per-part, per-tag FIFO stock ledger.
     * Setiap baris stok = satu tag receive, dengan ATA (received_at) untuk urutan FIFO.
     * Satuan stok mengikuti satuan material (lihat stockContribution).
     */
    public function postStock(IncomingReceive $receive): void
    {
        $partId = $receive->part_id ?? $receive->arrivalItem?->part_id;
        if ($partId === null) {
            throw ValidationException::withMessages([
                'tags' => __('Penerimaan tidak bisa masuk stok: item kedatangan belum terhubung ke part master.'),
            ]);
        }

        [$contribution, $unit] = $this->stockContribution($receive);
        if ($contribution <= 0) {
            throw ValidationException::withMessages([
                'tags' => __('Penerimaan tidak bisa masuk stok: qty/berat bersih yang diposting nol.'),
            ]);
        }

        $receivedAt = $receive->ata_date ?? now();

        $this->withUniqueTagRetry(function () use ($partId, $receive, $unit, $contribution, $receivedAt): void {
            DB::transaction(function () use ($partId, $receive, $unit, $contribution, $receivedAt) {
                $stock = PartStock::query()
                    ->where('part_id', $partId)
                    ->where('receive_id', $receive->id)
                    ->where('tag', $receive->tag)
                    ->lockForUpdate()
                    ->first();

                if ($stock) {
                    $stock->increment('qty', $contribution);
                    if ($stock->received_at === null || $receivedAt->lt($stock->received_at)) {
                        $stock->update(['received_at' => $receivedAt, 'receive_id' => $receive->id]);
                    }
                } else {
                    PartStock::create([
                        'part_id' => $partId,
                        'tag' => $receive->tag,
                        'qty' => $contribution,
                        'qty_unit' => $unit,
                        'received_at' => $receivedAt,
                        'receive_id' => $receive->id,
                        'price' => $receive->arrivalItem?->price ?? null,
                        'remarks' => 'Receive #'.$receive->id,
                    ]);
                }
            });
        });
    }

    /**
     * Ulangi posting stok bila baris (part_id, tag) dibuat request lain lebih
     * dulu. Unique index parsial membuat tabrakan muncul sebagai pelanggaran
     * integritas, bukan baris ganda. Percobaan ulang akan menemukan baris yang
     * sudah tersimpan lalu menambah qty-nya.
     *
     * @param  callable(): void  $callback
     */
    private function withUniqueTagRetry(callable $callback, int $attempts = 3): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $callback();

                return;
            } catch (QueryException $exception) {
                if ($attempt >= $attempts || ! $this->isUniqueTagViolation($exception)) {
                    throw $exception;
                }
            }
        }
    }

    private function isUniqueTagViolation(QueryException $exception): bool
    {
        if ((string) $exception->getCode() !== '23505') {
            return false;
        }

        $message = $exception->getMessage();

        return str_contains($message, 'part_stocks_part_id_tag_receive_unique')
            || str_contains($message, 'part_stocks_non_receive_part_tag_unique')
            || str_contains($message, 'part_stocks_part_id_tag_unique');
    }

    /**
     * Reverse a receive contribution from stock (used on delete/update).
     * Wajib memakai kontribusi yang sama dengan postStock.
     */
    public function reverseStock(IncomingReceive $receive): void
    {
        $partId = $receive->part_id ?? $receive->arrivalItem?->part_id;
        if ($partId === null) {
            return;
        }

        [$contribution] = $this->stockContribution($receive);
        if ($contribution <= 0) {
            return;
        }

        DB::transaction(function () use ($partId, $receive, $contribution) {
            $stock = PartStock::query()
                ->where('part_id', $partId)
                ->where('receive_id', $receive->id)
                ->where('tag', $receive->tag)
                ->lockForUpdate()
                ->first()
                ?? PartStock::query()
                    ->where('part_id', $partId)
                    ->where('tag', $receive->tag)
                    ->lockForUpdate()
                    ->first();

            if (! $stock) {
                return;
            }

            $bookedQty = (float) WorkOrderMaterialBooking::query()
                ->where('part_stock_id', $stock->id)
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
                ->sum('qty');

            $availableAfter = (float) $stock->qty - $bookedQty - $contribution;
            $hasIssues = MaterialIssueItem::query()->where('part_stock_id', $stock->id)->exists();
            $hasReceipts = ProductionMaterialReceipt::query()->where('part_stock_id', $stock->id)->exists();
            $hasConsumptions = WorkOrderConsumption::query()->where('part_stock_id', $stock->id)->exists();

            if ($availableAfter < -1e-9 || $hasIssues || $hasReceipts || $hasConsumptions) {
                throw ValidationException::withMessages([
                    'receive' => __('Penerimaan tidak dapat diubah atau dihapus karena stok sudah dibooking, di-issue, atau digunakan produksi.'),
                ]);
            }

            $newQty = (float) $stock->qty - $contribution;
            if ($newQty <= 1e-9) {
                $stock->delete();
            } else {
                $stock->update(['qty' => $newQty]);
            }
        });
    }

    public function resolvePartId(IncomingArrivalItem $item): ?int
    {
        return $item->part_id;
    }

    /**
     * Qty yang sedang di-book (status booked) per part, opsional filter UOM.
     *
     * @param  iterable<int>  $partIds
     * @return array<int, float> part_id => qty booked
     */
    public function bookedQtyBatch(iterable $partIds, ?string $uom = null): array
    {
        $ids = collect($partIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $q = WorkOrderMaterialBooking::query()
            ->whereIn('part_id', $ids)
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED);

        $equivalent = UomCatalog::equivalentCodes($uom);
        if ($equivalent !== []) {
            $q->whereIn(DB::raw("UPPER(COALESCE(uom, ''))"), $equivalent);
        }

        $totals = $q->groupBy('part_id')
            ->selectRaw('part_id, SUM(qty) AS total')
            ->pluck('total', 'part_id');

        return $ids->mapWithKeys(fn ($id) => [$id => (float) ($totals[$id] ?? 0)])->all();
    }

    /**
     * Qty yang sedang di-book (status booked) per BARIS stok.
     *
     * @param  iterable<int>  $stockIds
     * @return array<int, float> part_stock_id => qty booked
     */
    public function bookedQtyByStock(iterable $stockIds): array
    {
        $ids = collect($stockIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return WorkOrderMaterialBooking::query()
            ->whereIn('part_stock_id', $ids)
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
            ->groupBy('part_stock_id')
            ->selectRaw('part_stock_id, SUM(qty) AS total')
            ->pluck('total', 'part_stock_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /**
     * Total stok FIFO aktif untuk sebuah part, opsional difilter per UOM.
     * UOM dicocokkan case-insensitive; bila null, semua UOM dijumlahkan.
     * Qty yang sudah di-book WO lain dikurangi (belum bisa dipakai).
     */
    public function availableFifo(int $partId, ?string $uom = null): float
    {
        $equivalent = UomCatalog::equivalentCodes($uom);
        $stock = (float) PartStock::query()
            ->usable()
            ->where('part_id', $partId)
            ->where('qty', '>', 0)
            ->when($equivalent !== [], fn ($q) => $q
                ->whereIn(DB::raw("UPPER(COALESCE(qty_unit, ''))"), $equivalent))
            ->sum('qty');

        $booked = $this->bookedQtyBatch([$partId], $uom)[$partId] ?? 0.0;

        return max(0.0, $stock - $booked);
    }

    /**
     * Stok FIFO untuk banyak part sekaligus dalam satu query — dipakai saat
     * menampilkan saran substitute (bisa puluhan part) agar tidak N+1.
     * Qty yang sudah di-book WO lain dikurangi.
     *
     * @param  iterable<int>  $partIds
     * @return array<int, float> part_id => qty tersedia
     */
    public function availableFifoBatch(iterable $partIds, ?string $uom = null): array
    {
        $ids = collect($partIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $q = PartStock::query()
            ->usable()
            ->whereIn('part_id', $ids)
            ->where('qty', '>', 0);

        $equivalent = UomCatalog::equivalentCodes($uom);
        if ($equivalent !== []) {
            $q->whereIn(DB::raw("UPPER(COALESCE(qty_unit, ''))"), $equivalent);
        }

        $totals = $q->groupBy('part_id')
            ->selectRaw('part_id, SUM(qty) AS total')
            ->pluck('total', 'part_id');

        $booked = $this->bookedQtyBatch($ids, $uom);

        // Pastikan semua id hadir (0 bila tak ada stok / habis di-book).
        return $ids->mapWithKeys(fn ($id) => [
            $id => max(0.0, (float) ($totals[$id] ?? 0) - (float) ($booked[$id] ?? 0)),
        ])->all();
    }

    /**
     * Booking stok FIFO untuk sebuah item WO — stok fisik TIDAK dikurangi,
     * hanya dikunci sampai dikonsumsi saat Production Result.
     *
     * @return list<array{booking_id:int, part_stock_id:int, tag:string|null, take_qty:float, uom:string, price:float|null, invoice:string|null, supplier:string|null}>
     */
    public function bookFifoByUom(
        int $partId,
        float $qtyNeed,
        ?string $uom,
        int $workOrderId,
        int $workOrderItemId,
        ?int $actorId = null
    ): array {
        if ($qtyNeed <= 0) {
            return [];
        }

        $equivalent = UomCatalog::equivalentCodes($uom);

        return DB::transaction(function () use ($partId, $qtyNeed, $uom, $equivalent, $workOrderId, $workOrderItemId, $actorId) {
            $stocks = PartStock::query()
                ->usable()
                ->where('part_id', $partId)
                ->where('qty', '>', 0)
                ->when($equivalent !== [], fn ($q) => $q
                    ->whereIn(DB::raw("UPPER(COALESCE(qty_unit, ''))"), $equivalent))
                ->orderByRaw('received_at ASC NULLS LAST')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $bookedByStock = WorkOrderMaterialBooking::query()
                ->whereIn('part_stock_id', $stocks->pluck('id'))
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
                ->groupBy('part_stock_id')
                ->selectRaw('part_stock_id, SUM(qty) AS total')
                ->pluck('total', 'part_stock_id');

            $result = [];
            $remaining = $qtyNeed;

            foreach ($stocks as $stock) {
                if ($remaining <= 1e-9) {
                    break;
                }

                $bookable = (float) $stock->qty - (float) ($bookedByStock[$stock->id] ?? 0);
                if ($bookable <= 1e-9) {
                    continue;
                }

                $take = min($bookable, $remaining);
                $receive = $stock->receive;

                $booking = WorkOrderMaterialBooking::create([
                    'work_order_id' => $workOrderId,
                    'work_order_item_id' => $workOrderItemId,
                    'part_id' => $partId,
                    'part_stock_id' => $stock->id,
                    'tag' => $stock->tag,
                    'qty' => $take,
                    'uom' => $stock->qty_unit,
                    'status' => WorkOrderMaterialBooking::STATUS_BOOKED,
                    'booked_at' => now(),
                    'created_by' => $actorId,
                    'updated_by' => $actorId,
                ]);

                $result[] = [
                    'booking_id' => $booking->id,
                    'part_stock_id' => $stock->id,
                    'tag' => $stock->tag,
                    'take_qty' => $take,
                    'uom' => (string) ($stock->qty_unit ?? $uom ?? ''),
                    'price' => $stock->price !== null ? (float) $stock->price : null,
                    'invoice' => $receive?->invoice_no !== null ? (string) $receive->invoice_no : null,
                    'supplier' => $receive?->arrivalItem?->arrival?->senderName(),
                ];

                $remaining -= $take;
            }

            return $result;
        });
    }

    /**
     * Booking dari SATU tag spesifik (scan label di mobile). Stok tidak dikurangi.
     *
     * @return array{booking_id:int, part_stock_id:int, tag:string|null, take_qty:float, remaining_stock_after:float, uom:string, price:float|null, invoice:string|null, supplier:string|null}|null
     */
    public function bookFromTag(
        string $tag,
        ?int $partId,
        ?float $qty,
        int $workOrderId,
        int $workOrderItemId,
        ?int $actorId = null,
        ?string $uom = null,
        ?int $partStockId = null
    ): ?array {
        $tag = trim($tag);
        if ($tag === '') {
            return null;
        }

        $equivalent = UomCatalog::equivalentCodes($uom);

        return DB::transaction(function () use ($tag, $partId, $qty, $workOrderId, $workOrderItemId, $actorId, $equivalent, $partStockId) {
            $stock = PartStock::query()
                ->usable()
                ->whereRaw('LOWER(COALESCE(tag, \'\')) = ?', [mb_strtolower($tag)])
                ->where('qty', '>', 0)
                ->when($partStockId !== null, fn ($q) => $q->where('id', $partStockId))
                ->when($partId !== null, fn ($q) => $q->where('part_id', $partId))
                ->when($equivalent !== [], fn ($q) => $q
                    ->whereIn(DB::raw("UPPER(COALESCE(qty_unit, ''))"), $equivalent))
                ->orderByRaw('received_at ASC NULLS LAST')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($stock === null) {
                return null;
            }

            $booked = (float) WorkOrderMaterialBooking::query()
                ->where('part_stock_id', $stock->id)
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
                ->sum('qty');

            $ownBookings = WorkOrderMaterialBooking::query()->where('part_stock_id', $stock->id)
                ->where('work_order_id', $workOrderId)->where('work_order_item_id', $workOrderItemId)
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)->orderBy('id')->lockForUpdate()->get();
            $pendingIssued = (float) MaterialIssueItem::query()->where('part_stock_id', $stock->id)
                ->where('work_order_item_id', $workOrderItemId)
                ->whereHas('materialIssue', fn ($query) => $query->where('work_order_id', $workOrderId)->where('status', 'posted'))
                ->whereNotIn('id', ProductionMaterialReceipt::query()->select('material_issue_item_id'))->sum('qty');
            $unissuedBooking = max(0, (float) $ownBookings->sum('qty') - $pendingIssued);
            $bookable = (float) $stock->qty - $booked + $unissuedBooking;
            if ($bookable <= 1e-9) {
                return null;
            }

            $take = $qty === null ? $bookable : min($qty, $bookable);
            if ($take <= 0) {
                return null;
            }

            $receive = $stock->receive;

            $newBookingQty = max(0, $take - $unissuedBooking);
            $booking = $newBookingQty > 0 ? WorkOrderMaterialBooking::create([
                'work_order_id' => $workOrderId,
                'work_order_item_id' => $workOrderItemId,
                'part_id' => $stock->part_id,
                'part_stock_id' => $stock->id,
                'tag' => $stock->tag,
                'qty' => $newBookingQty,
                'uom' => $stock->qty_unit,
                'status' => WorkOrderMaterialBooking::STATUS_BOOKED,
                'booked_at' => now(),
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]) : $ownBookings->first();

            return [
                'booking_id' => $booking->id,
                'part_id' => $stock->part_id,
                'part_stock_id' => $stock->id,
                'tag' => $stock->tag,
                'take_qty' => $take,
                'available_before' => $bookable,
                'remaining_stock_after' => $bookable - $take,
                'uom' => (string) ($stock->qty_unit ?? ''),
                'price' => $stock->price !== null ? (float) $stock->price : null,
                'invoice' => $receive?->invoice_no !== null ? (string) $receive->invoice_no : null,
                'supplier' => $receive?->arrivalItem?->arrival?->senderName(),
            ];
        });
    }

    /**
     * Konsumsi booking sebuah item WO (dipakai saat Production Result):
     * stok fisik baru berkurang di sini, booking ditandai consumed.
     *
     * @return list<array{booking_id:int, part_stock_id:int|null, tag:string|null, take_qty:float, uom:string|null}>
     */
    public function consumeBookings(
        int $workOrderItemId,
        int $partId,
        float $qtyNeed,
        ?string $uom = null,
        ?int $actorId = null
    ): array {
        if ($qtyNeed <= 0) {
            return [];
        }

        $normalized = UomCatalog::normalize($uom);

        return DB::transaction(function () use ($workOrderItemId, $partId, $qtyNeed, $normalized, $actorId) {
            $bookings = WorkOrderMaterialBooking::query()
                ->where('work_order_item_id', $workOrderItemId)
                ->where('part_id', $partId)
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
                ->when($normalized !== null, fn ($q) => $q
                    ->whereRaw('UPPER(COALESCE(uom, \'\')) = ?', [$normalized]))
                ->orderBy('booked_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $result = [];
            $remaining = $qtyNeed;

            foreach ($bookings as $booking) {
                if ($remaining <= 1e-9) {
                    break;
                }

                $take = min((float) $booking->qty, $remaining);

                if ($booking->part_stock_id !== null) {
                    $stock = PartStock::query()->lockForUpdate()->find($booking->part_stock_id);
                    if ($stock !== null) {
                        $newQty = (float) $stock->qty - $take;
                        if ($newQty <= 1e-9) {
                            $stock->delete();
                        } else {
                            $stock->update(['qty' => $newQty]);
                        }
                    }
                }

                $bookingRemaining = (float) $booking->qty - $take;
                if ($bookingRemaining <= 1e-9) {
                    $booking->update([
                        'status' => WorkOrderMaterialBooking::STATUS_CONSUMED,
                        'consumed_at' => now(),
                        'updated_by' => $actorId,
                    ]);
                } else {
                    $booking->update(['qty' => $bookingRemaining, 'updated_by' => $actorId]);
                }

                $result[] = [
                    'booking_id' => (int) $booking->id,
                    'part_stock_id' => $booking->part_stock_id !== null ? (int) $booking->part_stock_id : null,
                    'tag' => $booking->tag,
                    'take_qty' => $take,
                    'uom' => $booking->uom,
                ];

                $remaining -= $take;
            }

            return $result;
        });
    }

    /**
     * Qty booking aktif untuk satu item WO + part.
     */
    public function bookedQtyForItem(int $workOrderItemId, int $partId, ?string $uom = null): float
    {
        $q = WorkOrderMaterialBooking::query()
            ->where('work_order_item_id', $workOrderItemId)
            ->where('part_id', $partId)
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED);

        $equivalent = UomCatalog::equivalentCodes($uom);
        if ($equivalent !== []) {
            $q->whereIn(DB::raw("UPPER(COALESCE(uom, ''))"), $equivalent);
        }

        return (float) $q->sum('qty');
    }

    /**
     * Konsumsi material untuk sebuah item WO: habiskan booking item ini dulu
     * (stok fisik berkurang di sini), sisanya ambil dari stok bebas FIFO
     * (mis. WO lama yang belum punya booking).
     *
     * @return list<array{booking_id:int|null, part_stock_id:int|null, tag:string|null, take_qty:float, uom:string|null, from_booking:bool}>
     */
    public function consumeForItem(
        int $workOrderItemId,
        int $partId,
        float $qtyNeed,
        ?string $uom = null,
        ?int $actorId = null
    ): array {
        if ($qtyNeed <= 0) {
            return [];
        }

        $result = [];
        $remaining = $qtyNeed;

        foreach ($this->consumeBookings($workOrderItemId, $partId, $remaining, $uom, $actorId) as $alloc) {
            $result[] = [
                'booking_id' => $alloc['booking_id'],
                'part_stock_id' => $alloc['part_stock_id'],
                'tag' => $alloc['tag'],
                'take_qty' => (float) $alloc['take_qty'],
                'uom' => $alloc['uom'],
                'from_booking' => true,
            ];
            $remaining -= (float) $alloc['take_qty'];
        }

        if ($remaining > 1e-9) {
            foreach ($this->consumeFifoByUom($partId, $remaining, $uom) as $alloc) {
                $result[] = [
                    'booking_id' => null,
                    'part_stock_id' => $alloc['part_stock_id'],
                    'tag' => $alloc['tag'],
                    'take_qty' => (float) $alloc['take_qty'],
                    'uom' => $alloc['uom'],
                    'from_booking' => false,
                ];
            }
        }

        return $result;
    }

    /**
     * Lepas booking yang masih aktif (WO dibatalkan / dihapus).
     */
    public function releaseBookings(int $workOrderId, ?int $workOrderItemId = null, ?int $actorId = null): int
    {
        return WorkOrderMaterialBooking::query()
            ->where('work_order_id', $workOrderId)
            ->when($workOrderItemId !== null, fn ($q) => $q->where('work_order_item_id', $workOrderItemId))
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
            ->update([
                'status' => WorkOrderMaterialBooking::STATUS_RELEASED,
                'updated_by' => $actorId,
                'updated_at' => now(),
            ]);
    }

    /**
     * Consume FIFO generic (by UOM) — tertua (received_at ASC NULLS LAST, lalu id) didahulukan.
     * Return list alokasi: [{ part_stock_id, tag, take_qty, remaining_stock_after, uom }].
     * Dipakai WO / Material Allocation untuk UOM apa pun (KGM/SHEET/ROLL/PCS).
     */
    public function consumeFifoByUom(int $partId, float|string $qtyNeed, ?string $uom = null, ?int $workOrderId = null): array
    {
        if ($qtyNeed <= 0) {
            return [];
        }

        $result = [];

        DB::transaction(function () use ($partId, $qtyNeed, $uom, $workOrderId, &$result) {
            $stocksQ = PartStock::query()
                ->usable()
                ->where('part_id', $partId)
                ->where('qty', '>', 0)
                ->orderByRaw('received_at ASC NULLS LAST')
                ->orderBy('id');

            if ($workOrderId !== null) {
                $stocksQ->whereIn('id', ProductionResult::query()->where('work_order_id', $workOrderId)
                    ->where('parent_part_id', $partId)->whereNotNull('output_part_stock_id')->select('output_part_stock_id'));
            }

            $equivalent = UomCatalog::equivalentCodes($uom);
            if ($equivalent !== []) {
                $stocksQ->whereIn(DB::raw("UPPER(COALESCE(qty_unit, ''))"), $equivalent);
            }

            $stocks = $stocksQ->lockForUpdate()->get();

            // Sisakan qty yang sedang di-book WO lain — jangan dicuri.
            $bookedByStock = WorkOrderMaterialBooking::query()
                ->whereIn('part_stock_id', $stocks->pluck('id'))
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
                ->groupBy('part_stock_id')
                ->selectRaw('part_stock_id, SUM(qty) AS total')
                ->pluck('total', 'part_stock_id');

            $remainingNeed = BigDecimal::of($qtyNeed);
            foreach ($stocks as $stock) {
                if ($remainingNeed->isZero()) {
                    break;
                }

                $free = BigDecimal::of($stock->getRawOriginal('qty'))->minus($bookedByStock[$stock->id] ?? 0);
                if ($free->isLessThanOrEqualTo(0)) {
                    continue;
                }

                $take = $free->isLessThan($remainingNeed) ? $free : $remainingNeed;
                $newQty = BigDecimal::of($stock->getRawOriginal('qty'))->minus($take);

                if ($newQty->isZero()) {
                    PartStock::query()->whereKey($stock->id)->update(['qty' => 0]);
                    $stock->delete();
                    $stockId = $stock->id;
                } else {
                    PartStock::query()->whereKey($stock->id)->update(['qty' => (string) $newQty]);
                    $stockId = $stock->id;
                }

                $result[] = [
                    'part_stock_id' => $stockId,
                    'tag' => $stock->tag,
                    'take_qty' => (string) $take,
                    'remaining_stock_after' => (string) $newQty,
                    'uom' => (string) ($stock->qty_unit ?? $uom ?? ''),
                ];

                $remainingNeed = $remainingNeed->minus($take);
            }
        });

        return $result;
    }

    /**
     * Post stok hasil produksi (WO output WIP/FG).
     * receive_id = null, tag produksi bebas, received_at = waktu produksi.
     */
    /**
     * Posting stok hasil produksi. `$locationCode` mengisi lokasi fisik barang;
     * untuk barang jadi lokasinya adalah mesin yang memproduksinya sampai
     * dipindah ke area pengiriman.
     */
    public function postProductionStock(
        int $partId,
        string $tag,
        float|string $qty,
        ?string $uom = null,
        $receivedAt = null,
        ?string $locationCode = null,
    ): PartStock {
        $receivedAt = $receivedAt ?? now();
        $uom = UomCatalog::normalize($uom) ?? UomCatalog::PIECE;

        return DB::transaction(function () use ($partId, $tag, $qty, $uom, $receivedAt, $locationCode) {
            $stock = PartStock::query()
                ->where('part_id', $partId)
                ->whereRaw('LOWER(COALESCE(tag, \'\')) = ?', [strtolower($tag)])
                ->lockForUpdate()
                ->first();

            if ($stock) {
                $stock->increment('qty', $qty);
                if ($locationCode !== null && $stock->location_code === null) {
                    $stock->update(['location_code' => $locationCode]);
                }

                return $stock->fresh();
            }

            return PartStock::create([
                'part_id' => $partId,
                'tag' => $tag,
                'qty' => $qty,
                'qty_unit' => $uom,
                'location_code' => $locationCode,
                'received_at' => $receivedAt,
                'receive_id' => null,
                'price' => null,
                'remarks' => 'WO output',
            ]);
        });
    }
}
