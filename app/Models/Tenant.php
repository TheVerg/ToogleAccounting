<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One customer organization: a business (or group) with its own users,
 * companies, and books, fully isolated from every other tenant.
 */
class Tenant extends Model
{
    public const PLATFORM_NAME = 'Toggle (platform)';

    protected $fillable = ['name', 'is_active', 'is_platform', 'plan', 'status', 'trial_ends_at'];

    protected $casts = [
        'is_active' => 'boolean',
        'is_platform' => 'boolean',
        'trial_ends_at' => 'datetime',
    ];

    /**
     * The organisation the platform team (us) works in: our own users and
     * test companies. Being a platform admin never widens what a user sees
     * of other organisations' books; that only happens on platform screens.
     */
    public static function platform(): self
    {
        return static::firstOrCreate(['is_platform' => true], ['name' => self::PLATFORM_NAME, 'is_active' => true, 'status' => 'active']);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }

    public function supportQueries(): HasMany
    {
        return $this->hasMany(SupportQuery::class);
    }
}
