<?php

namespace App\Services;

use App\Models\MaterialIssueItem;
use App\Models\MaterialReturn;
use App\Models\PartStock;
use App\Models\ProductionMaterialReceipt;
use App\Models\WorkOrderMaterialBooking;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaterialReturnService
{
    public const ELIGIBLE_WO_STATUSES = ['released', 'in_progress', 'complete'];

    public function extractTag(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed !== '' && str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded) && isset($decoded['tag']) && is_string($decoded['tag'])) {
                return trim($decoded['tag']);
            }
        }

        return $trimmed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function resolveTag(string $rawTag): array
    {
        $tag = $this->extractTag($rawTag);
        if ($tag === '') {
            return [];
        }

        $items = MaterialIssueItem::query()
            ->whereRaw("LOWER(COALESCE(tag, '')) = ?", [mb_strtolower($tag)])
            ->where('qty', '>', 0)
            ->whereHas('materialIssue', fn ($q) => $q
                ->where('status', 'posted')
                ->whereHas('workOrder', fn ($wo) => $wo->whereIn('status', self::ELIGIBLE_WO_STATUSES)))
            ->with([
                'materialIssue:id,issue_no,work_order_id,issue_date',
                'materialIssue.workOrder:id,wo_no,status,part_id',
                'materialIssue.workOrder.part:id,part_number,part_name,model',
                'part:id,part_number,part_name,model',
            ])
            ->orderByDesc('id')
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        $issueItemIds = $items->pluck('id')->all();

        $returnedByItem = MaterialReturn::query()
            ->whereIn('material_issue_item_id', $issueItemIds)
            ->where('status', '!=', MaterialReturn::STATUS_CANCELLED)
            ->groupBy('material_issue_item_id')
            ->selectRaw('material_issue_item_id, SUM(qty) AS total')
            ->pluck('total', 'material_issue_item_id');

        $receiptByItem = ProductionMaterialReceipt::query()
            ->whereIn('material_issue_item_id', $issueItemIds)
            ->get(['id', 'material_issue_item_id', 'machine_id', 'received_at'])
            ->keyBy('material_issue_item_id');

        $result = [];
        foreach ($items as $item) {
            $alreadyReturned = (float) ($returnedByItem[$item->id] ?? 0);
            $maxReturnable = round(max(0.0, (float) $item->qty - $alreadyReturned), 4);
            if ($maxReturnable <= 1e-6) {
                continue;
            }

            $wo = $item->materialIssue->workOrder;
            $receipt = $receiptByItem->get($item->id);

            $result[] = [
                'material_issue_item_id' => $item->id,
                'material_issue_id' => $item->material_issue_id,
                'issue_no' => $item->materialIssue->issue_no,
                'work_order_id' => $wo->id,
                'wo_no' => $wo->wo_no,
                'wo_status' => $wo->status,
                'work_order_item_id' => $item->work_order_item_id,
                'production_material_receipt_id' => $receipt?->id,
                'received_at_production' => $receipt !== null,
                'tag' => $item->tag,
                'part_id' => $item->part_id,
                'part' => [
                    'part_number' => $item->part?->part_number,
                    'part_name' => $item->part?->part_name,
                    'model' => $item->part?->model,
                ],
                'issued_qty' => (float) $item->qty,
                'already_returned_qty' => $alreadyReturned,
                'max_returnable_qty' => $maxReturnable,
                'uom' => $item->uom,
                'invoice' => $item->invoice,
                'supplier' => $item->supplier,
                'can_request_replacement' => in_array($wo->status, ['released', 'in_progress'], true),
            ];
        }

        return $result;
    }

    /**
     * @param  array{
     *     material_issue_item_id: int,
     *     qty: float|int|string,
     *     condition: string,
     *     ng_reason?: string|null,
     *     notes?: string|null,
     *     photo_paths?: list<string>,
     *     replacement_requested?: bool,
     *     idempotency_key?: string|null,
     * }  $payload
     */
    public function createReturn(array $payload, int $userId): MaterialReturn
    {
        $idempotencyKey = isset($payload['idempotency_key']) ? trim((string) $payload['idempotency_key']) : null;
        if ($idempotencyKey === '') {
            $idempotencyKey = null;
        }

        if ($idempotencyKey !== null) {
            $existing = MaterialReturn::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($payload, $userId, $idempotencyKey): MaterialReturn {
            $issueItem = MaterialIssueItem::query()
                ->with(['materialIssue.workOrder'])
                ->lockForUpdate()
                ->findOrFail((int) $payload['material_issue_item_id']);

            $wo = $issueItem->materialIssue?->workOrder;
            if ($wo === null || ! in_array($wo->status, self::ELIGIBLE_WO_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'material_issue_item_id' => __('Work Order tidak memenuhi syarat untuk Return Material.'),
                ]);
            }

            if ($issueItem->materialIssue->status !== 'posted') {
                throw ValidationException::withMessages([
                    'material_issue_item_id' => __('Dokumen Material Issue tidak aktif.'),
                ]);
            }

            $qty = round((float) $payload['qty'], 4);
            if ($qty <= 0) {
                throw ValidationException::withMessages([
                    'qty' => __('Jumlah return harus lebih besar dari 0.'),
                ]);
            }

            $alreadyReturned = (float) MaterialReturn::query()
                ->where('material_issue_item_id', $issueItem->id)
                ->where('status', '!=', MaterialReturn::STATUS_CANCELLED)
                ->sum('qty');

            $maxReturnable = round(max(0.0, (float) $issueItem->qty - $alreadyReturned), 4);
            if ($qty > $maxReturnable + 1e-6) {
                throw ValidationException::withMessages([
                    'qty' => __('Jumlah return (:qty) melebihi sisa yang dapat dikembalikan (:max).', [
                        'qty' => $qty,
                        'max' => $maxReturnable,
                    ]),
                ]);
            }

            $condition = (string) $payload['condition'];
            if (! in_array($condition, [MaterialReturn::CONDITION_OK, MaterialReturn::CONDITION_NG], true)) {
                throw ValidationException::withMessages([
                    'condition' => __('Kondisi material harus OK atau NG.'),
                ]);
            }

            $photoPaths = array_values(array_filter($payload['photo_paths'] ?? [], fn ($p) => is_string($p) && $p !== ''));
            $ngReason = isset($payload['ng_reason']) ? trim((string) $payload['ng_reason']) : null;
            if ($condition === MaterialReturn::CONDITION_NG) {
                if ($ngReason === null || $ngReason === '') {
                    throw ValidationException::withMessages([
                        'ng_reason' => __('Alasan NG wajib diisi untuk material NG.'),
                    ]);
                }
                if ($photoPaths === []) {
                    throw ValidationException::withMessages([
                        'photos' => __('Minimal 1 foto bukti fisik wajib dilampirkan untuk material NG.'),
                    ]);
                }
            }

            $isFull = $alreadyReturned <= 1e-6 && abs($qty - (float) $issueItem->qty) <= 1e-6;
            $receipt = ProductionMaterialReceipt::query()
                ->where('material_issue_item_id', $issueItem->id)
                ->first();

            $replacementRequested = $condition === MaterialReturn::CONDITION_NG
                && (bool) ($payload['replacement_requested'] ?? true)
                && in_array($wo->status, ['released', 'in_progress'], true);

            return MaterialReturn::create([
                'return_no' => MaterialReturn::generateReturnNo(),
                'work_order_id' => $wo->id,
                'work_order_item_id' => $issueItem->work_order_item_id,
                'material_issue_id' => $issueItem->material_issue_id,
                'material_issue_item_id' => $issueItem->id,
                'production_material_receipt_id' => $receipt?->id,
                'part_id' => $issueItem->part_id,
                'source_part_stock_id' => $issueItem->part_stock_id,
                'source_tag' => (string) $issueItem->tag,
                'return_type' => $isFull ? MaterialReturn::TYPE_FULL : MaterialReturn::TYPE_PARTIAL,
                'condition' => $condition,
                'final_condition' => $condition === MaterialReturn::CONDITION_OK ? MaterialReturn::CONDITION_OK : null,
                'qty' => $qty,
                'uom' => (string) $issueItem->uom,
                'status' => $condition === MaterialReturn::CONDITION_NG
                    ? MaterialReturn::STATUS_PENDING_IQC
                    : MaterialReturn::STATUS_PENDING_WAREHOUSE,
                'ng_reason' => $condition === MaterialReturn::CONDITION_NG ? $ngReason : null,
                'notes' => isset($payload['notes']) ? trim((string) $payload['notes']) : null,
                'photo_paths' => $photoPaths !== [] ? $photoPaths : null,
                'replacement_requested' => $replacementRequested,
                'replacement_fulfilled_qty' => 0,
                'requested_by' => $userId,
                'requested_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);
        });
    }

    public function verifyIqc(
        MaterialReturn $return,
        string $decision,
        ?string $locationCode,
        ?string $iqcNotes,
        int $userId,
    ): MaterialReturn {
        if (! in_array($decision, ['release_ok', 'stock_ng'], true)) {
            throw ValidationException::withMessages([
                'decision' => __('Keputusan IQC harus release_ok atau stock_ng.'),
            ]);
        }

        return DB::transaction(function () use ($return, $decision, $locationCode, $iqcNotes, $userId): MaterialReturn {
            $locked = MaterialReturn::query()->lockForUpdate()->findOrFail($return->id);

            if ($locked->status !== MaterialReturn::STATUS_PENDING_IQC) {
                throw ValidationException::withMessages([
                    'status' => __('Return ini tidak sedang menunggu verifikasi IQC.'),
                ]);
            }

            if ($decision === 'release_ok') {
                $locked->update([
                    'final_condition' => MaterialReturn::CONDITION_OK,
                    'status' => MaterialReturn::STATUS_PENDING_WAREHOUSE,
                    'iqc_verified_by' => $userId,
                    'iqc_verified_at' => now(),
                    'iqc_notes' => $iqcNotes !== null ? trim($iqcNotes) : null,
                ]);

                return $locked->fresh();
            }

            $loc = trim((string) $locationCode);
            if ($loc === '') {
                throw ValidationException::withMessages([
                    'location_code' => __('Lokasi karantina Stock NG wajib diisi.'),
                ]);
            }

            $sourceStock = $locked->source_part_stock_id
                ? PartStock::withTrashed()->lockForUpdate()->find($locked->source_part_stock_id)
                : null;

            // Jika material belum diterima di produksi, lepaskan booking & potong stok OK asal
            // agar qty yang dipindahkan ke Stock NG tidak terhitung ganda.
            if ($locked->production_material_receipt_id === null) {
                $this->releaseBookingQty($locked, (float) $locked->qty);
                if ($sourceStock !== null && ! $sourceStock->trashed()) {
                    $remaining = BigDecimal::of($sourceStock->getRawOriginal('qty'))->minus((string) $locked->qty);
                    if ($remaining->isLessThanOrEqualTo(0)) {
                        PartStock::query()->whereKey($sourceStock->id)->update(['qty' => 0]);
                        $sourceStock->delete();
                    } else {
                        PartStock::query()->whereKey($sourceStock->id)->update(['qty' => (string) $remaining]);
                    }
                }
            }

            $ngTag = $this->nextDerivedTag($locked->source_tag, 'NG');
            $ngStock = PartStock::create([
                'part_id' => $locked->part_id,
                'tag' => $ngTag,
                'qty' => (float) $locked->qty,
                'received_at' => $sourceStock?->received_at ?? now(),
                'receive_id' => $sourceStock?->receive_id,
                'parent_part_stock_id' => $sourceStock?->id,
                'material_return_id' => $locked->id,
                'qty_unit' => $locked->uom,
                'stock_category' => PartStock::CATEGORY_NG,
                'location_code' => $loc,
                'price' => $sourceStock?->price,
                'remarks' => __('Stock NG dari Return :no (:reason)', [
                    'no' => $locked->return_no,
                    'reason' => $locked->ng_reason ?? '-',
                ]),
            ]);

            $locked->update([
                'final_condition' => MaterialReturn::CONDITION_NG,
                'status' => MaterialReturn::STATUS_RECEIVED_NG,
                'received_qty' => (float) $locked->qty,
                'iqc_verified_by' => $userId,
                'iqc_verified_at' => now(),
                'iqc_notes' => $iqcNotes !== null ? trim($iqcNotes) : null,
                'received_by' => $userId,
                'received_at' => now(),
                'destination_location_code' => $loc,
                'result_part_stock_id' => $ngStock->id,
                'result_tag' => $ngStock->tag,
            ]);

            return $locked->fresh();
        });
    }

    public function receiveWarehouse(
        MaterialReturn $return,
        float $receivedQty,
        string $locationCode,
        ?string $notes,
        int $userId,
    ): MaterialReturn {
        $loc = trim($locationCode);
        if ($loc === '') {
            throw ValidationException::withMessages([
                'location_code' => __('Lokasi rak tujuan wajib diisi.'),
            ]);
        }

        $receivedQty = round($receivedQty, 4);
        if ($receivedQty <= 0) {
            throw ValidationException::withMessages([
                'received_qty' => __('Jumlah yang diterima gudang harus lebih dari 0.'),
            ]);
        }

        return DB::transaction(function () use ($return, $receivedQty, $loc, $notes, $userId): MaterialReturn {
            $locked = MaterialReturn::query()->lockForUpdate()->findOrFail($return->id);

            if ($locked->status !== MaterialReturn::STATUS_PENDING_WAREHOUSE) {
                throw ValidationException::withMessages([
                    'status' => __('Return ini tidak sedang menunggu penerimaan Gudang.'),
                ]);
            }

            if ($receivedQty > (float) $locked->qty + 1e-6) {
                throw ValidationException::withMessages([
                    'received_qty' => __('Jumlah diterima tidak boleh melebihi jumlah pengajuan return (:qty).', [
                        'qty' => (float) $locked->qty,
                    ]),
                ]);
            }

            $sourceStock = $locked->source_part_stock_id
                ? PartStock::withTrashed()->lockForUpdate()->find($locked->source_part_stock_id)
                : null;

            $resultStock = null;

            if ($locked->production_material_receipt_id === null) {
                // Material belum pernah dipotong oleh Production Receipt — cukup lepas booking.
                $this->releaseBookingQty($locked, $receivedQty);
                if ($sourceStock !== null) {
                    if ($sourceStock->trashed()) {
                        $sourceStock->restore();
                    }
                    $sourceStock->update(['location_code' => $loc]);
                    $resultStock = $sourceStock;
                }
            } else {
                // Material sudah pernah dipotong saat Production Receipt.
                $isFullReturn = $locked->return_type === MaterialReturn::TYPE_FULL
                    && abs($receivedQty - (float) $locked->qty) <= 1e-6;

                if ($isFullReturn && $sourceStock !== null && $sourceStock->stock_category === PartStock::CATEGORY_OK) {
                    if ($sourceStock->trashed()) {
                        $sourceStock->restore();
                    }
                    $newQty = BigDecimal::of($sourceStock->getRawOriginal('qty') ?? '0')->plus((string) $receivedQty);
                    PartStock::query()->whereKey($sourceStock->id)->update([
                        'qty' => (string) $newQty,
                        'location_code' => $loc,
                        'material_return_id' => $locked->id,
                    ]);
                    $resultStock = $sourceStock->fresh();
                } else {
                    // Sisa parsial → terbitkan Tag & Label QR baru (-R1), warisi received_at & asal invoice/supplier (FIFO).
                    $newTag = $this->nextDerivedTag($locked->source_tag, 'R');
                    $resultStock = PartStock::create([
                        'part_id' => $locked->part_id,
                        'tag' => $newTag,
                        'qty' => $receivedQty,
                        'received_at' => $sourceStock?->received_at ?? now(),
                        'receive_id' => $sourceStock?->receive_id,
                        'parent_part_stock_id' => $sourceStock?->id,
                        'material_return_id' => $locked->id,
                        'qty_unit' => $locked->uom,
                        'stock_category' => PartStock::CATEGORY_OK,
                        'location_code' => $loc,
                        'price' => $sourceStock?->price,
                        'remarks' => __('Sisa return :no dari tag :tag', [
                            'no' => $locked->return_no,
                            'tag' => $locked->source_tag,
                        ]),
                    ]);
                }
            }

            $locked->update([
                'final_condition' => MaterialReturn::CONDITION_OK,
                'status' => MaterialReturn::STATUS_RECEIVED_OK,
                'received_qty' => $receivedQty,
                'received_by' => $userId,
                'received_at' => now(),
                'destination_location_code' => $loc,
                'result_part_stock_id' => $resultStock?->id,
                'result_tag' => $resultStock?->tag ?? $locked->source_tag,
                'notes' => $notes !== null && trim($notes) !== ''
                    ? trim(($locked->notes ? $locked->notes."\n" : '').'[Gudang] '.trim($notes))
                    : $locked->notes,
            ]);

            return $locked->fresh();
        });
    }

    private function releaseBookingQty(MaterialReturn $return, float $qty): void
    {
        $bookings = WorkOrderMaterialBooking::query()
            ->where('work_order_item_id', $return->work_order_item_id)
            ->where('part_stock_id', $return->source_part_stock_id)
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
            ->lockForUpdate()
            ->orderBy('id')
            ->get();

        $remaining = $qty;
        foreach ($bookings as $booking) {
            if ($remaining <= 1e-9) {
                break;
            }
            $bQty = (float) $booking->qty;
            if ($bQty <= $remaining + 1e-6) {
                $booking->update([
                    'status' => WorkOrderMaterialBooking::STATUS_RELEASED,
                    'released_at' => now(),
                ]);
                $remaining -= $bQty;
            } else {
                $booking->update([
                    'qty' => round($bQty - $remaining, 4),
                ]);
                $remaining = 0.0;
            }
        }
    }

    private function nextDerivedTag(string $sourceTag, string $suffixPrefix): string
    {
        $base = preg_replace('/-(R|NG)\d+$/i', '', trim($sourceTag)) ?: trim($sourceTag);
        $prefix = $base.'-'.$suffixPrefix;

        $existing = PartStock::withTrashed()
            ->where('tag', 'like', $prefix.'%')
            ->pluck('tag');

        $max = 0;
        foreach ($existing as $tag) {
            if (preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/i', (string) $tag, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $prefix.($max + 1);
    }
}
