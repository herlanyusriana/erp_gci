<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Machine;
use App\Services\ProductionReceiptService;
use App\Services\ProductionWipReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * API untuk penerimaan material & WIP oleh production di APK Material Tracker.
 *
 * Endpoint:
 * - POST /api/receipts/confirm     — catat penerimaan tag RM + mesin
 * - GET  /api/receipts/wip-pending — daftar WIP proses sebelumnya untuk mesin ini
 * - POST /api/receipts/wip-resolve — resolve QR label WIP untuk konfirmasi qty
 * - POST /api/receipts/wip-confirm — catat penerimaan WIP di mesin tujuan
 * - GET  /api/receipts             — daftar penerimaan (RM + WIP) per mesin
 */
class ProductionReceiptController extends Controller
{
    public function __construct(
        private ProductionReceiptService $receiptService,
        private ProductionWipReceiptService $wipReceiptService,
    ) {}

    public function confirm(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasPermission('stock.issue') ?? false,
            403,
            __('Tidak berwenang mengakses data stok.'),
        );

        $data = $request->validate([
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
            'operator_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'tag' => ['nullable', 'string', 'max:255'],
            'material_issue_item_id' => ['nullable', 'integer', 'exists:material_issue_items,id'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.material_issue_item_id' => ['nullable', 'integer', 'exists:material_issue_items,id'],
            'items.*.tag' => ['nullable', 'string', 'max:255'],
        ]);

        if (empty($data['items']) && empty($data['material_issue_item_id']) && empty($data['tag'])) {
            throw ValidationException::withMessages([
                'items' => __('Pilih minimal satu tag material untuk diterima.'),
            ]);
        }

        try {
            if (! empty($data['items'])) {
                $receipts = $this->receiptService->confirmBatch(
                    items: $data['items'],
                    machineId: (int) $data['machine_id'],
                    userId: (int) $request->user()->id,
                    notes: $data['notes'] ?? null,
                    operatorName: $data['operator_name'] ?? null,
                );

                $first = $receipts[0];
                $first->loadMissing(['part:id,part_number,part_name,model,size']);

                return response()->json([
                    'ok' => true,
                    'message' => __(':count material diterima di mesin.', ['count' => count($receipts)]),
                    'data' => [
                        'id' => $first->id,
                        'count' => count($receipts),
                        'machine_id' => (int) $data['machine_id'],
                        'location_code' => $first->location_code,
                        'tag' => implode(', ', array_map(fn ($r) => $r->tag, $receipts)),
                        'part_id' => $first->part_id,
                        'part' => $first->part ? [
                            'part_number' => $first->part->part_number,
                            'part_name' => $first->part->part_name,
                            'model' => $first->part->model,
                            'size' => $first->part->size,
                        ] : null,
                        'receipts' => array_map(fn ($r) => [
                            'id' => $r->id,
                            'material_issue_item_id' => $r->material_issue_item_id,
                            'location_code' => $r->location_code,
                            'tag' => $r->tag,
                            'part_id' => $r->part_id,
                        ], $receipts),
                    ],
                ]);
            }

            $receipt = $this->receiptService->confirm(
                tag: $data['tag'] ?? null,
                machineId: (int) $data['machine_id'],
                userId: (int) $request->user()->id,
                notes: $data['notes'] ?? null,
                materialIssueItemId: isset($data['material_issue_item_id']) ? (int) $data['material_issue_item_id'] : null,
                operatorName: $data['operator_name'] ?? null,
            );

            $receipt->loadMissing(['part:id,part_number,part_name,model,size', 'receiver:id,name']);

            return response()->json([
                'ok' => true,
                'message' => __('Material diterima di mesin.'),
                'data' => [
                    'id' => $receipt->id,
                    'material_issue_item_id' => $receipt->material_issue_item_id,
                    'tag' => $receipt->tag,
                    'part_id' => $receipt->part_id,
                    'part' => $receipt->part ? [
                        'part_number' => $receipt->part->part_number,
                        'part_name' => $receipt->part->part_name,
                        'model' => $receipt->part->model,
                        'size' => $receipt->part->size,
                    ] : null,
                    'machine_id' => $receipt->machine_id,
                    'location_code' => $receipt->location_code,
                    'received_by' => $receipt->received_by,
                    'operator_name' => $receipt->operator_name,
                    'received_at' => $receipt->received_at?->toIso8601String(),
                    'notes' => $receipt->notes,
                ],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function resolve(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('stock.issue') ?? false, 403, __('Tidak berwenang mengakses data stok.'));
        $data = $request->validate([
            'tag' => ['required', 'string', 'max:255'],
            'part_id' => ['nullable', 'integer', 'exists:parts,id'],
        ]);

        return response()->json(['ok' => true, 'data' => $this->receiptService->resolve(
            $data['tag'], isset($data['part_id']) ? (int) $data['part_id'] : null,
        )]);
    }

    public function pending(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasPermission('stock.issue') ?? false,
            403,
            __('Tidak berwenang mengakses data stok.'),
        );

        $data = $request->validate([
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
        ]);

        $machine = Machine::query()->findOrFail((int) $data['machine_id']);

        return response()->json([
            'ok' => true,
            'data' => $this->receiptService->pendingForMachine($machine),
        ]);
    }

    public function wipPending(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasPermission('stock.issue') ?? false,
            403,
            __('Tidak berwenang mengakses data stok.'),
        );

        $data = $request->validate([
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
        ]);

        $machine = Machine::query()->findOrFail((int) $data['machine_id']);

        return response()->json([
            'ok' => true,
            'data' => $this->wipReceiptService->pendingForMachine($machine),
        ]);
    }

    public function wipResolve(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasPermission('stock.issue') ?? false,
            403,
            __('Tidak berwenang mengakses data stok.'),
        );

        $data = $request->validate([
            'qr_payload' => ['required', 'string', 'max:2000'],
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
        ]);

        $machine = Machine::query()->findOrFail((int) $data['machine_id']);

        try {
            return response()->json([
                'ok' => true,
                'data' => $this->wipReceiptService->resolveQr($data['qr_payload'], $machine),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function wipConfirm(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasPermission('stock.issue') ?? false,
            403,
            __('Tidak berwenang mengakses data stok.'),
        );

        $data = $request->validate([
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
            'result_ids' => ['required', 'array', 'min:1'],
            'result_ids.*' => ['required', 'integer', 'exists:production_results,id'],
            'qty' => ['required', 'numeric', 'gt:0'],
            'operator_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $receipts = $this->wipReceiptService->confirm(
                resultIds: array_map('intval', $data['result_ids']),
                targetMachineId: (int) $data['machine_id'],
                qty: (float) $data['qty'],
                userId: (int) $request->user()->id,
                operatorName: $data['operator_name'] ?? null,
                notes: $data['notes'] ?? null,
            );

            $first = $receipts[0];
            $first->loadMissing(['part:id,part_number,part_name,model,size', 'workOrder:id,wo_no']);

            return response()->json([
                'ok' => true,
                'message' => __('WIP berhasil diterima di mesin.'),
                'data' => [
                    'id' => $first->id,
                    'count' => count($receipts),
                    'machine_id' => (int) $data['machine_id'],
                    'work_order_id' => (int) $first->work_order_id,
                    'wo_no' => $first->workOrder?->wo_no,
                    'part_id' => (int) $first->part_id,
                    'part' => $first->part ? [
                        'part_number' => $first->part->part_number,
                        'part_name' => $first->part->part_name,
                        'model' => $first->part->model,
                        'size' => $first->part->size,
                    ] : null,
                    'qty' => (float) $data['qty'],
                    'uom' => $first->uom,
                ],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasPermission('stock.issue') ?? false,
            403,
            __('Tidak berwenang mengakses data stok.'),
        );

        $data = $request->validate([
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
            'date' => ['nullable', 'date'],
        ]);

        $materialReceipts = $this->receiptService->receiptsByMachine(
            machineId: (int) $data['machine_id'],
            date: $data['date'] ?? null,
        );

        $wipReceipts = $this->wipReceiptService->receiptsByMachine(
            machineId: (int) $data['machine_id'],
            date: $data['date'] ?? null,
        );

        $rows = array_merge(
            array_map(fn ($receipt) => [
                'id' => $receipt->id,
                'receipt_type' => 'material',
                'is_rollover' => false,
                'tag' => $receipt->tag,
                'part_id' => $receipt->part_id,
                'part' => $receipt->part ? [
                    'part_number' => $receipt->part->part_number,
                    'part_name' => $receipt->part->part_name,
                    'model' => $receipt->part->model,
                    'size' => $receipt->part->size,
                ] : null,
                'qty' => (float) $receipt->qty,
                'qty_consumed' => (float) ($receipt->qty_consumed ?? 0),
                'remaining_qty' => round(max(0.0, (float) $receipt->qty - (float) ($receipt->qty_consumed ?? 0)), 4),
                'uom' => $receipt->uom,
                'wo_no' => $receipt->workOrder?->wo_no,
                'issue_no' => $receipt->materialIssueItem?->materialIssue?->issue_no,
                'invoice' => $receipt->invoice ?: $receipt->materialIssueItem?->invoice,
                'supplier' => $receipt->supplier ?: $receipt->materialIssueItem?->supplier,
                'source_machine_name' => null,
                'machine_id' => $receipt->machine_id,
                'machine' => $receipt->machine ? [
                    'id' => (int) $receipt->machine->id,
                    'machine_code' => $receipt->machine->machine_code,
                    'machine_name' => $receipt->machine->machine_name,
                ] : null,
                'location_code' => $receipt->location_code,
                'received_by' => $receipt->received_by,
                'operator_name' => $receipt->operator_name,
                'receiver_name' => $receipt->operator_name ?: $receipt->receiver?->name,
                'received_at' => $receipt->received_at?->toIso8601String(),
                'notes' => $receipt->notes,
            ], $materialReceipts),
            array_map(fn ($wip) => [
                'id' => $wip->id,
                'receipt_type' => 'wip',
                'is_rollover' => (bool) $wip->is_rollover,
                'tag' => $wip->tag,
                'part_id' => $wip->part_id,
                'part' => $wip->part ? [
                    'part_number' => $wip->part->part_number,
                    'part_name' => $wip->part->part_name,
                    'model' => $wip->part->model,
                    'size' => $wip->part->size,
                ] : null,
                'qty' => (float) $wip->qty,
                'qty_consumed' => (float) ($wip->qty_consumed ?? 0),
                'remaining_qty' => round(max(0.0, (float) $wip->qty - (float) ($wip->qty_consumed ?? 0)), 4),
                'uom' => $wip->uom,
                'wo_no' => $wip->workOrder?->wo_no,
                'issue_no' => null,
                'invoice' => null,
                'supplier' => null,
                'source_machine_name' => $wip->sourceMachine?->machine_name,
                'machine_id' => $wip->target_machine_id,
                'machine' => $wip->targetMachine ? [
                    'id' => (int) $wip->targetMachine->id,
                    'machine_code' => $wip->targetMachine->machine_code,
                    'machine_name' => $wip->targetMachine->machine_name,
                ] : null,
                'location_code' => $wip->targetMachine?->machine_code,
                'received_by' => $wip->received_by,
                'operator_name' => $wip->operator_name,
                'receiver_name' => $wip->operator_name ?: $wip->receiver?->name,
                'received_at' => $wip->received_at?->toIso8601String(),
                'notes' => $wip->notes,
            ], $wipReceipts),
        );

        usort($rows, fn (array $a, array $b): int => strcmp((string) ($b['received_at'] ?? ''), (string) ($a['received_at'] ?? '')));

        return response()->json([
            'ok' => true,
            'data' => $rows,
        ]);
    }
}
