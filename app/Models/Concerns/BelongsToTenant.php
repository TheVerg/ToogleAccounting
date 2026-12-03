<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Row-level tenancy. Every query on the model is automatically filtered
 * to the authenticated user's tenant, and new rows are stamped with it —
 * isolation is enforced at the query layer, not per controller.
 *
 * Unauthenticated contexts (login, password reset, console commands,
 * seeders) see no filter. A signed-in user always gets one and it fails
 * closed: a user without a tenant sees only rows that have no tenant,
 * never every organisation's. Platform screens that must look across
 * organisations (support queries, the businesses list) drop the scope
 * explicitly with withoutGlobalScope('tenant').
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query) {
            if (! Auth::hasUser()) {
                return;
            }
            $tenantId = Auth::user()->tenant_id;
            $column = $query->getModel()->qualifyColumn('tenant_id');
            $tenantId === null ? $query->whereNull($column) : $query->where($column, $tenantId);
        });

        static::creating(function (Model $model) {
            if ($model->getAttribute('tenant_id') === null && Auth::hasUser()) {
                $model->setAttribute('tenant_id', Auth::user()->tenant_id);
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
