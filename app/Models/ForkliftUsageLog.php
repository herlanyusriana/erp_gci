<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class ForkliftUsageLog extends Model
{
    use SoftDeletes;

    public const ACTIVITY_INCOMING_UNLOADING = 'incoming_unloading';

    public const ACTIVITY_PRODUCTION_SUPPLY = 'production_supply';

    public const ACTIVITY_DELIVERY_LOADING = 'delivery_loading';

    public const ACTIVITY_WAREHOUSE_TRANSFER = 'warehouse_transfer';

    public const ACTIVITY_OTHER = 'other';

    /** @var list<string> */
    public const ACTIVITY_TYPES = [
        self::ACTIVITY_INCOMING_UNLOADING,
        self::ACTIVITY_PRODUCTION_SUPPLY,
        self::ACTIVITY_DELIVERY_LOADING,
        self::ACTIVITY_WAREHOUSE_TRANSFER,
        self::ACTIVITY_OTHER,
    ];

    /** @var list<string> */
    public const FUEL_LEVELS = ['E', '1/4', '1/2', '3/4', 'F'];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FORCE_CLOSED = 'force_closed';

    public const STATUS_ABORTED_BREAKDOWN = 'aborted_breakdown';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_COMPLETED,
        self::STATUS_FORCE_CLOSED,
        self::STATUS_ABORTED_BREAKDOWN,
    ];

    protected $fillable = [
        'usage_no',
        'forklift_id',
        'operator_id',
        'inspection_id',
        'work_date',
        'shift',
        'shift_end_at',
        'activity_type',
        'status',
        'checked_in_at',
        'checked_out_at',
        'duration_minutes',
        'hour_meter_start',
        'hour_meter_end',
        'hm_delta',
        'hm_unverified',
        'battery_pct_start',
        'battery_pct_end',
        'fuel_level_start',
        'fuel_level_end',
        'start_photo_path',
        'end_photo_path',
        'start_notes',
        'end_notes',
        'closed_by',
        'close_reason',
        'checkin_idempotency_key',
        'checkout_idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date:Y-m-d',
            'shift_end_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'duration_minutes' => 'integer',
            'hour_meter_start' => 'float',
            'hour_meter_end' => 'float',
            'hm_delta' => 'float',
            'hm_unverified' => 'boolean',
            'battery_pct_start' => 'integer',
            'battery_pct_end' => 'integer',
        ];
    }

    public static function generateUsageNo(): string
    {
        $prefix = 'FU-'.now()->format('ym').'-';
        // Include soft-deleted logs because usage_no holds a global UNIQUE constraint.
        $last = static::withTrashed()
            ->where('usage_no', 'like', $prefix.'%')
            ->orderByDesc('usage_no')
            ->value('usage_no');
        $seq = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    public function isOverdue(?Carbon $now = null): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->shift_end_at !== null
            && ($now ?? now())->greaterThan($this->shift_end_at);
    }

    public function forklift(): BelongsTo
    {
        return $this->belongsTo(Forklift::class);
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(ForkliftOperator::class, 'operator_id');
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(ForkliftInspection::class, 'inspection_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function maintenanceLogs(): HasMany
    {
        return $this->hasMany(ForkliftMaintenanceLog::class, 'usage_log_id');
    }
}
