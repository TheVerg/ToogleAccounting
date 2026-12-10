<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\TenantProvisioningService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Role definitions are per organisation: one owner changing or creating a
 * role must never change what another organisation's staff can do.
 */
class TenantRolesTest extends TestCase
{
    use RefreshDatabase;

    protected array $alpha;

    protected array $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->alpha = $this->organisation('Alpha Group', 'owner@alpha.test');
        $this->beta = $this->organisation('Beta Group', 'owner@beta.test');
    }

    /** An organisation with its owner and one accountant. */
    protected function organisation(string $name, string $ownerEmail): array
    {
        ['tenant' => $tenant, 'company' => $company, 'owner' => $owner] = app(TenantProvisioningService::class)
            ->provision($name, 'Owner', $ownerEmail, Hash::make('password'));

        $accountant = User::factory()->create(['current_company_id' => $company->id]);
        $accountant->forceFill(['tenant_id' => $tenant->id])->save();
        $accountant->companies()->attach($company->id);
        $this->assignRole($accountant, 'accountant', $company);

        return compact('tenant', 'company', 'owner', 'accountant');
    }

    protected function assignRole(User $user, string $roleName, Company $company): void
    {
        DB::table('model_has_roles')->insert([
            'role_id' => Role::whereNull('tenant_id')->where('name', $roleName)->value('id'),
            'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $company->id,
        ]);
    }

    protected function can(User $user, string $permission): bool
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        setPermissionsTeamId($user->current_company_id);

        return $user->fresh()->hasPermissionTo($permission);
    }

    protected function role(string $name): Role
    {
        return Role::whereNull('tenant_id')->where('name', $name)->firstOrFail();
    }

    protected function accountantPermissionsWithout(string $permission): array
    {
        return $this->role('accountant')->permissions->pluck('name')->reject(fn ($p) => $p === $permission)->values()->all();
    }

    public function test_changing_a_standard_role_only_affects_the_owners_organisation(): void
    {
        $this->assertTrue($this->can($this->alpha['accountant'], 'payroll.manage'));
        $this->assertTrue($this->can($this->beta['accountant'], 'payroll.manage'));

        $this->actingAs($this->alpha['owner'])
            ->put('/admin/roles/'.$this->role('accountant')->id, [
                'name' => 'accountant',
                'permissions' => $this->accountantPermissionsWithout('payroll.manage'),
            ])->assertRedirect()->assertSessionHas('success');

        $this->assertFalse($this->can($this->alpha['accountant'], 'payroll.manage'), 'Alpha removed it');
        $this->assertTrue($this->can($this->beta['accountant'], 'payroll.manage'), 'Beta is untouched');
        $this->assertTrue($this->role('accountant')->hasPermissionTo('payroll.manage'), 'the standard role is untouched');

        // Alpha now has its own copy, and still sees exactly one "accountant".
        $copy = Role::where('tenant_id', $this->alpha['tenant']->id)->where('name', 'accountant')->firstOrFail();
        $this->assertFalse($copy->hasPermissionTo('payroll.manage'));
    }

    public function test_a_new_role_belongs_to_the_organisation_that_created_it(): void
    {
        $this->actingAs($this->alpha['owner'])
            ->post('/admin/roles', ['name' => 'Cashier', 'permissions' => ['invoices.view']])
            ->assertRedirect();

        $this->actingAs($this->beta['owner'])->get('/admin/roles')->assertInertia(fn ($page) => $page
            ->where('roles', fn ($roles) => collect($roles)->pluck('name')->doesntContain('Cashier')));

        // Beta may have a "Cashier" of its own.
        $this->actingAs($this->beta['owner'])
            ->post('/admin/roles', ['name' => 'Cashier', 'permissions' => ['payments.view']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, Role::where('name', 'Cashier')->count());

        // ...and cannot touch Alpha's.
        $alphaCashier = Role::where('tenant_id', $this->alpha['tenant']->id)->where('name', 'Cashier')->firstOrFail();
        $this->actingAs($this->beta['owner'])->delete('/admin/roles/'.$alphaCashier->id)->assertNotFound();
        $this->actingAs($this->beta['owner'])
            ->put('/admin/roles/'.$alphaCashier->id, ['name' => 'Cashier', 'permissions' => []])
            ->assertNotFound();
    }

    public function test_users_screen_assigns_the_organisations_own_copy(): void
    {
        $this->actingAs($this->alpha['owner'])->put('/admin/roles/'.$this->role('accountant')->id, [
            'name' => 'accountant', 'permissions' => $this->accountantPermissionsWithout('payroll.manage'),
        ]);

        $this->actingAs($this->alpha['owner'])->post('/admin/users', [
            'name' => 'New Clerk', 'email' => 'clerk@alpha.test',
            'assignments' => [['company_id' => $this->alpha['company']->id, 'role' => 'accountant']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $clerk = User::where('email', 'clerk@alpha.test')->firstOrFail();
        $this->assertFalse($this->can($clerk, 'payroll.manage'), 'a new Alpha accountant gets Alpha\'s copy');
    }

    public function test_standard_roles_cannot_be_deleted_or_renamed_by_an_organisation(): void
    {
        $this->actingAs($this->alpha['owner'])->delete('/admin/roles/'.$this->role('viewer')->id)->assertStatus(422);
        $this->actingAs($this->alpha['owner'])
            ->put('/admin/roles/'.$this->role('viewer')->id, ['name' => 'Read only', 'permissions' => []])
            ->assertStatus(422);
        $this->assertSame(0, Role::whereNotNull('tenant_id')->count());
    }

    public function test_undoing_changes_puts_users_back_on_the_standard_role(): void
    {
        $this->actingAs($this->alpha['owner'])->put('/admin/roles/'.$this->role('accountant')->id, [
            'name' => 'accountant', 'permissions' => $this->accountantPermissionsWithout('payroll.manage'),
        ]);
        $copy = Role::where('tenant_id', $this->alpha['tenant']->id)->where('name', 'accountant')->firstOrFail();

        $this->actingAs($this->alpha['owner'])->delete('/admin/roles/'.$copy->id)->assertRedirect();

        $this->assertNull(Role::find($copy->id));
        $this->assertTrue($this->can($this->alpha['accountant'], 'payroll.manage'));
    }

    /** A stale page still holding the standard role's id must not make a second copy. */
    public function test_editing_the_standard_role_again_reuses_the_organisations_copy(): void
    {
        $standardId = $this->role('accountant')->id;
        foreach (['payroll.manage', 'invoices.manage'] as $removed) {
            $this->actingAs($this->alpha['owner'])->put('/admin/roles/'.$standardId, [
                'name' => 'accountant', 'permissions' => $this->accountantPermissionsWithout($removed),
            ])->assertSessionHas('success');
        }

        $copies = Role::where('tenant_id', $this->alpha['tenant']->id)->where('name', 'accountant')->get();
        $this->assertCount(1, $copies);
        $this->assertFalse($copies->first()->hasPermissionTo('invoices.manage'));
    }

    /** MariaDB compares role names without case, so look-alikes of the owner role are refused. */
    public function test_a_role_cannot_take_the_owner_role_name_in_other_capitals(): void
    {
        foreach (['System-Admin', ' SYSTEM-ADMIN ', 'Accountant'] as $name) {
            $this->actingAs($this->alpha['owner'])->post('/admin/roles', ['name' => $name, 'permissions' => []])
                ->assertSessionHasErrors('name');
        }
        $this->assertSame(0, Role::where('tenant_id', $this->alpha['tenant']->id)->count());
    }
}
