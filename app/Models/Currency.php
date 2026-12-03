<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A currency in the shared register. The platform admin maintains the
 * register; each company enables the subset it transacts in, and its base
 * currency is always enabled. Currencies are deactivated, never deleted, so
 * historical records keep a valid code.
 */
class Currency extends Model
{
    use Auditable;

    /** The seeded register: code => [name, symbol]. */
    public const SEED = [
        'USD' => ['US Dollar', '$'],
        'ZWG' => ['Zimbabwe Gold', 'ZiG'],
        'ZAR' => ['South African Rand', 'R'],
        'BWP' => ['Botswana Pula', 'P'],
        'ZMW' => ['Zambian Kwacha', 'K'],
        'MZN' => ['Mozambican Metical', 'MT'],
        'MWK' => ['Malawian Kwacha', 'MK'],
        'NAD' => ['Namibian Dollar', 'N$'],
        'KES' => ['Kenyan Shilling', 'KSh'],
        'TZS' => ['Tanzanian Shilling', 'TSh'],
        'EUR' => ['Euro', '€'],
        'GBP' => ['Pound Sterling', '£'],
        'CNY' => ['Chinese Yuan', '¥'],
        'INR' => ['Indian Rupee', '₹'],
        'AED' => ['UAE Dirham', 'AED'],
    ];

    protected $fillable = ['code', 'name', 'symbol', 'decimal_places', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'decimal_places' => 'integer'];

    protected function setCodeAttribute($value): void
    {
        $this->attributes['code'] = strtoupper(trim((string) $value));
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)->withTimestamps();
    }

    /** Make sure a code exists in the register (a company naming a new base currency). */
    public static function ensure(string $code): self
    {
        $code = strtoupper(trim($code));
        $seed = self::SEED[$code] ?? [$code, null];

        return static::firstOrCreate(['code' => $code], ['name' => $seed[0], 'symbol' => $seed[1], 'is_active' => true]);
    }

    /** @return string[] active codes, alphabetical */
    public static function activeCodes(): array
    {
        return static::where('is_active', true)->orderBy('code')->pluck('code')->all();
    }
}
