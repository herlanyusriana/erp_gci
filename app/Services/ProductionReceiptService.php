<?php

namespace App\Services;

use App\Models\ConfigMaster;
use App\Models\Location;
use App\Models\Machine;
use App\Models\MaterialIssue;
use App\Models\MaterialIssueItem;
use App\Models\PartStock;
use App\Models\ProductionMaterialReceipt;
use App\Models\ProductionPlanItem;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Models\WorkOrderMaterialBooking;
use App\Support\MachineRouting;
use App\Support\UomCatalog;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Penerimaan material oleh production di lantai.
 *
 * Setelah warehouse issue-out (scan tag → release WO), operator produksi
 * scan tag material yang sama + QR mesin tujuan. Saat konfirmasi, **stok
 * gudang benar-benar berkurang** — booking dilepas, `part_stocks.qty` turun.
 */
class ProductionReceiptService
{
    public function resolve(string $tag, ?int $partId = null): array
    {
        return $this->issuedItemsForTag($tag)
            ->when($partId !== null, fn (Builder $query) => $query->where('part_id', $partId))
            ->whereNotIn('id', ProductionMaterialReceipt::query()->select('material_issue_item_id'))
            ->with(['materialIssue.workOrder', 'part'])
            ->orderBy('id')->get()->map(fn (MaterialIssueItem $item) => [
                'material_issue_item_id' => $item->id,
                'material_issue_id' => $item->material_issue_id,
                'issue_no' => $item->materialIssue->issue_no,
                'work_order_id' => $item->materialIssue->work_order_id,
                'wo_no' => $item->materialIssue->workOrder->wo_no,
                'work_order_item_id' => $item->work_order_item_id,
                'tag' => $item->tag,
                'part_id' => $item->part_id,
                'part' => $item->part?->only(['part_number', 'part_name', 'model', 'size']),
                'qty' => $item->qty,
                'uom' => $item->uom,
                'invoice' => $item->invoice,
                'supplier' => $item->supplier,
                'status' => 'pending',
            ])->all();
    }

