<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Which role definitions an organisation (tenant) sees and edits.
 *
 * Standard roles (tenant_id null) are shared templates. An organisation's
 * own roles carry its tenant_id: roles it created, and private copies of
 * standard roles it changed. Where an organisation has its own copy of a
 * standard role, that copy replaces the standard one for it. Changing a
 * standard role therefore never affects another organisation: the first
 * change makes the copy and moves the organisation's users onto it.
 *
 * A null tenant (the platform's own seeded admin) works on the standard
 * roles directly.
 */
class RoleCatalog
{
    public const OWNER_ROLE = 'system-admin';

    /** The roles this tenant sees, own copies replacing standard ones of the same name. */
    public function visibleRoles(?int $tenantId): Collection
    {
        $standard = Role::with('permissions:id,name')->whereNull('tenant_id')->get()->keyBy('name');
        if ($tenantId === null) {
            return $standard->sortKeys()->values();
        }

        $own = Role::with('permissions:id,name')->where('tenant_id', $tenantId)->get()->keyBy('name');

        return $standard->merge($own)->sortKeys()->values();
    }

    /** name => role id, as seen by this tenant (for assigning roles to users). */
    public function roleIdsByName(?int $tenantId): array
    {
        return $this->visibleRoles($tenantId)->pluck('id', 'name')->all();
    }

    public function isVisibleTo(Role $role, ?int $tenantId): bool
    {
        return $role->tenant_id === null || $role->tenant_id === $tenantId;
    }

    /**
     * The role this tenant may change: its own role as is, or for a standard
     * role a private copy (same name and permissions) with the tenant's
     * users moved onto it. The owner role is never copied.
     */
    public function editableFor(Role $role, ?int $tenantId): Role
    {
        if ($tenantId === null || $role->tenant_id === $tenantId) {
            return $role;
        }

        return DB::transaction(function () use ($role, $tenantId) {
            // A stale page (or a crafted request) can still send the standard
            // role's id after this tenant already has its copy: reuse the copy
            // rather than making a second role with the same name.
            $copy = Role::where('tenant_id', $tenantId)->where('name', $role->name)->first();
            if (! $copy) {
                $copy = $this->createRole($role->name, $tenantId);
                $copy->syncPermissions($role->permissions);
            }

            DB::table(config('permission.table_names.model_has_roles'))
                ->where('role_id', $role->id)
                ->whereIn('team_id', $this->tenantCompanyIds($tenantId))
                ->update(['role_id' => $copy->id]);

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return $copy;
        });
    }

    /**
     * Remove a tenant's own role. Deleting its copy of a standard role
     * restores the standard one: users on the copy move back to it.
     */
    public function deleteOwn(Role $role): void
    {
        DB::transaction(function () use ($role) {
            $standard = Role::whereNull('tenant_id')->where('name', $role->name)->first();
            if ($standard) {
                DB::table(config('permission.table_names.model_has_roles'))
                    ->where('role_id', $role->id)
                    ->update(['role_id' => $standard->id]);
            }
            $role->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        });
    }

    /**
     * Spatie's Role::create refuses a second role of the same name, but two
     * organisations may each have an "accountant" (or both a "Cashier").
     */
    public function createRole(string $name, ?int $tenantId): Role
    {
        $role = new Role;
        $role->forceFill(['name' => $name, 'guard_name' => 'web', 'team_id' => null, 'tenant_id' => $tenantId])->save();

        return $role;
    }

    public function tenantCompanyIds(int $tenantId): array
    {
        return Company::withoutGlobalScopes()->where('tenant_id', $tenantId)->pluck('id')->all();
    }
}
