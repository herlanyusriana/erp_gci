<?php

namespace App\Services;

use App\Models\Machine;
use App\Models\PartStock;
use App\Models\ProductionPlanItem;
use App\Models\ProductionResult;
use App\Models\ProductionWipReceipt;
use App\Models\WorkOrderItem;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductionWipReceiptService
{
    /**
     * Daftar WIP dari proses sebelumnya yang mengarah ke mesin ini dan masih
     * memiliki sisa qty belum diterima.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingForMachine(Machine $machine): array
    {
        if (! $machine->is_active) {
            return [];
        }

        $results = ProductionResult::query()
            ->where('wip_handover_required', true)
            ->where('is_rollover', false)
            ->where('qty_good', '>', 0)
            ->whereIn('label_status', [
                ProductionResult::LABEL_PENDING,
                ProductionResult::LABEL_PRINTED,
            ])
            ->whereHas('workOrder', fn ($q) => $q->where('status', 'in_progress'))
            ->with([
                'workOrder:id,wo_no,status',
                'parentPart:id,part_number,part_name,model,size',
                'machine:id,machine_code,machine_name',
                'process:id,process_name',
                'outputPartStock:id,tag,qty',
            ])
            ->withSum('wipReceipts as received_qty', 'qty')
            ->orderBy('id')
            ->get();

        if ($results->isEmpty()) {
            return [];
        }

        $woIds = $results->pluck('work_order_id')->unique()->values()->all();
        $partIds = $results->pluck('parent_part_id')->unique()->values()->all();

        $nextStepItems = WorkOrderItem::query()
            ->whereIn('work_order_id', $woIds)
            ->whereIn('child_part_id', $partIds)
            ->with(['machine:id,machine_code,machine_name', 'process:id,process_name'])
            ->get()
            ->groupBy(fn (WorkOrderItem $item): string => $item->work_order_id.'#'.$item->child_part_id);

        $plannedByOrigin = [];
        $plannedByWip = [];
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

        return $results
            ->filter(function (ProductionResult $result) use ($machine, $nextStepItems, $plannedByOrigin, $plannedByWip): bool {
                $qtyTotal = (float) $result->qty_good;
                $qtyReceived = (float) ($result->received_qty ?? 0);
                if (($qtyTotal - $qtyReceived) <= 0.0001) {
                    return false;
                }

                $pairKey = $result->work_order_id.'#'.$result->parent_part_id;
                /** @var Collection<int, WorkOrderItem> $downstream */
                $downstream = $nextStepItems->get($pairKey, collect());

                return $this->matchesTargetMachine($machine, $downstream, $plannedByOrigin, $plannedByWip);
            })
            ->map(function (ProductionResult $result): array {
                $qtyTotal = (float) $result->qty_good;
                $qtyReceived = (float) ($result->received_qty ?? 0);
                $qtyRemaining = max(0.0, $qtyTotal - $qtyReceived);

                return [
                    'production_result_id' => (int) $result->id,
                    'work_order_id' => (int) $result->work_order_id,
                    'wo_no' => $result->workOrder?->wo_no,
                    'part_id' => (int) $result->parent_part_id,
                    'part' => $result->parentPart?->only(['part_number', 'part_name', 'model', 'size']),
                    'source_machine_id' => $result->machine_id !== null ? (int) $result->machine_id : null,
                    'source_machine_name' => $result->machine?->machine_name,
                    'source_process' => $result->process?->process_name,
                    'tag' => $result->outputPartStock?->tag,
                    'qty_total' => round($qtyTotal, 4),
                    'qty_received' => round($qtyReceived, 4),
                    'qty_remaining' => round($qtyRemaining, 4),
                    'uom' => $result->uom ?: 'PCS',
                    'label_status' => (string) $result->label_status,
                    'result_date' => $result->result_date?->toDateString(),
                    'shift' => $result->shift,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Resolve QR label WIP (JSON `{type:"wip", ...}` atau tag stok WIP) untuk
     * konfirmasi penerimaan di mesin tujuan.
     *
     * @return array<string, mixed>
     */
    public function resolveQr(string $qrPayload, Machine $targetMachine): array
    {
        $raw = trim($qrPayload);
        if ($raw === '') {
            throw ValidationException::withMessages([
                'qr_payload' => __('QR label WIP tidak boleh kosong.'),
            ]);
        }

        $resultIds = [];
        $labelQty = null;
        $labelNo = null;
        $totalLabels = null;
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $type = strtolower((string) ($decoded['type'] ?? ''));
            if ($type !== 'wip') {
                throw ValidationException::withMessages([
                    'qr_payload' => $type === 'fg'
                        ? __('QR ini adalah label FG, bukan label WIP.')
                        : __('QR yang dipindai bukan label WIP.'),
                ]);
            }

            $kind = strtolower((string) ($decoded['kind'] ?? 'good'));
            if ($kind === 'ng') {
                throw ValidationException::withMessages([
                    'qr_payload' => __('Label WIP NG tidak dapat diterima untuk proses produksi.'),
                ]);
            }

            if (isset($decoded['qty']) && is_numeric($decoded['qty']) && (float) $decoded['qty'] > 0) {
                $labelQty = (float) $decoded['qty'];
            }
            if (isset($decoded['label_no']) && is_numeric($decoded['label_no'])) {
                $labelNo = (int) $decoded['label_no'];
            }
            if (isset($decoded['total_labels']) && is_numeric($decoded['total_labels'])) {
                $totalLabels = (int) $decoded['total_labels'];
            }

            if (! empty($decoded['result_ids']) && is_array($decoded['result_ids'])) {
                $resultIds = array_values(array_unique(array_filter(array_map('intval', $decoded['result_ids']))));
            } elseif (! empty($decoded['result_id'])) {
                $resultIds = [(int) $decoded['result_id']];
            }
        } else {
            $stock = PartStock::query()
                ->whereRaw('LOWER(tag) = ?', [mb_strtolower($raw)])
                ->first();
            if ($stock !== null) {
                $found = ProductionResult::query()
                    ->where('output_part_stock_id', $stock->id)
                    ->first();
                if ($found !== null) {
                    $resultIds = [(int) $found->id];
                }
            }
        }

        if ($resultIds === []) {
            throw ValidationException::withMessages([
                'qr_payload' => __('Label WIP tidak ditemukan.'),
            ]);
        }

        $results = ProductionResult::query()
            ->whereIn('id', $resultIds)
            ->with([
                'workOrder:id,wo_no,status',
                'parentPart:id,part_number,part_name,model,size',
                'machine:id,machine_code,machine_name',
                'process:id,process_name',
                'outputPartStock:id,tag,qty',
            ])
            ->withSum('wipReceipts as received_qty', 'qty')
            ->orderBy('id')
            ->get();

        if ($results->isEmpty()) {
            throw ValidationException::withMessages([
                'qr_payload' => __('Data hasil produksi untuk label WIP ini tidak ditemukan.'),
            ]);
        }

        $anchor = $results->first();
        $this->validateResultsForMachine($results, $targetMachine);

        $qtyTotal = (float) $results->sum('qty_good');
        $qtyReceived = (float) $results->sum(fn (ProductionResult $r): float => (float) ($r->received_qty ?? 0));
        $resultRemaining = max(0.0, $qtyTotal - $qtyReceived);

        if ($resultRemaining <= 0.0001) {
            throw ValidationException::withMessages([
                'qr_payload' => __('Seluruh qty pada label WIP ini sudah diterima sebelumnya.'),
            ]);
        }

        // Jika label dicetak per packing (mis. 250 PCS/BOX dari total 537 PCS),
        // default qty yang diterima mengikuti qty pada label QR yang dipindai,
        // dibatasi sisa hasil produksi yang belum diterima.
        $effectiveRemaining = $labelQty !== null
            ? min($labelQty, $resultRemaining)
            : $resultRemaining;
        $effectiveTotal = $labelQty ?? $qtyTotal;

        return [
            'result_ids' => $results->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
            'work_order_id' => (int) $anchor->work_order_id,
            'wo_no' => $anchor->workOrder?->wo_no,
            'part_id' => (int) $anchor->parent_part_id,
            'part' => $anchor->parentPart?->only(['part_number', 'part_name', 'model', 'size']),
            'source_machine_id' => $anchor->machine_id !== null ? (int) $anchor->machine_id : null,
            'source_machine_name' => $anchor->machine?->machine_name,
            'source_process' => $anchor->process?->process_name,
            'tag' => $anchor->outputPartStock?->tag,
            'qty_total' => round($effectiveTotal, 4),
            'qty_received' => round($qtyReceived, 4),
            'qty_remaining' => round($effectiveRemaining, 4),
            'result_qty_total' => round($qtyTotal, 4),
            'result_qty_remaining' => round($resultRemaining, 4),
            'label_qty' => $labelQty !== null ? round($labelQty, 4) : null,
            'label_no' => $labelNo,
            'total_labels' => $totalLabels,
            'uom' => $anchor->uom ?: 'PCS',
            'label_status' => (string) $anchor->label_status,
            'result_date' => $anchor->result_date?->toDateString(),
            'shift' => $anchor->shift,
        ];
    }

    /**
     * Catat penerimaan WIP di mesin tujuan (mendukung penerimaan utuh maupun sebagian).
     *
     * @param  list<int>  $resultIds
     * @return list<ProductionWipReceipt>
     */
    public function confirm(
        array $resultIds,
        int $targetMachineId,
        float $qty,
        ?int $userId = null,
        ?string $operatorName = null,
        ?string $notes = null,
    ): array {
        $resultIds = array_values(array_unique(array_filter(array_map('intval', $resultIds))));
        if ($resultIds === []) {
            throw ValidationException::withMessages([
                'result_ids' => __('Label WIP tidak valid.'),
            ]);
        }

        try {
            $requested = BigDecimal::of($qty)->toScale(4);
        } catch (MathException) {
            throw ValidationException::withMessages([
                'qty' => __('Qty penerimaan WIP tidak valid.'),
            ]);
        }

        if ($requested->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages([
                'qty' => __('Qty penerimaan WIP harus lebih dari 0.'),
            ]);
        }

        return DB::transaction(function () use ($resultIds, $targetMachineId, $requested, $userId, $operatorName, $notes): array {
            $targetMachine = Machine::query()->lockForUpdate()->findOrFail($targetMachineId);

            $results = ProductionResult::query()
                ->whereIn('id', $resultIds)
                ->with(['workOrder', 'parentPart', 'outputPartStock'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($results->isEmpty()) {
                throw ValidationException::withMessages([
                    'result_ids' => __('Data hasil produksi WIP tidak ditemukan.'),
                ]);
            }

            $this->validateResultsForMachine($results, $targetMachine);

            $existingByResult = ProductionWipReceipt::query()
                ->whereIn('production_result_id', $results->pluck('id')->all())
                ->selectRaw('production_result_id, COALESCE(SUM(qty), 0) AS received_sum')
                ->groupBy('production_result_id')
                ->pluck('received_sum', 'production_result_id');

            $totalRemaining = BigDecimal::zero();
            $remainingByResult = [];
            foreach ($results as $result) {
                $total = BigDecimal::of($result->getRawOriginal('qty_good'));
                $received = BigDecimal::of($existingByResult[$result->id] ?? 0);
                $rem = $total->minus($received);
                if ($rem->isGreaterThan(0)) {
                    $remainingByResult[$result->id] = $rem;
                    $totalRemaining = $totalRemaining->plus($rem);
                }
            }

            if ($totalRemaining->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages([
                    'qty' => __('Seluruh qty pada label WIP ini sudah diterima sebelumnya.'),
                ]);
            }

            if ($requested->isGreaterThan($totalRemaining)) {
                throw ValidationException::withMessages([
                    'qty' => __('Qty melebihi sisa label WIP (:remaining).', [
                        'remaining' => rtrim(rtrim((string) $totalRemaining, '0'), '.'),
                    ]),
                ]);
            }

            $toTake = $requested;
            $created = [];
            $now = now();
            $cleanOperator = $operatorName !== null && trim($operatorName) !== '' ? trim($operatorName) : null;

            foreach ($results as $result) {
                if ($toTake->isZero()) {
                    break;
                }
                $rem = $remainingByResult[$result->id] ?? BigDecimal::zero();
                if ($rem->isLessThanOrEqualTo(0)) {
                    continue;
                }

                $take = $toTake->isLessThan($rem) ? $toTake : $rem;

                $receipt = ProductionWipReceipt::create([
                    'production_result_id' => $result->id,
                    'part_stock_id' => $result->output_part_stock_id,
                    'work_order_id' => $result->work_order_id,
                    'part_id' => $result->parent_part_id,
                    'source_machine_id' => $result->machine_id,
                    'target_machine_id' => $targetMachine->id,
                    'tag' => $result->outputPartStock?->tag,
                    'qty' => (string) $take,
                    'qty_consumed' => '0',
                    'uom' => $result->uom ?: 'PCS',
                    'is_rollover' => false,
                    'received_by' => $userId,
                    'operator_name' => $cleanOperator,
                    'received_at' => $now,
                    'notes' => $notes,
                ]);
                $created[] = $receipt;

                $newRemaining = $rem->minus($take);
                if ($newRemaining->isLessThanOrEqualTo(0)) {
                    $result->update(['label_status' => ProductionResult::LABEL_DELIVERED]);
                }

                $toTake = $toTake->minus($take);
            }

            return $created;
        });
    }

    /**
     * Daftar riwayat penerimaan WIP untuk mesin tujuan.
     *
     * @return list<ProductionWipReceipt>
     */
    public function receiptsByMachine(int $machineId, ?string $date = null): array
    {
        return ProductionWipReceipt::query()
            ->where('target_machine_id', $machineId)
            ->when($date !== null && $date !== '', fn ($q) => $q->whereDate('received_at', $date))
            ->with([
                'part:id,part_number,part_name,model,size',
                'workOrder:id,wo_no',
                'sourceMachine:id,machine_code,machine_name',
                'targetMachine:id,machine_code,machine_name',
                'receiver:id,name',
            ])
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get()
            ->all();
    }

    /**
     * @param  Collection<int, ProductionResult>  $results
     */
    private function validateResultsForMachine(Collection $results, Machine $targetMachine): void
    {
        $anchor = $results->first();
        if ($anchor === null) {
            return;
        }

        if ($anchor->workOrder?->status !== 'in_progress') {
            throw ValidationException::withMessages([
                'qr_payload' => __('Work Order untuk WIP ini tidak sedang in_progress.'),
            ]);
        }

        foreach ($results as $result) {
            if ((int) $result->work_order_id !== (int) $anchor->work_order_id
                || (int) $result->parent_part_id !== (int) $anchor->parent_part_id) {
                throw ValidationException::withMessages([
                    'qr_payload' => __('Label WIP berisi data WO/Part yang tidak konsisten.'),
                ]);
            }
            if ($result->is_rollover) {
                throw ValidationException::withMessages([
                    'qr_payload' => __('WIP ini sudah di-roll over langsung ke proses selanjutnya dan tidak perlu scan terima.'),
                ]);
            }
            if ($result->label_status === ProductionResult::LABEL_PENDING) {
                throw ValidationException::withMessages([
                    'qr_payload' => __('Label WIP ini belum dicetak. Cetak label WIP terlebih dahulu di web.'),
                ]);
            }
        }

        $downstream = WorkOrderItem::query()
            ->where('work_order_id', $anchor->work_order_id)
            ->where('child_part_id', $anchor->parent_part_id)
            ->with(['machine:id,machine_code,machine_name', 'process:id,process_name'])
            ->get();

        if ($downstream->isEmpty()) {
            throw ValidationException::withMessages([
                'qr_payload' => __('Part ini tidak memiliki proses lanjutan pada WO :wo.', [
                    'wo' => $anchor->workOrder?->wo_no ?? '-',
                ]),
            ]);
        }

        $plannedByOrigin = [];
        $plannedByWip = [];
        $plannedItems = ProductionPlanItem::query()
            ->where('machine_id', $targetMachine->id)
            ->where('target_d', '>', 0)
            ->where('work_order_id', $anchor->work_order_id)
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

        if (! $this->matchesTargetMachine($targetMachine, $downstream, $plannedByOrigin, $plannedByWip)) {
            $expected = $downstream
                ->map(fn (WorkOrderItem $item): string => trim(($item->process?->process_name ?? '').' '.($item->machine?->machine_name ?? '')))
                ->filter()
                ->unique()
                ->implode(', ');

            throw ValidationException::withMessages([
                'machine_id' => __('WIP ini ditujukan untuk proses :expected, bukan mesin :machine.', [
                    'expected' => $expected !== '' ? $expected : '-',
                    'machine' => $targetMachine->machine_name,
                ]),
            ]);
        }
    }

    /**
     * @param  Collection<int, WorkOrderItem>  $downstream
     * @param  array<string, bool>  $plannedByOrigin
     * @param  array<string, bool>  $plannedByWip
     */
    private function matchesTargetMachine(
        Machine $machine,
        Collection $downstream,
        array $plannedByOrigin,
        array $plannedByWip,
    ): bool {
        if ($downstream->isEmpty()) {
            return false;
        }

        foreach ($downstream as $item) {
            if ($item->machine_id === null || (int) $item->machine_id === (int) $machine->id) {
                return true;
            }
            $wId = (int) $item->work_order_id;
            if (isset($plannedByOrigin[$wId.'|'.((int) $item->machine_id)])) {
                return true;
            }
            if ($item->parent_part_id !== null && isset($plannedByWip[$wId.'|'.((int) $item->parent_part_id)])) {
                return true;
            }
        }

        return false;
    }
}
