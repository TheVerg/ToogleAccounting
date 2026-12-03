<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\ComplianceReturn;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Platform admins (us) run the service; they do not see clients' books.
 * They work in their own "Toggle (platform)" organisation and reach other
 * organisations only through the platform screens.
 */
class PlatformAdminIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected array $client;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.bootstrap_admin_password' => 'password']);
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('email', DatabaseSeeder::ADMIN_EMAIL)->firstOrFail();
        $this->admin->forceFill(['must_change_password' => false])->save();
        $this->client = app(TenantProvisioningService::class)
            ->provision('Client Group', 'Owner', 'owner@client.test', Hash::make('password'));
    }

    public function test_the_platform_admin_belongs_to_the_platform_organisation(): void
    {
        $this->assertTrue($this->admin->tenant->is_platform);
        $this->assertSame(Tenant::platform()->id, Company::withoutGlobalScopes()->where('code', 'HOLD')->value('tenant_id'));
    }

    public function test_the_company_switcher_lists_only_the_platform_organisations_companies(): void
    {
        $this->actingAs($this->admin)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.companies', fn ($companies) => collect($companies)->pluck('name')->all() === ['Horizon Equity Group']));
    }

    public function test_the_platform_admin_cannot_switch_into_a_clients_company(): void
    {
        $this->actingAs($this->admin)->post('/switch-company', ['company_id' => $this->client['company']->id]);

        $this->assertNotSame($this->client['company']->id, $this->admin->fresh()->current_company_id);
    }

    public function test_a_stale_current_company_pointing_at_a_client_falls_back_to_the_platforms_own(): void
    {
        $this->admin->forceFill(['current_company_id' => $this->client['company']->id])->save();

        $this->actingAs($this->admin)->get('/dashboard')->assertOk();

        $this->assertSame('HOLD', Company::withoutGlobalScopes()->find($this->admin->fresh()->current_company_id)->code);
    }

    public function test_the_platform_admin_cannot_open_a_clients_records(): void
    {
        $return = ComplianceReturn::create([
            'company_id' => $this->client['company']->id, 'return_type' => 'VAT7',
            'period_from' => '2026-07-01', 'period_to' => '2026-07-31', 'due_date' => '2026-08-25',
        ]);

        $this->actingAs($this->admin)->get('/compliance/returns/'.$return->id)->assertForbidden();
        $this->actingAs($this->admin)->put('/settings/currencies/companies/'.$this->client['company']->id, ['codes' => ['ZWG']])
            ->assertNotFound();
    }

    public function test_a_user_without_an_organisation_sees_no_organisations_companies(): void
    {
        $stray = User::factory()->create();   // tenant_id null
        $this->actingAs($stray);

        $this->assertSame(0, Company::count(), 'fails closed: only tenant-less companies, and there are none');
    }

    public function test_platform_screens_still_list_every_organisation(): void
    {
        $this->actingAs($this->admin)->get('/platform/businesses')->assertOk();
    }
}
