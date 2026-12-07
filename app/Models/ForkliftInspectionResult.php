<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ForkliftInspectionResult extends Model
{
    public const STATUS_OK = 'ok';

    public const STATUS_NG = 'ng';

    protected $fillable = [
        'inspection_id',
        'checklist_item_id',
        'severity_snapshot',
        'status',
        'notes',
        'photo_path',
    ];

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(ForkliftInspection::class, 'inspection_id');
    }

    public function checklistItem(): BelongsTo
    {
        return $this->belongsTo(ForkliftChecklistItem::class, 'checklist_item_id');
    }
}
