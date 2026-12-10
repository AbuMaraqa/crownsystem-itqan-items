<?php

namespace Modules\Core\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NumberingReset;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * اعدادات ترقيم نوع مستند واحد (صفحة «إعدادات الترقيم»). نوع بلا صف يأخذ القيم الافتراضية من
 * DocumentTypes: بادئته، خمس خانات، عدّاد يعود كل سنة، بلا عدّاد لكل فرع.
 */
class ReferenceNumberFormat extends Model
{
    use LogsActivity;

    public const DEFAULT_DIGITS = 5;

    public const MIN_DIGITS = 3;

    public const MAX_DIGITS = 10;

    protected $fillable = [
        'document_type',
        'prefix',
        'digits',
        'reset',
        'per_branch',
        'updated_by',
    ];

    protected $casts = [
        'digits' => 'integer',
        'reset' => NumberingReset::class,
        'per_branch' => 'boolean',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly($this->getFillable())
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn (string $eventName) => "This model has been {$eventName} and value ")
            ->useLogName(class_basename($this));
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
