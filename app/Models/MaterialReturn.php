<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class MaterialReturn extends Model
{
    use SoftDeletes;

    public const TYPE_FULL = 'full';

    public const TYPE_PARTIAL = 'partial';

    public const CONDITION_OK = 'ok';

    public const CONDITION_NG = 'ng';

    public const STATUS_PENDING_IQC = 'pending_iqc';

    public const STATUS_PENDING_WAREHOUSE = 'pending_warehouse';

    public const STATUS_RECEIVED_OK = 'received_ok';

    public const STATUS_RECEIVED_NG = 'received_ng';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING_IQC,
        self::STATUS_PENDING_WAREHOUSE,
        self::STATUS_RECEIVED_OK,
        self::STATUS_RECEIVED_NG,
        self::STATUS_CANCELLED,
    ];

    public const NG_REASONS = [
        'rust' => 'Karat / Oksidasi',
        'dent_scratch' => 'Penyok / Gores',
        'dimension' => 'Dimensi Tidak Sesuai',
        'wrong_material' => 'Salah Material',
        'supplier_defect' => 'Cacat Supplier',
        'process_damage' => 'Rusak Saat Proses',
        'other' => 'Lainnya',
    ];

    protected $fillable = [
        'return_no',
        'work_order_id',
        'work_order_item_id',
        'material_issue_id',
        'material_issue_item_id',
        'production_material_receipt_id',
        'part_id',
        'source_part_stock_id',
        'source_tag',
        'return_type',
        'condition',
        'final_condition',
        'qty',
        'received_qty',
        'uom',
        'status',
        'ng_reason',
        'notes',
        'photo_paths',
        'replacement_requested',
        'replacement_fulfilled_qty',
        'requested_by',
        'requested_at',
        'iqc_verified_by',
        'iqc_verified_at',
        'iqc_notes',
        'received_by',
        'received_at',
        'destination_location_code',
        'result_part_stock_id',
        'result_tag',
        'idempotency_key',
    ];

    protected $casts = [
        'qty' => 'float',
        'received_qty' => 'float',
        'replacement_requested' => 'boolean',
        'replacement_fulfilled_qty' => 'float',
        'photo_paths' => 'array',
        'requested_at' => 'datetime',
        'iqc_verified_at' => 'datetime',
        'received_at' => 'datetime',
    ];

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function workOrderItem(): BelongsTo
    {
        return $this->belongsTo(WorkOrderItem::class);
    }

    public function materialIssue(): BelongsTo
    {
        return $this->belongsTo(MaterialIssue::class);
    }

    public function materialIssueItem(): BelongsTo
    {
        return $this->belongsTo(MaterialIssueItem::class);
    }

    public function productionReceipt(): BelongsTo
    {
        return $this->belongsTo(ProductionMaterialReceipt::class, 'production_material_receipt_id');
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(Part::class);
    }

    public function sourceStock(): BelongsTo
    {
        return $this->belongsTo(PartStock::class, 'source_part_stock_id');
    }

    public function resultStock(): BelongsTo
    {
        return $this->belongsTo(PartStock::class, 'result_part_stock_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function iqcVerifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'iqc_verified_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function remainingReplacementQty(): float
    {
        if (! $this->replacement_requested || $this->status === self::STATUS_CANCELLED) {
            return 0.0;
        }

        return max(0.0, round((float) $this->qty - (float) $this->replacement_fulfilled_qty, 4));
    }

    public static function generateReturnNo(): string
    {
        $prefix = 'MR-'.now()->format('ym').'-';
        $last = static::withTrashed()
            ->where('return_no', 'like', $prefix.'%')
            ->orderByDesc('return_no')
            ->value('return_no');
        $seq = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
