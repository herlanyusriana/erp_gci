<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\PurchaseOrderItem;

/**
 * Batas kuantitas satu baris PO (PO + part).
 *
 * Total kedatangan maupun total penerimaan tidak boleh melebihi qty yang
 * dipesan, berapa pun jumlah dokumen kedatangan yang dibuat untuk PO itu.
 * Perbandingan memakai basis item: berat bila diisi, selain itu qty barang.
 */
final class PurchaseOrderLimit
{
    /**
     * Baris PO untuk kombinasi PO + part, atau null bila tidak terhubung.
     */
    public static function poItem(?int $purchaseOrderId, ?int $partId): ?PurchaseOrderItem
    {
        if ($purchaseOrderId === null || $partId === null) {
            return null;
        }

        return PurchaseOrderItem::query()
            ->with('part.uom')
            ->where('purchase_order_id', $purchaseOrderId)
            ->where('part_id', $partId)
            ->first();
    }

    /**
     * Kontribusi kuantitas satu item kedatangan terhadap satuan baris PO.
     *
     * Untuk PO berbasis berat (KGM/KG), nilai diambil dari `weight_nett` (fallback `qty_goods`).
     * Untuk PO non-berat (PCS/SHEET/BAG/dll.), nilai diambil dari `qty_goods` meskipun
     * operator juga mengisi `weight_nett`, sepanjang `unit_goods` cocok dengan satuan PO.
     */
    public static function itemContributionForPoUnit(
        ?float $qtyGoods,
        ?string $unitGoods,
        ?float $weightNett,
        ?string $unitWeight,
        string $poUnit,
    ): ?float {
        $normalizedPoUnit = UomCatalog::normalize($poUnit);
        if ($normalizedPoUnit === null) {
            return null;
        }

        if (UomCatalog::isWeight($normalizedPoUnit)) {
            if ((float) $weightNett > 0) {
                return (float) $weightNett;
            }

            if (UomCatalog::isWeight($unitGoods) && (float) $qtyGoods > 0) {
                return (float) $qtyGoods;
            }

            return 0.0;
        }

        $normGoods = UomCatalog::normalize($unitGoods);
        if ($normGoods === null || $normGoods === $normalizedPoUnit) {
            return (float) ($qtyGoods ?? 0);
        }

        return null;
    }

    /**
     * Kuantitas & satuan pembanding satu item kedatangan.
     *
     * @return array{0: float, 1: string}|null null bila satuannya tidak diketahui
     */
    public static function arrivalBasis(
        ?float $qtyGoods,
        ?string $unitGoods,
        ?float $weightNett,
        ?string $unitWeight,
        ?string $unitBundle = null,
    ): ?array {
        $goodsUnit = UomCatalog::normalize($unitGoods);
        $useWeight = (float) $weightNett > 0 && (
            $goodsUnit === null
            || UomCatalog::isWeight($goodsUnit)
            || $goodsUnit === 'COIL'
            || UomCatalog::normalize($unitBundle) === 'COIL'
        );

        if ($useWeight) {
            return [(float) $weightNett, UomCatalog::normalize($unitWeight) ?? UomCatalog::WEIGHT];
        }

        return $goodsUnit === null ? null : [(float) $qtyGoods, $goodsUnit];
    }

    /**
     * Kuantitas & satuan pembanding satu penerimaan.
     *
     * @return array{0: float, 1: string}|null
     */
    public static function receiveBasis(IncomingReceive $receive): ?array
    {
        return self::arrivalBasis(
            (float) $receive->qty,
            $receive->qty_unit,
            $receive->net_weight,
            $receive->arrivalItem?->unit_weight,
            $receive->arrivalItem?->unit_bundle ?? $receive->bundle_unit,
        );
    }

    /**
     * Sisa qty PO yang masih boleh dikedatangkan untuk satu baris PO.
     *
     * @return array{po_qty: float, arrived: float, remaining: float, unit: string}|null null bila item tidak
     *                                                                                   terhubung ke baris PO atau satuannya berbeda
     */
    public static function arrivalLimit(
        int $purchaseOrderId,
        int $partId,
        ?string $unit = null,
        ?int $excludeArrivalItemId = null,
        ?int $excludeArrivalId = null,
    ): ?array {
        $poItem = self::poItem($purchaseOrderId, $partId);
        if ($poItem === null) {
            return null;
        }

        $poUnit = UomCatalog::normalize($poItem->unit)
            ?? UomCatalog::normalize($poItem->part?->uom?->code);
        if ($poUnit === null) {
            return null;
        }

        if ($unit !== null && ! UomCatalog::isWeight($poUnit) && UomCatalog::normalize($unit) !== $poUnit) {
            return null;
        }

        $poQty = (float) $poItem->qty;
        $arrived = self::arrivedQty($purchaseOrderId, $partId, $poUnit, $excludeArrivalItemId, $excludeArrivalId);

        return [
            'po_qty' => $poQty,
            'arrived' => $arrived,
            'remaining' => max(0.0, $poQty - $arrived),
            'unit' => $poUnit,
        ];
    }

