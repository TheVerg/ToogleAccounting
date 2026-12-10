<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

/**
 * Virtual Fiscal Device: this software registered with ZIMRA's FDMS as
 * the fiscal device for one company. Holds the client certificate and
 * (encrypted) private key that sign every receipt, plus the stateful
 * counters FDMS requires the device to maintain.
 */
class FiscalDevice extends Model
{
    use Auditable;

    /** Never write key material to the audit trail. */
    /** Never write key material to the audit trail; auto-close outcomes are operational noise. */
    protected array $auditExcluded = ['private_key', 'renewal_private_key', 'certificate', 'config', 'auto_close_error', 'auto_close_failed_at'];

    protected $fillable = [
        'company_id', 'device_id', 'serial_no', 'model_name', 'model_version',
        'environment', 'status', 'certificate', 'private_key', 'renewal_private_key',
        'certificate_valid_until', 'config',
        'last_fiscal_day_no', 'last_receipt_global_no', 'last_receipt_hash',
        'auto_close_enabled', 'auto_close_time', 'auto_close_error', 'auto_close_failed_at',
    ];

    protected $hidden = ['private_key', 'renewal_private_key', 'certificate'];

    protected $casts = [
        'config' => 'array',
        'certificate_valid_until' => 'date',
        'auto_close_enabled' => 'boolean',
        'auto_close_failed_at' => 'datetime',
    ];

    /** ZIMRA's limit on how long a fiscal day may stay open (GetConfig taxPayerDayMaxHrs). */
    public function dayMaxHours(): int
    {
        return (int) ($this->config['taxPayerDayMaxHrs'] ?? 24);
    }

    /** How long before that limit ZIMRA wants the taxpayer reminded (taxpayerDayEndNotificationHrs). */
    public function dayEndWarningHours(): int
    {
        return (int) ($this->config['taxpayerDayEndNotificationHrs'] ?? 2);
    }

    /**
     * The most recent close time that has already passed, in the FDMS
     * timezone: today's if it is past it, otherwise yesterday's.
     */
    public function lastAutoCloseCutoff(?CarbonInterface $now = null): Carbon
    {
        $tz = config('services.fdms.timezone', 'Africa/Harare');
        $now = Carbon::instance($now ?? now())->setTimezone($tz);
        [$hour, $minute] = array_map('intval', explode(':', $this->auto_close_time ?: '23:30'));
        $cutoff = $now->copy()->setTime($hour, $minute);

        return $cutoff->greaterThan($now) ? $cutoff->subDay() : $cutoff;
    }

    /**
     * An open day is due for automatic close once a close time has passed
     * since it opened, so a day opened after tonight's close time waits for
     * tomorrow's (under 24 hours, ZIMRA's limit). A day left open longer,
     * e.g. while automatic close was off, has passed a close time and is due.
     */
    public function isAutoCloseDue(FiscalDay $day, ?CarbonInterface $now = null): bool
    {
        if (! $this->auto_close_enabled || ! in_array($day->status, ['open', 'failed'], true)) {
            return false;
        }

        return $day->openedAtLocal()->lessThan($this->lastAutoCloseCutoff($now));
    }

    /** The private key is encrypted at rest and never leaves the server. */
    protected function privateKey(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : Crypt::decryptString($value),
            set: fn (?string $value) => $value === null ? null : Crypt::encryptString($value),
        );
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function days(): HasMany
    {
        return $this->hasMany(FiscalDay::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(FiscalReceipt::class);
    }

    public function openDay(): ?FiscalDay
    {
        // 'failed' is legacy: a day whose CloseDay call failed used to be
        // marked failed, which stranded it. It is still open at ZIMRA.
        return $this->days()->whereIn('status', ['open', 'failed'])->latest('fiscal_day_no')->first();
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->certificate !== null;
    }
}
