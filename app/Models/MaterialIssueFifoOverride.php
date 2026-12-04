<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialIssueFifoOverride extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    protected $fillable = [
        'work_order_id',
        'work_order_item_id',
        'part_id',
        'part_stock_id',
        'requested_tag',
        'requested_invoice',
        'requested_invoice_key',
        'suggested_invoice',
        'status',
        'reason',
        'requested_by',
        'requested_operator_name',
        'requested_at',
        'decided_by',
        'decided_at',
        'decision_notes',
    ];

    protected $casts = [
        'requested_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    /**
     * Kunci normalisasi nomor invoice untuk pencocokan persetujuan FIFO.
     */
    public static function invoiceKey(?string $invoice): string
    {
        $trimmed = trim((string) ($invoice ?? ''));

        return $trimmed === '-' ? '' : mb_strtolower($trimmed);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function workOrderItem(): BelongsTo
    {
        return $this->belongsTo(WorkOrderItem::class);
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(Part::class);
    }

    public function partStock(): BelongsTo
    {
        return $this->belongsTo(PartStock::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
