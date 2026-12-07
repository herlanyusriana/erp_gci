<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Forklift extends Model
{
    use SoftDeletes;

    public const POWER_ELECTRIC = 'electric';

    public const POWER_DIESEL = 'diesel';

    public const POWER_LPG = 'lpg';

    /** @var list<string> */
    public const POWER_TYPES = [
        self::POWER_ELECTRIC,
        self::POWER_DIESEL,
        self::POWER_LPG,
    ];

    public const OWNERSHIP_OWNED = 'owned';

    public const OWNERSHIP_RENTED = 'rented';

    /** @var list<string> */
    public const OWNERSHIPS = [
        self::OWNERSHIP_OWNED,
        self::OWNERSHIP_RENTED,
    ];

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_IN_USE = 'in_use';

    public const STATUS_CHARGING = 'charging';

    public const STATUS_MAINTENANCE = 'maintenance';

    public const STATUS_INACTIVE = 'inactive';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_AVAILABLE,
        self::STATUS_IN_USE,
        self::STATUS_CHARGING,
        self::STATUS_MAINTENANCE,
        self::STATUS_INACTIVE,
    ];

    protected $fillable = [
        'code',
        'name',
        'serial_number',
        'power_type',
        'capacity_ton',
        'ownership',
        'vendor_name',
        'rental_end_date',
        'current_hour_meter',
        'status',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'capacity_ton' => 'float',
            'rental_end_date' => 'date:Y-m-d',
            'current_hour_meter' => 'float',
        ];
    }

    public function usageLogs(): HasMany
    {
        return $this->hasMany(ForkliftUsageLog::class);
    }

    public function activeUsageLog(): HasOne
    {
        return $this->hasOne(ForkliftUsageLog::class)
            ->where('status', ForkliftUsageLog::STATUS_ACTIVE);
    }

    public function chargingLogs(): HasMany
    {
        return $this->hasMany(ForkliftBatteryCharging::class);
    }

    public function activeChargingLog(): HasOne
    {
        return $this->hasOne(ForkliftBatteryCharging::class)
            ->where('status', ForkliftBatteryCharging::STATUS_CHARGING);
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(ForkliftInspection::class);
    }

    public function maintenanceLogs(): HasMany
    {
        return $this->hasMany(ForkliftMaintenanceLog::class);
    }

    public function openMaintenanceLogs(): HasMany
    {
        return $this->hasMany(ForkliftMaintenanceLog::class)
            ->whereIn('status', [
                ForkliftMaintenanceLog::STATUS_OPEN,
                ForkliftMaintenanceLog::STATUS_IN_PROGRESS,
            ]);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * @return array{type: string, forklift_id: int, code: string, power_type: string, capacity_ton: float}
     */
    public function qrPayload(): array
    {
        return [
            'type' => 'forklift',
            'forklift_id' => $this->id,
            'code' => $this->code,
            'power_type' => $this->power_type,
            'capacity_ton' => (float) $this->capacity_ton,
        ];
    }
}
