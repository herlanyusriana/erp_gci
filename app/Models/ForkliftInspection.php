<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ForkliftInspection extends Model
{
    public const RESULT_PASSED = 'passed';

    public const RESULT_PASSED_WITH_WARNING = 'passed_with_warning';

    public const RESULT_FAILED = 'failed';

    protected $fillable = [
        'forklift_id',
        'operator_id',
        'shift',
        'work_date',
        'overall_result',
        'critical_ng_count',
        'minor_ng_count',
        'idempotency_key',
        'inspected_at',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date:Y-m-d',
            'critical_ng_count' => 'integer',
            'minor_ng_count' => 'integer',
            'inspected_at' => 'datetime',
        ];
    }

    public function forklift(): BelongsTo
    {
        return $this->belongsTo(Forklift::class);
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(ForkliftOperator::class, 'operator_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(ForkliftInspectionResult::class, 'inspection_id');
    }

    public function usageLog(): HasOne
    {
        return $this->hasOne(ForkliftUsageLog::class, 'inspection_id');
    }

    public function maintenanceLogs(): HasMany
    {
        return $this->hasMany(ForkliftMaintenanceLog::class, 'inspection_id');
    }
}
