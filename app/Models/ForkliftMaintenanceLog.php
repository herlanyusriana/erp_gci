<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ForkliftMaintenanceLog extends Model
{
    use SoftDeletes;

    public const SOURCE_P2H = 'p2h';

    public const SOURCE_BREAKDOWN = 'breakdown';

    public const SOURCE_MANUAL_WEB = 'manual_web';

    public const SOURCE_CHARGING = 'charging';

    /** @var list<string> */
    public const SOURCES = [
        self::SOURCE_P2H,
        self::SOURCE_BREAKDOWN,
        self::SOURCE_MANUAL_WEB,
        self::SOURCE_CHARGING,
    ];

    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITY_MINOR = 'minor';

    /** @var list<string> */
    public const SEVERITIES = [
        self::SEVERITY_CRITICAL,
        self::SEVERITY_MINOR,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_RESOLVED = 'resolved';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_PROGRESS,
        self::STATUS_RESOLVED,
    ];

    protected $fillable = [
        'ticket_no',
        'forklift_id',
        'reported_by_operator_id',
        'reported_by_user_id',
        'inspection_id',
        'usage_log_id',
        'source',
        'severity',
        'status',
        'description',
        'photo_paths',
        'hour_meter_at_report',
        'reported_at',
        'resolved_by',
        'resolved_at',
        'resolution_notes',
        'resolution_photo_path',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'photo_paths' => 'array',
            'hour_meter_at_report' => 'float',
            'reported_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public static function generateTicketNo(): string
    {
        $prefix = 'FM-'.now()->format('ym').'-';
        // Include soft-deleted tickets because ticket_no holds a global UNIQUE constraint.
        $last = static::withTrashed()
            ->where('ticket_no', 'like', $prefix.'%')
            ->orderByDesc('ticket_no')
            ->value('ticket_no');
        $seq = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    public function forklift(): BelongsTo
    {
        return $this->belongsTo(Forklift::class);
    }

    public function reportedByOperator(): BelongsTo
    {
        return $this->belongsTo(ForkliftOperator::class, 'reported_by_operator_id');
    }

    public function reportedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(ForkliftInspection::class, 'inspection_id');
    }

    public function usageLog(): BelongsTo
    {
        return $this->belongsTo(ForkliftUsageLog::class, 'usage_log_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
