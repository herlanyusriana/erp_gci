<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MaterialIssueFifoOverride;
use App\Models\MaterialIssueItem;
use App\Models\PartStock;
use App\Models\ProductionMaterialReceipt;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Models\WorkOrderMaterialBooking;
use App\Support\UomCatalog;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Aturan invoice FIFO untuk pengeluaran material (Issue Out):
 *
 * - Hanya 1 invoice tertua yang masih berstok yang disarankan.
 * - Saat seluruh stok pada invoice tertua tersebut habis ter-book / ter-scan,
 *   saran otomatis bergeser ke invoice tertua berikutnya.
 * - Pemakaian tag dari invoice lain membutuhkan approval (Propose Pakai) di web
 *   pada level (work_order_item_id, requested_invoice_key).
 */
class MaterialIssueFifoService
{
    public static function normalizeInvoiceDisplay(?string $invoice): ?string
    {
        $trimmed = trim((string) ($invoice ?? ''));

        return $trimmed !== '' && $trimmed !== '-' ? $trimmed : null;
    }

    /**
     * Daftar stok kandidat berurut FIFO beserta sisa qty yang boleh di-book
     * untuk item WO tertentu (termasuk sisa booking web item ini yang belum di-issue).
     *
     * @param  list<int>  $allowedPartIds
     * @return Collection<int, array{
     *     part_stock_id: int,
     *     part_id: int,
     *     tag: string,
     *     tag_key: string,
     *     invoice: string|null,
     *     invoice_key: string,
     *     bookable: float
     * }>
     */
    public function candidatePoolForItem(WorkOrder $workOrder, WorkOrderItem $item, array $allowedPartIds): Collection
    {
        $partIds = array_values(array_unique(array_map('intval', $allowedPartIds)));
        if ($partIds === []) {
            return collect();
        }

        $targetUom = UomCatalog::canonical((string) $item->uom_rm);

        $stocks = PartStock::query()
            ->usable()
            ->whereIn('part_id', $partIds)
            ->where('qty', '>', 0)
            ->with([
                'receive:id,invoice_no,arrival_item_id',
                'receive.arrivalItem:id,arrival_id',
                'receive.arrivalItem.arrival:id,invoice_date',
            ])
            ->get(['id', 'part_id', 'tag', 'qty', 'qty_unit', 'received_at', 'receive_id'])
            ->filter(fn (PartStock $stock): bool => $targetUom === null
                || UomCatalog::areEquivalent((string) $stock->qty_unit, $targetUom))
            ->sortBy(fn (PartStock $stock) => [
                $stock->received_at === null ? 1 : 0,
                $stock->received_at?->getTimestamp() ?? 0,
                $stock->receive?->arrivalItem?->arrival?->invoice_date === null ? 1 : 0,
                $stock->receive?->arrivalItem?->arrival?->invoice_date?->getTimestamp() ?? 0,
                $stock->id,
            ])
            ->values();

        if ($stocks->isEmpty()) {
            return collect();
        }

        $stockIds = $stocks->pluck('id')->all();

        $bookedByStock = WorkOrderMaterialBooking::query()
            ->whereIn('part_stock_id', $stockIds)
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
            ->groupBy('part_stock_id')
            ->selectRaw('part_stock_id, SUM(qty) AS qty')
            ->pluck('qty', 'part_stock_id');

        $ownBookedByStock = WorkOrderMaterialBooking::query()
            ->whereIn('part_stock_id', $stockIds)
            ->where('work_order_id', $workOrder->id)
            ->where('work_order_item_id', $item->id)
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
            ->groupBy('part_stock_id')
            ->selectRaw('part_stock_id, SUM(qty) AS qty')
            ->pluck('qty', 'part_stock_id');

        $pendingIssuedByStock = MaterialIssueItem::query()
            ->whereIn('part_stock_id', $stockIds)
            ->where('work_order_item_id', $item->id)
            ->whereHas('materialIssue', fn ($q) => $q->where('work_order_id', $workOrder->id)->where('status', 'posted'))
            ->whereNotIn('id', ProductionMaterialReceipt::query()->select('material_issue_item_id'))
            ->groupBy('part_stock_id')
            ->selectRaw('part_stock_id, SUM(qty) AS qty')
            ->pluck('qty', 'part_stock_id');

        $pool = [];
        foreach ($stocks as $stock) {
            $booked = (float) ($bookedByStock[$stock->id] ?? 0);
            $ownBooked = (float) ($ownBookedByStock[$stock->id] ?? 0);
            $pendingIssued = (float) ($pendingIssuedByStock[$stock->id] ?? 0);
            $unissuedOwnBooking = max(0.0, $ownBooked - $pendingIssued);
            $bookable = max(0.0, (float) $stock->qty - $booked + $unissuedOwnBooking);

            if ($bookable <= 1e-9) {
                continue;
            }

            $invoice = self::normalizeInvoiceDisplay($stock->receive?->invoice_no);
            $pool[] = [
                'part_stock_id' => (int) $stock->id,
                'part_id' => (int) $stock->part_id,
                'tag' => (string) $stock->tag,
                'tag_key' => mb_strtolower(trim((string) $stock->tag)),
                'invoice' => $invoice,
                'invoice_key' => MaterialIssueFifoOverride::invoiceKey($invoice),
                'bookable' => $bookable,
            ];
        }

        return collect($pool);
    }

