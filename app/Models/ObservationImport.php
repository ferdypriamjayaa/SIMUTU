<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One saved upload of the observation Excel template.
 */
class ObservationImport extends Model
{
    protected $fillable = [
        'user_id',
        'unit_id',
        'indicator_id',
        'indicator_form_version_id',
        'original_name',
        'file_hash',
        'row_count',
        'cancelled_at',
        'cancelled_by',
    ];

    protected function casts(): array
    {
        return [
            'row_count' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function indicator(): BelongsTo
    {
        return $this->belongsTo(Indicator::class);
    }

    public function formVersion(): BelongsTo
    {
        return $this->belongsTo(IndicatorFormVersion::class, 'indicator_form_version_id');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function observations(): HasMany
    {
        return $this->hasMany(Observation::class);
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }
}
