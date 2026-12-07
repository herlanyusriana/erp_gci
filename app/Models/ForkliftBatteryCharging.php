<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ForkliftBatteryCharging extends Model
{
    use SoftDeletes;

    /** @var list<string> */
    public const SHIFTS = ['1', '2', '3'];

    /** @var list<string> */
    public const AREAS = [
        'Charging Bay A',
        'Charging Bay B',
        'Warehouse East',
        'Production Charger Area',
    ];

    public const FINAL_STATUS_FULL = 'full';

    public const FINAL_STATUS_CUKUP = 'cukup';

    /** @var list<string> */
    public const FINAL_STATUSES = [
        self::FINAL_STATUS_FULL,
        self::FINAL_STATUS_CUKUP,
    ];

    public const CHECK_OK = 'ok';

    public const CHECK_NG = 'ng';

    /** @var list<string> */
    public const SOCKET_STATUSES = [
        self::CHECK_OK,
        self::CHECK_NG,
    ];

    public const WATER_OK = 'ok';

    public const WATER_TAMBAH = 'tambah';

    /** @var list<string> */
    public const WATER_STATUSES = [
        self::WATER_OK,
        self::WATER_TAMBAH,
    ];

    /** @var list<string> */
    public const CLEANLINESS_STATUSES = [
        self::CHECK_OK,
        self::CHECK_NG,
    ];

    public const STATUS_CHARGING = 'charging';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FORCE_FINISHED = 'force_finished';

    public const STATUS_BLOCKED_SOCKET_NG = 'blocked_socket_ng';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_CHARGING,
        self::STATUS_COMPLETED,
        self::STATUS_FORCE_FINISHED,
        self::STATUS_BLOCKED_SOCKET_NG,
    ];

    protected $fillable = [
        'charging_no',
        'forklift_id',
        'started_by_operator_id',
        'started_by_user_id',
        'finished_by_operator_id',
        'finished_by_user_id',
        'work_date',
        'shift',
        'charging_area',
        'started_at',
        'ended_at',
        'duration_minutes',
        'initial_battery_pct',
        'final_battery_pct',
        'final_status',
        'socket_cable_status',
        'battery_water_status',
        'area_cleanliness_status',
        'status',
        'has_she_warning',
        'socket_photo_path',
        'notes',
        'end_notes',
        'close_reason',
        'maintenance_log_id',
        'start_idempotency_key',
        'finish_idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date:Y-m-d',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_minutes' => 'integer',
            'initial_battery_pct' => 'integer',
            'final_battery_pct' => 'integer',
            'has_she_warning' => 'boolean',
        ];
    }

    public static function generateChargingNo(): string
    {
        $prefix = 'FC-'.now()->format('ym').'-';
        $last = static::withTrashed()
            ->where('charging_no', 'like', $prefix.'%')
            ->orderByDesc('charging_no')
            ->value('charging_no');
        $seq = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_CHARGING;
    }

    public function forklift(): BelongsTo
    {
        return $this->belongsTo(Forklift::class);
    }

    public function startedByOperator(): BelongsTo
    {
        return $this->belongsTo(ForkliftOperator::class, 'started_by_operator_id');
    }

    public function startedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    public function finishedByOperator(): BelongsTo
    {
        return $this->belongsTo(ForkliftOperator::class, 'finished_by_operator_id');
    }

    public function finishedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finished_by_user_id');
    }

    public function maintenanceLog(): BelongsTo
    {
        return $this->belongsTo(ForkliftMaintenanceLog::class, 'maintenance_log_id');
    }
}