    /**
     * Sisa qty PO yang masih boleh diterima untuk satu item kedatangan.
     *
     * @return array{po_qty: float, remaining: float}|null
     */
    public static function receiveLimit(IncomingArrivalItem $item, ?int $excludeReceiveId = null): ?array
    {
        $purchaseOrderId = $item->arrival?->purchase_order_id;
        $partId = $item->part_id;

        if ($purchaseOrderId === null || $partId === null) {
            return null;
        }

        $basis = self::arrivalBasis($item->qty_goods, $item->unit_goods, $item->weight_nett, $item->unit_weight, $item->unit_bundle);
        if ($basis === null) {
            return null;
        }

        $unit = $basis[1];
        $poItem = self::poItem((int) $purchaseOrderId, (int) $partId);
        if ($poItem === null || UomCatalog::normalize($poItem->unit) !== $unit) {
            return null;
        }

        $poQty = (float) $poItem->qty;

        return [
            'po_qty' => $poQty,
            'remaining' => max(0.0, $poQty - self::receivedQty((int) $purchaseOrderId, (int) $partId, $unit, $excludeReceiveId)),
        ];
    }

    /** Total kuantitas kedatangan pada satu baris PO, dalam satuan tertentu. */
    public static function arrivedQty(
        int $purchaseOrderId,
        int $partId,
        string $unit,
        ?int $excludeArrivalItemId = null,
        ?int $excludeArrivalId = null,
    ): float {
        $items = IncomingArrivalItem::query()
            ->with('arrival:id,purchase_order_id')
            ->where('part_id', $partId)
            ->whereHas('arrival', fn ($query) => $query
                ->where('purchase_order_id', $purchaseOrderId)
                ->where(fn ($status) => $status->whereNull('status')->orWhere('status', '!=', 'cancelled'))
                ->when($excludeArrivalId !== null, fn ($q) => $q->whereKeyNot($excludeArrivalId)))
            ->when($excludeArrivalItemId !== null, fn ($query) => $query->whereKeyNot($excludeArrivalItemId))
            ->get();

        $total = 0.0;

        foreach ($items as $item) {
            $contribution = self::itemContributionForPoUnit(
                (float) $item->qty_goods,
                $item->unit_goods,
                $item->weight_nett !== null ? (float) $item->weight_nett : null,
                $item->unit_weight,
                $unit,
            );

            if ($contribution !== null) {
                $total += $contribution;
            }
        }

        return $total;
    }

    /** Total kuantitas yang sudah diterima ke stok pada satu baris PO. */
    public static function receivedQty(
        int $purchaseOrderId,
        int $partId,
        string $unit,
        ?int $excludeReceiveId = null,
    ): float {
        $receives = IncomingReceive::query()
            ->with('arrivalItem:id,arrival_id,part_id,unit_weight,unit_bundle')
            ->whereHas('arrivalItem', fn ($query) => $query
                ->where('part_id', $partId)
                ->whereHas('arrival', fn ($arrival) => $arrival->where('purchase_order_id', $purchaseOrderId)))
            ->when($excludeReceiveId !== null, fn ($query) => $query->whereKeyNot($excludeReceiveId))
            ->get();

        $total = 0.0;

        foreach ($receives as $receive) {
            $basis = self::receiveBasis($receive);

            if ($basis !== null && $basis[1] === $unit) {
                $total += $basis[0];
            }
        }

        return $total;
    }

    /**
     * Hitung total kuantitas tiba untuk satu item PO dari koleksi arrival yang sudah dimuat.
     *
     * @param  iterable<int, IncomingArrival>  $arrivals
     */
    public static function arrivedQtyFromArrivals(PurchaseOrderItem $item, iterable $arrivals): float
    {
        $poUnit = UomCatalog::normalize($item->unit)
            ?? UomCatalog::normalize($item->part?->uom?->code)
            ?? UomCatalog::WEIGHT;

        $arrived = 0.0;

        foreach ($arrivals as $arrival) {
            if ($arrival->status === 'cancelled') {
                continue;
            }

            foreach ($arrival->items as $arrItem) {
                if ((int) $arrItem->part_id !== (int) $item->part_id) {
                    continue;
                }

                $contribution = self::itemContributionForPoUnit(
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
        }

        return round($arrived, 4);
    }
}