    /**
     * Invoice yang sedang disarankan untuk satu item WO (invoice dari tag FIFO tertua).
     */
    public function suggestedInvoiceForItem(WorkOrder $workOrder, WorkOrderItem $item, array $allowedPartIds): ?string
    {
        $first = $this->candidatePoolForItem($workOrder, $item, $allowedPartIds)->first();

        return $first['invoice'] ?? null;
    }

    /**
     * @param  list<int>  $workOrderItemIds
     * @return array<int, array{approved_invoices: list<string>, approved_invoice_keys: list<string>, overrides: list<array<string, mixed>>}>
     */
    public function overridesByItemIds(array $workOrderItemIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map('intval', $workOrderItemIds))));
        if ($itemIds === []) {
            return [];
        }

        $rows = MaterialIssueFifoOverride::query()
            ->with([
                'workOrder:id,wo_no,part_id',
                'workOrder.part:id,part_number,part_name,model',
                'part:id,part_number,part_name,model',
                'requester:id,name',
                'decider:id,name',
            ])
            ->whereIn('work_order_item_id', $itemIds)
            ->orderByDesc('id')
            ->get();

        $grouped = [];
        foreach ($itemIds as $id) {
            $grouped[$id] = [
                'approved_invoices' => [],
                'approved_invoice_keys' => [],
                'overrides' => [],
            ];
        }

        foreach ($rows as $row) {
            $itemId = (int) $row->work_order_item_id;
            $grouped[$itemId]['overrides'][] = $this->serializeOverride($row);

            if ($row->status === MaterialIssueFifoOverride::STATUS_APPROVED) {
                $display = self::normalizeInvoiceDisplay($row->requested_invoice) ?? '';
                $key = (string) $row->requested_invoice_key;
                if (! in_array($key, $grouped[$itemId]['approved_invoice_keys'], true)) {
                    $grouped[$itemId]['approved_invoice_keys'][] = $key;
                    $grouped[$itemId]['approved_invoices'][] = $display;
                }
            }
        }

        return $grouped;
    }

    /**
     * Pastikan setiap scan pada batch untuk item WO ini berasal dari invoice
     * tertua yang tersedia saat giliran scan tersebut, atau invoice yang sudah
     * di-approve di web.
     *
     * @param  list<int>  $allowedPartIds
     * @param  list<array{tag: string, part_id: int|null, qty: float}>  $scans
     */
    public function assertBatchRespectsFifo(WorkOrder $workOrder, WorkOrderItem $item, array $allowedPartIds, array $scans): void
    {
        if ($scans === []) {
            return;
        }

        $pool = $this->candidatePoolForItem($workOrder, $item, $allowedPartIds)->values()->all();
        if ($pool === []) {
            return;
        }

        $approvedKeys = MaterialIssueFifoOverride::query()
            ->where('work_order_item_id', $item->id)
            ->where('status', MaterialIssueFifoOverride::STATUS_APPROVED)
            ->pluck('requested_invoice_key')
            ->flip()
            ->all();

        $remainingByIndex = [];
        foreach ($pool as $idx => $entry) {
            $remainingByIndex[$idx] = (float) $entry['bookable'];
        }

        // Petakan setiap scan ke kandidat pool-nya secara FIFO (sama dengan bookFromTag).
        $resolvedPoolIdx = [];
        foreach ($scans as $scanIdx => $scan) {
            $tagKey = mb_strtolower(trim((string) $scan['tag']));
            $partId = isset($scan['part_id']) && $scan['part_id'] !== null ? (int) $scan['part_id'] : null;
            $qty = (float) $scan['qty'];

            foreach ($pool as $poolIdx => $entry) {
                if ($entry['tag_key'] !== $tagKey) {
                    continue;
                }
                if ($partId !== null && $entry['part_id'] !== $partId) {
                    continue;
                }
                if ($qty > $remainingByIndex[$poolIdx] + 1e-6) {
                    continue;
                }
                $resolvedPoolIdx[$scanIdx] = $poolIdx;
                break;
            }
        }

        if ($resolvedPoolIdx === []) {
            return;
        }

        // Evaluasi bertahap: bila invoice #1 dihabiskan seluruhnya dalam batch ini,
        // invoice #2 otomatis sah pada giliran berikutnya.
        $consumed = [];
        $maxPasses = count($resolvedPoolIdx) + 1;
        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $earliestIdx = null;
            foreach ($pool as $idx => $entry) {
                if ($remainingByIndex[$idx] > 1e-4) {
                    $earliestIdx = $idx;
                    break;
                }
            }
            if ($earliestIdx === null) {
                break;
            }

            $activeKey = $pool[$earliestIdx]['invoice_key'];
            $progressed = false;

            foreach ($resolvedPoolIdx as $scanIdx => $poolIdx) {
                if (isset($consumed[$scanIdx])) {
                    continue;
                }
                $entryKey = $pool[$poolIdx]['invoice_key'];
                if ($entryKey !== $activeKey && ! isset($approvedKeys[$entryKey])) {
                    continue;
                }
                $remainingByIndex[$poolIdx] = max(0.0, $remainingByIndex[$poolIdx] - (float) $scans[$scanIdx]['qty']);
                $consumed[$scanIdx] = true;
                $progressed = true;
                break;
            }

            if (! $progressed) {
                break;
            }
        }

        foreach ($resolvedPoolIdx as $scanIdx => $poolIdx) {
            if (isset($consumed[$scanIdx])) {
                continue;
            }

            $earliestEntry = null;
            foreach ($pool as $idx => $entry) {
                if ($remainingByIndex[$idx] > 1e-4) {
                    $earliestEntry = $entry;
                    break;
                }
            }

            $badEntry = $pool[$poolIdx];
            $badInv = $badEntry['invoice'] ?? __('Tanpa Invoice');
            $sugInv = $earliestEntry['invoice'] ?? __('Tanpa Invoice');

            throw ValidationException::withMessages([
                'items' => __('Tag :tag (Invoice :invoice) di luar invoice yang disarankan (:suggested). Ajukan Propose Pakai dan tunggu approval di web.', [
                    'tag' => $badEntry['tag'],
                    'invoice' => $badInv,
                    'suggested' => $sugInv,
                ]),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeOverride(MaterialIssueFifoOverride $override): array
    {
        $override->loadMissing([
            'workOrder:id,wo_no,part_id',
            'workOrder.part:id,part_number,part_name,model',
            'part:id,part_number,part_name,model',
            'requester:id,name',
            'decider:id,name',
        ]);

        return [
            'id' => (int) $override->id,
            'work_order_id' => (int) $override->work_order_id,
            'work_order_item_id' => (int) $override->work_order_item_id,
            'wo_no' => $override->workOrder?->wo_no,
            'fg_part_number' => $override->workOrder?->part?->part_number,
            'fg_part_name' => $override->workOrder?->part?->part_name,
            'fg_model' => $override->workOrder?->part?->model,
            'part_id' => $override->part_id !== null ? (int) $override->part_id : null,
            'part_number' => $override->part?->part_number,
            'part_name' => $override->part?->part_name,
            'model' => $override->part?->model,
            'requested_tag' => $override->requested_tag,
            'requested_invoice' => $override->requested_invoice,
            'requested_invoice_key' => $override->requested_invoice_key,
            'suggested_invoice' => $override->suggested_invoice,
            'status' => $override->status,
            'reason' => $override->reason,
            'requested_by' => $override->requested_by !== null ? (int) $override->requested_by : null,
            'requester_name' => $override->requester?->name,
            'requested_operator_name' => $override->requested_operator_name,
            'requested_at' => $override->requested_at?->toIso8601String(),
            'decided_by' => $override->decided_by !== null ? (int) $override->decided_by : null,
            'decider_name' => $override->decider?->name,
            'decided_at' => $override->decided_at?->toIso8601String(),
            'decision_notes' => $override->decision_notes,
        ];
    }
}
