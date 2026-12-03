<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class FiscalDay extends Model
{
    protected $fillable = [
        'fiscal_device_id', 'fiscal_day_no', 'status', 'opened_at', 'closed_at',
        'receipt_counter', 'counters', 'error',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'counters' => 'array',
    ];

    /**
     * opened_at as the FDMS-local wall-clock time it was recorded in.
     * openDay() stores now() in the FDMS timezone and Eloquent writes the
     * wall-clock value without converting, so it is re-read in that zone
     * whatever APP_TIMEZONE is.
     */
    public function openedAtLocal(): Carbon
    {
        return Carbon::parse(
            $this->getRawOriginal('opened_at') ?? $this->opened_at,
            config('services.fdms.timezone', 'Africa/Harare'),
        );
    }

    /** Whole hours this day has been open, measured in the FDMS timezone. */
    public function hoursOpen(): int
    {
        return (int) $this->openedAtLocal()->diffInHours(now(config('services.fdms.timezone', 'Africa/Harare')));
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(FiscalDevice::class, 'fiscal_device_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(FiscalReceipt::class);
    }
}
