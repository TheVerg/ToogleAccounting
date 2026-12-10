<?php

namespace App\Http\Controllers;

use App\Services\RoleCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Permissions section, gated by roles.manage (the organisation owner).
 * Each organisation sees the standard roles plus its own; changing a
 * standard role gives the organisation its own copy (RoleCatalog), so one
 * organisation's changes never reach another's staff.
 */
class RoleController extends Controller
{
    public function __construct(protected RoleCatalog $catalog) {}

    public function index(Request $request): Response
    {
        $tenantId = $request->user()->tenant_id;
        $standardNames = Role::whereNull('tenant_id')->pluck('name')->all();

        return Inertia::render('Admin/Roles', [
            'roles' => $this->catalog->visibleRoles($tenantId)
                ->map(fn (Role $r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'permissions' => $r->permissions->pluck('name'),
                    'is_protected' => $r->name === RoleCatalog::OWNER_ROLE,
                    // standard = shared template; customised = this organisation's copy
                    // of a standard role; custom = created by this organisation.
                    'kind' => $r->tenant_id === null ? 'standard'
                        : (in_array($r->name, $standardNames, true) ? 'customised' : 'custom'),
                ]),
            'allPermissions' => Permission::orderBy('name')->pluck('name'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100',
                $this->nameNotTaken(array_keys($this->catalog->roleIdsByName($tenantId)))],
            'permissions' => ['array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ], ['name.not_in' => 'A role with this name already exists.']);

        $role = $this->catalog->createRole($data['name'], $tenantId);
        $role->syncPermissions($data['permissions'] ?? []);

        return back()->with('success', 'Role created.');
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        $tenantId = $request->user()->tenant_id;
        abort_unless($this->catalog->isVisibleTo($role, $tenantId), 404);
        abort_if($role->name === RoleCatalog::OWNER_ROLE, 422, 'The system-admin role cannot be modified.');

        $isStandardName = Role::whereNull('tenant_id')->where('name', $role->name)->exists();
        $otherNames = array_diff(array_keys($this->catalog->roleIdsByName($tenantId)), [$role->name]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', $this->nameNotTaken($otherNames)],
            'permissions' => ['array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ], ['name.not_in' => 'A role with this name already exists.']);

        // Standard roles keep their names; a renamed copy would leave the
        // standard role behind under the old name.
        abort_if($isStandardName && $data['name'] !== $role->name, 422,
            'Standard roles cannot be renamed. Create a new role instead.');

        $editable = $this->catalog->editableFor($role, $tenantId);
        $editable->update(['name' => $data['name']]);
        $editable->syncPermissions($data['permissions'] ?? []);

        return back()->with('success', $editable->id === $role->id
            ? 'Role updated.'
            : "Role updated for your organisation only. Other organisations keep the standard {$role->name} role.");
    }

    public function destroy(Request $request, Role $role): RedirectResponse
    {
        $tenantId = $request->user()->tenant_id;
        abort_unless($this->catalog->isVisibleTo($role, $tenantId), 404);
        abort_if($role->name === RoleCatalog::OWNER_ROLE, 422, 'The system-admin role cannot be deleted.');
        abort_if($tenantId !== null && $role->tenant_id === null, 422,
            'Standard roles are shared by all organisations and cannot be deleted.');

        $standardExists = $role->tenant_id !== null
            && Role::whereNull('tenant_id')->where('name', $role->name)->exists();

        if ($standardExists) {
            // Deleting a customised copy puts its users back on the standard role.
            $this->catalog->deleteOwn($role);

            return back()->with('success', "Your changes to {$role->name} were removed; it is the standard role again.");
        }

        abort_if(
            DB::table(config('permission.table_names.model_has_roles'))->where('role_id', $role->id)->exists(),
            422, 'Role is assigned to users; reassign them first.',
        );
        $role->delete();

        return back()->with('success', 'Role deleted.');
    }

    /**
     * Role names are compared ignoring case and surrounding spaces, and the
     * owner role's name is always taken: MariaDB compares names without
     * case, so a custom "System-Admin" would otherwise count as the owner role.
     */
    protected function nameNotTaken(array $names): \Closure
    {
        $taken = array_map(fn ($n) => mb_strtolower(trim($n)), [...$names, RoleCatalog::OWNER_ROLE]);

        return function (string $attribute, $value, \Closure $fail) use ($taken) {
            if (in_array(mb_strtolower(trim((string) $value)), $taken, true)) {
                $fail('A role with this name already exists.');
            }
        };
    }
}
