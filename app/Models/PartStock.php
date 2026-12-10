<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PartStock extends Model
{
    use SoftDeletes;

    public const CATEGORY_OK = 'ok';

    public const CATEGORY_NG = 'ng';

    protected $fillable = [
        'part_id', 'tag', 'qty', 'received_at', 'receive_id', 'parent_part_stock_id',
        'material_return_id', 'qty_unit', 'stock_category', 'location_code', 'price', 'remarks',
    ];

    protected $casts = [
        'qty' => 'float',
        'price' => 'float',
        'received_at' => 'datetime',
    ];

    public function scopeUsable(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('stock_category'), self::CATEGORY_OK);
    }

    public function scopeNg(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('stock_category'), self::CATEGORY_NG);
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(Part::class);
    }

    public function receive(): BelongsTo
    {
        return $this->belongsTo(IncomingReceive::class, 'receive_id');
    }

    public function parentStock(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_part_stock_id');
    }

    public function materialReturn(): BelongsTo
    {
        return $this->belongsTo(MaterialReturn::class, 'material_return_id');
    }
}
