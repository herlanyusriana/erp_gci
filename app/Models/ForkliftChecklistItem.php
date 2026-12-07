<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ForkliftChecklistItem extends Model
{
    public const POWER_ALL = 'all';

    /** @var list<string> */
    public const POWER_TYPES = [
        self::POWER_ALL,
        Forklift::POWER_ELECTRIC,
        Forklift::POWER_DIESEL,
        Forklift::POWER_LPG,
    ];

    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITY_MINOR = 'minor';

    /** @var list<string> */
    public const SEVERITIES = [
        self::SEVERITY_CRITICAL,
        self::SEVERITY_MINOR,
    ];

    protected $fillable = [
        'code',
        'label_id',
        'label_en',
        'label_ko',
        'power_type',
        'severity',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeForPowerType(Builder $query, string $powerType): Builder
    {
        return $query
            ->where('is_active', true)
            ->whereIn('power_type', [self::POWER_ALL, $powerType])
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function inspectionResults(): HasMany
    {
        return $this->hasMany(ForkliftInspectionResult::class, 'checklist_item_id');
    }
}