    /**
     * Daftar tag material yang sudah di-issue gudang (status posted, WO released/in_progress)
     * namun belum diterima di lantai produksi dan sesuai grup routing mesin ini.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingForMachine(Machine $machine): array
    {
        if (! $machine->is_active) {
            return [];
        }

        $items = MaterialIssueItem::query()
            ->where('qty', '>', 0)
            ->whereNotIn('id', ProductionMaterialReceipt::query()->select('material_issue_item_id'))
            ->whereHas('materialIssue', fn (Builder $query) => $query
                ->where('status', 'posted')
                ->whereHas('workOrder', fn (Builder $wo) => $wo->whereIn('status', ['released', 'in_progress'])))
            ->with([
                'materialIssue:id,issue_no,work_order_id,issue_date',
                'materialIssue.workOrder:id,wo_no,status',
                'workOrderItem:id,work_order_id,machine_id,parent_part_id,sequence,uom_rm',
                'workOrderItem.machine:id,machine_code,machine_name',
                'part:id,part_number,part_name,model,size',
            ])
            ->orderBy('id')
            ->get();

        $woIds = $items
            ->pluck('workOrderItem.work_order_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $plannedByOrigin = [];
        $plannedByWip = [];
        if ($woIds !== []) {
            $plannedItems = ProductionPlanItem::query()
                ->where('machine_id', $machine->id)
                ->where('target_d', '>', 0)
                ->whereIn('work_order_id', $woIds)
                ->get(['work_order_id', 'origin_machine_id', 'wip_part_id']);

            foreach ($plannedItems as $pi) {
                $wId = (int) $pi->work_order_id;
                if ($pi->origin_machine_id !== null) {
                    $plannedByOrigin[$wId.'|'.((int) $pi->origin_machine_id)] = true;
                }
                if ($pi->wip_part_id !== null) {
                    $plannedByWip[$wId.'|'.((int) $pi->wip_part_id)] = true;
                }
            }
        }

        return $items
            ->filter(function (MaterialIssueItem $item) use ($machine, $plannedByOrigin, $plannedByWip): bool {
                $woItem = $item->workOrderItem;
                if ($woItem === null) {
                    return false;
                }
                if ($woItem->machine_id === null || (int) $woItem->machine_id === (int) $machine->id) {
                    return true;
                }

                $wId = (int) $woItem->work_order_id;
                if (isset($plannedByOrigin[$wId.'|'.((int) $woItem->machine_id)])) {
                    return true;
                }

                return $woItem->parent_part_id !== null
                    && isset($plannedByWip[$wId.'|'.((int) $woItem->parent_part_id)]);
            })
            ->sortBy(function (MaterialIssueItem $item) use ($machine, $plannedByOrigin, $plannedByWip): array {
                $woItem = $item->workOrderItem;
                $wId = (int) ($woItem?->work_order_id ?? 0);
                $isPlannedHere = $woItem !== null && (
                    ($woItem->machine_id !== null && isset($plannedByOrigin[$wId.'|'.((int) $woItem->machine_id)]))
                    || ($woItem->parent_part_id !== null && isset($plannedByWip[$wId.'|'.((int) $woItem->parent_part_id)]))
                );
                $exactMachine = ((int) ($woItem?->machine_id ?? 0) === (int) $machine->id || $isPlannedHere) ? 0 : 1;

                return [$exactMachine, (int) ($woItem?->sequence ?? 0), (int) $item->id];
            })
            ->values()
            ->map(fn (MaterialIssueItem $item) => [
                'material_issue_item_id' => (int) $item->id,
                'material_issue_id' => (int) $item->material_issue_id,
                'issue_no' => $item->materialIssue?->issue_no,
                'work_order_id' => (int) $item->materialIssue?->work_order_id,
                'wo_no' => $item->materialIssue?->workOrder?->wo_no,
                'work_order_item_id' => (int) $item->work_order_item_id,
                'tag' => $item->tag,
                'part_id' => (int) $item->part_id,
                'part' => $item->part?->only(['part_number', 'part_name', 'model', 'size']),
                'qty' => (float) $item->qty,
                'uom' => $item->uom,
                'invoice' => $item->invoice,
                'supplier' => $item->supplier,
                'status' => 'pending',
            ])
            ->all();
    }

    private function issuedItemsForTag(string $tag): Builder
    {
        return MaterialIssueItem::query()
            ->whereRaw('LOWER(tag) = ?', [mb_strtolower(trim($tag))])
            ->whereHas('materialIssue', fn (Builder $query) => $query->where('status', 'posted')
                ->whereHas('workOrder', fn (Builder $wo) => $wo->whereIn('status', ['released', 'in_progress'])));
    }

    public function confirm(?string $tag, int $machineId, ?int $userId = null, ?string $notes = null, ?int $materialIssueItemId = null, ?string $operatorName = null): ProductionMaterialReceipt
    {
        return DB::transaction(function () use ($tag, $machineId, $userId, $notes, $materialIssueItemId, $operatorName) {
            if ($materialIssueItemId === null) {
                $ids = $this->issuedItemsForTag($tag ?? '')->pluck('id');
                if ($ids->count() !== 1) {
                    throw ValidationException::withMessages(['tag' => __('Pilih item bon material yang tepat.')]);
                }
                $materialIssueItemId = (int) $ids->sole();
            }
            $issueItem = MaterialIssueItem::query()->find($materialIssueItemId);
            if ($issueItem === null || ($tag !== null && mb_strtolower(trim($tag)) !== mb_strtolower((string) $issueItem->tag))) {
                throw ValidationException::withMessages(['material_issue_item_id' => __('Item bon material tidak valid.')]);
            }
            $issue = MaterialIssue::query()->find($issueItem->material_issue_id);
            $wo = $issue ? WorkOrder::query()->lockForUpdate()->find($issue->work_order_id) : null;
            $issue = $issue ? MaterialIssue::query()->lockForUpdate()->find($issue->id) : null;
            $issueItem = MaterialIssueItem::query()->lockForUpdate()->find($materialIssueItemId);
            if ($issueItem === null || $issue === null || $wo === null
                || $issue->work_order_id !== $wo->id || $issueItem->material_issue_id !== $issue->id
                || ($tag !== null && mb_strtolower(trim($tag)) !== mb_strtolower((string) $issueItem->tag))) {
                throw ValidationException::withMessages(['material_issue_item_id' => __('Item bon material tidak valid.')]);
            }
            $woItem = WorkOrderItem::query()->lockForUpdate()->find($issueItem->work_order_item_id);
            if ($issue?->status !== 'posted' || $wo === null || ! in_array($wo->status, ['released', 'in_progress'], true)
                || $woItem === null || $woItem->work_order_id !== $wo->id || $issueItem->qty <= 0
                || UomCatalog::normalize((string) $issueItem->uom) === null
                || ! UomCatalog::areEquivalent((string) $woItem->uom_rm, (string) $issueItem->uom)) {
                throw ValidationException::withMessages(['material_issue_item_id' => __('Item bon material tidak valid.')]);
            }
            $machine = Machine::query()->lockForUpdate()->find($machineId);
            MachineRouting::assertEligible($machine, $woItem);
            if (ProductionMaterialReceipt::where('material_issue_item_id', $issueItem->id)->exists()) {
                throw ValidationException::withMessages(['material_issue_item_id' => __('Item bon material sudah diterima.')]);
            }
            $stock = PartStock::query()->lockForUpdate()->find($issueItem->part_stock_id);
            if ($stock === null || $stock->part_id !== $issueItem->part_id
                || mb_strtolower((string) $stock->tag) !== mb_strtolower((string) $issueItem->tag)
                || ! UomCatalog::areEquivalent((string) $stock->qty_unit, (string) $issueItem->uom)
                || BigDecimal::of($stock->getRawOriginal('qty'))->isLessThan($issueItem->getRawOriginal('qty'))) {
                throw ValidationException::withMessages(['material_issue_item_id' => __('Stok bon material tidak mencukupi atau tidak valid.')]);
            }
            $bookings = WorkOrderMaterialBooking::query()
                ->where('work_order_id', $wo->id)->where('work_order_item_id', $woItem->id)
                ->where('part_id', $issueItem->part_id)->where('part_stock_id', $stock->id)
                ->whereRaw('LOWER(tag) = ?', [mb_strtolower((string) $issueItem->tag)])
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
                ->orderBy('id')->lockForUpdate()->get();
            if ($bookings->isEmpty() || $bookings->contains(fn ($booking) => $booking->qty <= 0
                || ! UomCatalog::areEquivalent((string) $booking->uom, (string) $issueItem->uom))
                || $bookings->sum('qty') + 1e-9 < $issueItem->qty) {
                throw ValidationException::withMessages(['material_issue_item_id' => __('Booking bon material tidak mencukupi atau tidak valid.')]);
            }
            $remaining = $issueItem->qty;
            foreach ($bookings as $booking) {
                if ($remaining <= 1e-9) {
                    break;
                }
                $taken = min($remaining, $booking->qty);
                if ($booking->qty - $taken > 1e-9) {
                    $transferred = $booking->replicate();
                    $transferred->fill(['qty' => $taken, 'status' => WorkOrderMaterialBooking::STATUS_TRANSFERRED, 'transferred_at' => now(), 'updated_by' => $userId])->save();
                    $booking->update(['qty' => $booking->qty - $taken, 'updated_by' => $userId]);
                } else {
                    $booking->update(['status' => WorkOrderMaterialBooking::STATUS_TRANSFERRED, 'transferred_at' => now(), 'updated_by' => $userId]);
                }
                $remaining -= $taken;
            }
            $warehouseRemaining = BigDecimal::of($stock->getRawOriginal('qty'))->minus($issueItem->getRawOriginal('qty'));
            PartStock::query()->whereKey($stock->id)->update(['qty' => (string) $warehouseRemaining]);

            $cleanOperator = $operatorName !== null && trim($operatorName) !== '' ? trim($operatorName) : null;
            if ($cleanOperator !== null && blank($issue->received_by)) {
                $issue->update(['received_by' => $cleanOperator]);
            }

            return ProductionMaterialReceipt::create([
                'material_issue_item_id' => $issueItem->id,
                'transfer_status' => 'transferred',
                'work_order_id' => $wo->id,
                'work_order_item_id' => $woItem->id,
                'part_stock_id' => $stock->id,
                'qty' => $issueItem->getRawOriginal('qty'),
                'qty_consumed' => 0,
                'uom' => UomCatalog::canonical((string) $issueItem->uom) ?? UomCatalog::normalize((string) $issueItem->uom),
                'invoice' => $issueItem->invoice,
                'supplier' => $issueItem->supplier,
                'tag' => $issueItem->tag,
                'part_id' => $issueItem->part_id,
                'machine_id' => $machineId,
                'location_code' => $this->resolveMachineLocationCode($machine),
                'received_by' => $userId,
                'operator_name' => $cleanOperator,
                'received_at' => now(),
                'notes' => $notes,
            ]);
        });
    }

    private function resolveMachineLocationCode(Machine $machine): ?string
    {
        $locationCode = Location::query()
            ->where('type', Location::TYPE_MACHINE)
            ->whereRaw('LOWER(code) = ?', [mb_strtolower((string) $machine->machine_code)])
            ->orderBy('id')
            ->value('code');

        if ($locationCode !== null && $locationCode !== '') {
            return (string) $locationCode;
        }

        return $machine->machine_code !== '' ? $machine->machine_code : null;
    }

    /**
     * Catat penerimaan beberapa tag material sekaligus ke satu mesin.
     *
     * @param  list<array{tag?: string|null, material_issue_item_id?: int|null}>  $items
     * @return list<ProductionMaterialReceipt>
     */
    public function confirmBatch(array $items, int $machineId, ?int $userId = null, ?string $notes = null, ?string $operatorName = null): array
    {
        return DB::transaction(function () use ($items, $machineId, $userId, $notes, $operatorName) {
            $receipts = [];
            foreach ($items as $item) {
                $receipts[] = $this->confirm(
                    tag: $item['tag'] ?? null,
                    machineId: $machineId,
                    userId: $userId,
                    notes: $notes,
                    materialIssueItemId: isset($item['material_issue_item_id']) ? (int) $item['material_issue_item_id'] : null,
                    operatorName: $operatorName,
                );
            }

            return $receipts;
        });
    }

    /**
     * Daftar penerimaan untuk sebuah mesin pada tanggal tertentu.
     *
     * @return list<ProductionMaterialReceipt>
     */
    public function receiptsByMachine(int $machineId, ?string $date = null): array
    {
        $timezone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', (string) config('app.timezone'));
        $targetDate = $date ?? Carbon::now($timezone)->toDateString();
        $start = Carbon::parse($targetDate, $timezone)->startOfDay()->setTimezone((string) config('app.timezone'));
        $end = $start->copy()->addDay();

        return ProductionMaterialReceipt::query()
            ->where('machine_id', $machineId)
            ->where('received_at', '>=', $start)
            ->where('received_at', '<', $end)
            ->with([
                'part:id,part_number,part_name,model,size',
                'receiver:id,name',
                'machine:id,machine_code,machine_name',
                'workOrder:id,wo_no',
                'materialIssueItem:id,material_issue_id,invoice,supplier',
                'materialIssueItem.materialIssue:id,issue_no',
            ])
            ->orderByDesc('received_at')
            ->get()
            ->all();
    }
}
