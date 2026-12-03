<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Company extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'name', 'code', 'type', 'parent_id', 'currency', 'default_tax_mode', 'email', 'phone', 'address',
        'tax_number', 'bank_name', 'bank_account_name', 'bank_account_number',
        'bank_branch_code', 'bank_swift_code', 'payment_instructions',
        'is_active', 'locked_before',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'locked_before' => 'date',
    ];

    /** Mirrors the database default so unsaved/unrefreshed models agree. */
    protected $attributes = [
        'currency' => 'USD',
    ];

    /** The base currency is always in the register and always enabled. */
    protected static function booted(): void
    {
        static::saving(function (self $company) {
            $company->currency = strtoupper(trim((string) ($company->currency ?: 'USD')));
        });

        static::saved(function (self $company) {
            if ($company->wasRecentlyCreated || $company->wasChanged('currency')) {
                $company->currencies()->syncWithoutDetaching([Currency::ensure($company->currency)->id]);
                $company->unsetRelation('currencies');
            }
        });
    }

    /** Currencies this company has chosen to transact in (base included). */
    public function currencies(): BelongsToMany
    {
        return $this->belongsToMany(Currency::class)->withTimestamps();
    }

    /**
     * Codes this company may use, base currency first. A register entry the
     * platform switched off drops out, except the base, which always stays.
     *
     * @return string[]
     */
    public function enabledCurrencyCodes(): array
    {
        $others = $this->currencies()->where('is_active', true)
            ->where('code', '!=', $this->currency)->orderBy('code')->pluck('code')->all();

        return array_values(array_unique([$this->currency, ...$others]));
    }

    public function acceptsCurrency(?string $code): bool
    {
        return $code === null || $code === '' || in_array(strtoupper($code), $this->enabledCurrencyCodes(), true);
    }

    /** Enable currencies by code (adding them to the register if needed). */
    public function enableCurrencies(string ...$codes): void
    {
        $this->currencies()->syncWithoutDetaching(collect($codes)->map(fn ($c) => Currency::ensure($c)->id)->all());
        $this->unsetRelation('currencies');
    }

    /** True when the date falls in a closed (locked) period. */
    public function isDateLocked(Carbon|string $date): bool
    {
        return $this->locked_before !== null
            && Carbon::parse($date)->lt($this->locked_before);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'parent_id');
    }

    public function subsidiaries(): HasMany
    {
        return $this->hasMany(Company::class, 'parent_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function fiscalDevices(): HasMany
    {
        return $this->hasMany(FiscalDevice::class);
    }

    public function taxGroups(): HasMany { return $this->hasMany(TaxGroup::class); }

    public function isHolding(): bool
    {
        return $this->type === 'holding';
    }
}
