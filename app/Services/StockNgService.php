<?php

namespace App\Services;

use App\Models\PartStock;
use App\Models\StockNgUsage;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockNgService
{
    /**
     * @param  array{
     *     part_stock_id?: int|null,
     *     tag?: string|null,
     *     usage_type: string,
     *     work_order_id?: int|null,
     *     qty: float|int|string,
     *     reason: string,
     *     authorized_by?: int|null,
     *     idempotency_key?: string|null,
     * }  $payload
     */
    public function executeUsage(array $payload, int $executorId): StockNgUsage
    {
        $idempotencyKey = isset($payload['idempotency_key']) ? trim((string) $payload['idempotency_key']) : null;
        if ($idempotencyKey === '') {
            $idempotencyKey = null;
        }

        if ($idempotencyKey !== null) {
            $existing = StockNgUsage::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $usageType = (string) $payload['usage_type'];
        if (! in_array($usageType, StockNgUsage::TYPES, true)) {
            throw ValidationException::withMessages([
                'usage_type' => __('Jenis penggunaan Stock NG tidak valid.'),
            ]);
        }

        $reason = trim((string) ($payload['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('Alasan penggunaan khusus / disposisi wajib diisi.'),
            ]);
        }

        $qty = round((float) $payload['qty'], 4);
        if ($qty <= 0) {
            throw ValidationException::withMessages([
                'qty' => __('Jumlah harus lebih besar dari 0.'),
            ]);
        }

        return DB::transaction(function () use ($payload, $usageType, $reason, $qty, $executorId, $idempotencyKey): StockNgUsage {
            $stockQuery = PartStock::query()->ng()->where('qty', '>', 0)->lockForUpdate();

            if (! empty($payload['part_stock_id'])) {
                $stock = $stockQuery->find((int) $payload['part_stock_id']);
            } else {
                $rawTag = trim((string) ($payload['tag'] ?? ''));
                if ($rawTag !== '' && str_starts_with($rawTag, '{')) {
                    $decoded = json_decode($rawTag, true);
                    if (is_array($decoded) && isset($decoded['tag'])) {
                        $rawTag = trim((string) $decoded['tag']);
                    }
                }
                $stock = $rawTag !== ''
                    ? $stockQuery->whereRaw("LOWER(COALESCE(tag, '')) = ?", [mb_strtolower($rawTag)])->first()
                    : null;
            }

            if ($stock === null) {
                throw ValidationException::withMessages([
                    'tag' => __('Tag Stock NG tidak ditemukan atau saldo sudah habis.'),
                ]);
            }

            $available = (float) $stock->qty;
            if ($qty > $available + 1e-6) {
                throw ValidationException::withMessages([
                    'qty' => __('Jumlah (:qty) melebihi saldo Stock NG tersedia (:avail).', [
                        'qty' => $qty,
                        'avail' => $available,
                    ]),
                ]);
            }

            $remaining = BigDecimal::of($stock->getRawOriginal('qty'))->minus((string) $qty);
            if ($remaining->isLessThanOrEqualTo(0)) {
                PartStock::query()->whereKey($stock->id)->update(['qty' => 0]);
                $stock->delete();
            } else {
                PartStock::query()->whereKey($stock->id)->update(['qty' => (string) $remaining]);
            }

            return StockNgUsage::create([
                'usage_no' => StockNgUsage::generateUsageNo(),
                'part_stock_id' => $stock->id,
                'part_id' => $stock->part_id,
                'tag' => (string) $stock->tag,
                'usage_type' => $usageType,
                'work_order_id' => ! empty($payload['work_order_id']) ? (int) $payload['work_order_id'] : null,
                'qty' => $qty,
                'uom' => (string) $stock->qty_unit,
                'reason' => $reason,
                'authorized_by' => ! empty($payload['authorized_by']) ? (int) $payload['authorized_by'] : $executorId,
                'executed_by' => $executorId,
                'executed_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);
        });
    }
}
