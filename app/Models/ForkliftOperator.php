<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class ForkliftOperator extends Model
{
    use SoftDeletes;

    public const SIO_STATUS_VALID = 'valid';

    public const SIO_STATUS_EXPIRING_H30 = 'expiring_h30';

    public const SIO_STATUS_EXPIRING_H7 = 'expiring_h7';

    public const SIO_STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'user_id',
        'sio_number',
        'sio_class',
        'max_capacity_ton',
        'sio_issued_date',
        'sio_expired_date',
        'phone',
        'is_active',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'max_capacity_ton' => 'float',
            'sio_issued_date' => 'date:Y-m-d',
            'sio_expired_date' => 'date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function usageLogs(): HasMany
    {
        return $this->hasMany(ForkliftUsageLog::class, 'operator_id');
    }

    public function activeUsageLog(): HasOne
    {
        return $this->hasOne(ForkliftUsageLog::class, 'operator_id')
            ->where('status', ForkliftUsageLog::STATUS_ACTIVE);
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(ForkliftInspection::class, 'operator_id');
    }

    public function maintenanceReports(): HasMany
    {
        return $this->hasMany(ForkliftMaintenanceLog::class, 'reported_by_operator_id');
    }

    public function chargingLogs(): HasMany
    {
        return $this->hasMany(ForkliftBatteryCharging::class, 'started_by_operator_id');
    }

    public function activeChargingLog(): HasOne
    {
        return $this->hasOne(ForkliftBatteryCharging::class, 'started_by_operator_id')
            ->where('status', ForkliftBatteryCharging::STATUS_CHARGING);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isSioValidOn(Carbon $plantDate): bool
    {
        if (! $this->is_active || $this->sio_expired_date === null) {
            return false;
        }

        return $this->daysToExpiry($plantDate) >= 0;
    }

    public function daysToExpiry(Carbon $plantDate): int
    {
        if ($this->sio_expired_date === null) {
            return -1;
        }

        $today = Carbon::createFromFormat('Y-m-d', $plantDate->format('Y-m-d'), $plantDate->getTimezone())
            ->startOfDay();
        $expired = Carbon::createFromFormat('Y-m-d', $this->sio_expired_date->format('Y-m-d'), $plantDate->getTimezone())
            ->startOfDay();

        return (int) $today->diffInDays($expired, false);
    }

    public function sioStatus(Carbon $plantDate): string
    {
        $days = $this->daysToExpiry($plantDate);

        if ($days < 0) {
            return self::SIO_STATUS_EXPIRED;
        }

        if ($days <= 7) {
            return self::SIO_STATUS_EXPIRING_H7;
        }

        if ($days <= 30) {
            return self::SIO_STATUS_EXPIRING_H30;
        }

        return self::SIO_STATUS_VALID;
    }
}
