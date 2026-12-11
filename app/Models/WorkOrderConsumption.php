<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkOrderConsumption extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'work_order_id', 'work_order_item_id', 'part_stock_id', 'part_id',
        'qty', 'uom',
        'invoice_no', 'supplier_name', 'source_tag',
        'production_result_id', 'production_material_receipt_id', 'production_wip_receipt_id', 'reversed_by',
    ];

    protected $casts = [
        'qty' => 'float',
    ];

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

    public function productionResult(): BelongsTo
    {
        return $this->belongsTo(ProductionResult::class);
    }

    public function partStock(): BelongsTo
    {
        return $this->belongsTo(PartStock::class);
    }

    public function productionMaterialReceipt(): BelongsTo
    {
        return $this->belongsTo(ProductionMaterialReceipt::class);
    }

    public function productionWipReceipt(): BelongsTo
    {
        return $this->belongsTo(ProductionWipReceipt::class);
    }
}
