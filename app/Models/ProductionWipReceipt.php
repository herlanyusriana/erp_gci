<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class ProductionWipReceipt extends Model
{
    protected $fillable = [
        'production_result_id',
        'part_stock_id',
        'work_order_id',
        'part_id',
        'source_machine_id',
        'target_machine_id',
        'tag',
        'qty',
        'qty_consumed',
        'uom',
        'is_rollover',
        'received_by',
        'operator_name',
        'received_at',
        'notes',
    ];

    protected $casts = [
        'received_at' => 'datetime',
        'qty' => 'float',
        'qty_consumed' => 'float',
        'is_rollover' => 'boolean',
    ];

    public function assertValidBalance(): void
    {
        try {
            $qty = BigDecimal::of($this->getRawOriginal('qty') ?? -1);
            $consumed = BigDecimal::of($this->getRawOriginal('qty_consumed') ?? -1);
            $valid = ! $qty->isNegative()
                && ! $consumed->isNegative()
                && $consumed->isLessThanOrEqualTo($qty);
        } catch (MathException) {
            $valid = false;
        }

        if (! $valid) {
            throw ValidationException::withMessages([
                'qty_good' => __('Saldo penerimaan WIP tidak valid. Rekonsiliasi diperlukan.'),
            ]);
        }
    }

    public function productionResult(): BelongsTo
    {
        return $this->belongsTo(ProductionResult::class);
    }

    public function partStock(): BelongsTo
    {
        return $this->belongsTo(PartStock::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(Part::class);
    }

    public function sourceMachine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'source_machine_id');
    }

    public function targetMachine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'target_machine_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
