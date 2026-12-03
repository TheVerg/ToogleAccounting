<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ChartOfAccountsService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public const ADMIN_EMAIL = 'admin@toggle.com';

    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);

        $chart = app(ChartOfAccountsService::class);

        // The platform team works in its own organisation, like any client;
        // being a platform admin never shows other organisations' books.
        $platform = Tenant::platform();

        $holding = Company::updateOrCreate(
            ['tenant_id' => $platform->id, 'code' => 'HOLD'],
            ['name' => 'Horizon Equity Group', 'type' => 'holding', 'currency' => 'USD'],
        );

        $chart->seedDefaultChart($holding);

        // Current Zimbabwe rates with the tax IDs ZIMRA's FDMS returns in
        // GetConfig (confirmed against the FDMS test environment, 2026-12-03).
        TaxRate::firstOrCreate(
            ['company_id' => null, 'name' => 'VAT 15.5%'],
            ['rate' => 15.5, 'is_active' => true, 'zimra_tax_id' => 517],
        );
        TaxRate::firstOrCreate(
            ['company_id' => null, 'name' => 'Zero rated 0%'],
            ['rate' => 0.0, 'is_active' => true, 'zimra_tax_id' => 2],
        );
        TaxRate::firstOrCreate(
            ['company_id' => null, 'name' => 'Exempt'],
            ['rate' => 0.0, 'is_active' => true, 'zimra_tax_id' => 1],
        );
        // Pre-2026 rate, kept for history and the demo dataset (its
        // reconciled figures are computed at 15%). Not a ZIMRA tax.
        TaxRate::firstOrCreate(
            ['company_id' => null, 'name' => 'VAT 15%'],
            ['rate' => 15.0, 'is_active' => true],
        );
        TaxRate::firstOrCreate(
            ['company_id' => null, 'name' => 'No Tax'],
            ['rate' => 0.0, 'is_active' => true],
        );

        $adminEmail = self::ADMIN_EMAIL;
        $admin = User::where('email', $adminEmail)->first()
            ?? User::whereIn('email', ['admin@horizon-equity.com', 'admin@holdco.test'])->first();

        if ($admin) {
            $admin->forceFill(['email' => $adminEmail, 'is_platform_admin' => true,
                'tenant_id' => $admin->tenant_id ?? $platform->id])->save();
        } else {
            $initialPassword = config('auth.bootstrap_admin_password');
            if (! $initialPassword) {
                throw new \RuntimeException('ADMIN_INITIAL_PASSWORD is required when creating the production administrator.');
            }
            $admin = User::create([
                'email' => $adminEmail,
                'name' => 'System Admin',
                'password' => Hash::make($initialPassword),
                'must_change_password' => true,
                'current_company_id' => $holding->id,
            ]);
            $admin->forceFill(['is_platform_admin' => true, 'tenant_id' => $platform->id])->save();
        }
        setPermissionsTeamId($holding->id);
        $admin->unsetRelation('roles')->syncRoles(['system-admin']);
        $admin->companies()->syncWithoutDetaching([$holding->id]);
        setPermissionsTeamId(null);
    }
}
