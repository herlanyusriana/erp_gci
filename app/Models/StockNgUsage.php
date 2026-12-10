<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockNgUsage extends Model
{
    use SoftDeletes;

    public const TYPE_SPECIAL_USING = 'special_using';

    public const TYPE_SCRAP = 'scrap';

    public const TYPE_RETURN_SUPPLIER = 'return_supplier';

    public const TYPES = [
        self::TYPE_SPECIAL_USING,
        self::TYPE_SCRAP,
        self::TYPE_RETURN_SUPPLIER,
    ];

    protected $fillable = [
        'usage_no',
        'part_stock_id',
        'part_id',
        'tag',
        'usage_type',
        'work_order_id',
        'qty',
        'uom',
        'reason',
        'authorized_by',
        'executed_by',
        'executed_at',
        'idempotency_key',
    ];

    protected $casts = [
        'qty' => 'float',
        'executed_at' => 'datetime',
    ];

    public function partStock(): BelongsTo
    {
        return $this->belongsTo(PartStock::class);
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(Part::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    public static function generateUsageNo(): string
    {
        $prefix = 'SNG-'.now()->format('ym').'-';
        $last = static::withTrashed()
            ->where('usage_no', 'like', $prefix.'%')
            ->orderByDesc('usage_no')
            ->value('usage_no');
        $seq = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
