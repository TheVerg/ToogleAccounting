<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use App\Services\TenantProvisioningService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The owner picks, per company, which currencies from the shared list it
 * trades in; those drive the forms, rates and the VAT return rows.
 */
class CompanyCurrenciesTest extends TestCase
{
    use RefreshDatabase;

    protected array $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->org = app(TenantProvisioningService::class)
            ->provision('Alpha Group', 'Owner', 'owner@alpha.test', Hash::make('password'));
    }

    protected function accountant(): User
    {
        $company = $this->org['company'];
        $user = User::factory()->create(['current_company_id' => $company->id]);
        $user->forceFill(['tenant_id' => $this->org['tenant']->id])->save();
        $user->companies()->attach($company->id);
        setPermissionsTeamId($company->id);
        $user->assignRole('accountant');

        return $user;
    }

    public function test_the_register_is_seeded_and_a_new_company_starts_with_its_base_currency(): void
    {
        $this->assertTrue(Currency::where('code', 'ZAR')->exists());
        $this->assertSame(['USD'], $this->org['company']->enabledCurrencyCodes());
    }

    public function test_the_owner_enables_currencies_and_the_base_cannot_be_removed(): void
    {
        $company = $this->org['company'];

        $this->actingAs($this->org['owner'])
            ->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZWG', 'ZAR']])
            ->assertSessionHas('success');
        $this->assertSame(['USD', 'ZAR', 'ZWG'], $company->fresh()->enabledCurrencyCodes());

        // Leaving USD out does not remove the base currency.
        $this->actingAs($this->org['owner'])
            ->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZWG']]);
        $this->assertSame(['USD', 'ZWG'], $company->fresh()->enabledCurrencyCodes());

        // Shared with every page for the currency pickers.
        $this->actingAs($this->org['owner'])->get('/settings/currencies')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/Currencies')
                ->where('auth.currentCompany.currencies', ['USD', 'ZWG']));
    }

    public function test_codes_outside_the_register_are_rejected(): void
    {
        $this->actingAs($this->org['owner'])
            ->put("/settings/currencies/companies/{$this->org['company']->id}", ['codes' => ['XYZ']])
            ->assertSessionHasErrors('codes.0');
    }

    public function test_only_the_owner_changes_currencies_and_only_for_their_own_companies(): void
    {
        $company = $this->org['company'];
        $this->actingAs($this->accountant())
            ->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZWG']])->assertForbidden();

        $other = app(TenantProvisioningService::class)->provision('Beta Group', 'Owner', 'owner@beta.test', Hash::make('password'));
        $this->actingAs($this->org['owner'])
            ->put("/settings/currencies/companies/{$other['company']->id}", ['codes' => ['ZWG']])->assertNotFound();
    }

    public function test_only_the_platform_admin_maintains_the_shared_list(): void
    {
        $this->actingAs($this->org['owner'])
            ->post('/settings/currencies', ['code' => 'JPY', 'name' => 'Japanese Yen'])->assertForbidden();

        $admin = $this->org['owner'];
        $admin->forceFill(['is_platform_admin' => true])->save();
        $admin = $admin->fresh();
        $this->actingAs($admin)->post('/settings/currencies', ['code' => 'jpy', 'name' => 'Japanese Yen'])
            ->assertSessionHas('success');
        $this->assertTrue(Currency::where('code', 'JPY')->exists());

        // A currency that is some company's base cannot be switched off.
        $usd = Currency::where('code', 'USD')->first();
        $this->actingAs($admin)->put("/settings/currencies/{$usd->id}", ['name' => 'US Dollar', 'is_active' => false])
            ->assertSessionHas('error');
        $this->assertTrue($usd->fresh()->is_active);
    }

    public function test_the_vat_return_has_a_row_per_enabled_currency(): void
    {
        $company = $this->org['company'];
        $company->enableCurrencies('ZAR');

        $workspace = app(\App\Services\Compliance\ComplianceWorkspaceService::class)
            ->build($company, '2026-07-01', '2026-07-31');

        $this->assertSame(['USD', 'ZAR'], collect($workspace['schedules'])->pluck('currency')->sort()->values()->all());
    }

    public function test_invoices_and_rates_only_accept_enabled_currencies(): void
    {
        $this->actingAs($this->org['owner'])->post('/settings/exchange-rates', [
            'date' => now()->toDateString(), 'quote_currency' => 'ZAR', 'rate' => 18.5,
        ])->assertSessionHasErrors('quote_currency');

        $this->org['company']->enableCurrencies('ZAR');
        $this->actingAs($this->org['owner'])->post('/settings/exchange-rates', [
            'date' => now()->toDateString(), 'quote_currency' => 'ZAR', 'rate' => 18.5,
        ])->assertSessionHasNoErrors();
    }

    protected function moneyAccounts(string $currency)
    {
        return \App\Models\Account::where('company_id', $this->org['company']->id)
            ->whereIn('subtype', \App\Models\Account::MONEY_SUBTYPES)->where('currency', $currency)->orderBy('code')->get();
    }

    public function test_enabling_a_currency_adds_cash_and_bank_accounts_in_it(): void
    {
        $company = $this->org['company'];

        $this->actingAs($this->org['owner'])
            ->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZWG']])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Bank Account (ZWG)'));

        $zwg = $this->moneyAccounts('ZWG');
        $this->assertSame(['Cash on Hand (ZWG)', 'Bank Account (ZWG)'], $zwg->pluck('name')->all());
        $this->assertSame(['1001', '1011'], $zwg->pluck('code')->all());
        $this->assertSame(['cash', 'bank'], $zwg->pluck('subtype')->all());

        // Saving again does not duplicate them; the base keeps its own accounts.
        $this->actingAs($this->org['owner'])->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZWG']]);
        $this->assertCount(2, $this->moneyAccounts('ZWG'));
        $this->assertCount(3, $this->moneyAccounts('USD'));
    }

    public function test_switching_a_currency_off_keeps_its_accounts_and_switching_it_back_reuses_them(): void
    {
        $company = $this->org['company'];
        $owner = $this->actingAs($this->org['owner']);
        $owner->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZAR']]);
        $owner->put("/settings/currencies/companies/{$company->id}", ['codes' => []]);
        $this->assertCount(2, $this->moneyAccounts('ZAR'), 'accounts are never removed');

        $this->moneyAccounts('ZAR')->each->update(['is_active' => false]);
        $owner->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZAR']]);
        $this->assertCount(2, $this->moneyAccounts('ZAR'));
        $this->assertTrue($this->moneyAccounts('ZAR')->every->is_active, 'reactivated, not duplicated');
    }

    public function test_an_existing_account_in_the_currency_means_nothing_is_added(): void
    {
        $company = $this->org['company'];
        \App\Models\Account::create(['company_id' => $company->id, 'code' => '1050', 'name' => 'CBZ ZWG',
            'type' => 'asset', 'subtype' => 'bank', 'currency' => 'ZWG', 'is_active' => true]);

        $this->actingAs($this->org['owner'])->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZWG']]);

        $this->assertSame(['CBZ ZWG'], $this->moneyAccounts('ZWG')->pluck('name')->all());
    }

    /** A deleted account still owns its code, so new currency accounts must skip it. */
    public function test_currency_accounts_skip_codes_held_by_deleted_accounts(): void
    {
        $company = Company::create(['name' => 'Code Co', 'code' => 'CC', 'type' => 'holding', 'currency' => 'USD']);
        $chart = app(\App\Services\ChartOfAccountsService::class);
        $chart->seedDefaultChart($company);
        foreach (['1001', '1002'] as $code) {
            \App\Models\Account::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Old '.$code,
                'type' => 'asset', 'subtype' => 'bank', 'is_active' => true])->delete();
        }

        $company->enableCurrencies('ZAR');
        $added = $chart->ensureCurrencyAccounts($company->fresh());

        $this->assertNotEmpty($added);
        $codes = \App\Models\Account::where('company_id', $company->id)->where('currency', 'ZAR')->pluck('code')->all();
        $this->assertNotContains('1001', $codes);
        $this->assertNotContains('1002', $codes);
    }

    /** A currency still holding money, invoices or split-pay employees can't be switched off. */
    public function test_a_currency_in_use_cannot_be_switched_off(): void
    {
        $company = $this->org['company'];
        $owner = $this->org['owner'];
        $this->actingAs($owner)->put("/settings/currencies/companies/{$company->id}", ['codes' => ['ZWG']]);
        $chart = app(\App\Services\ChartOfAccountsService::class);
        $zwgBank = \App\Models\Account::where('company_id', $company->id)->where('currency', 'ZWG')->where('subtype', 'bank')->firstOrFail();

        // Money in a ZWG account.
        app(\App\Services\JournalService::class)->post($company, '2026-03-01', 'ZWG deposit', [
            ['account_id' => $zwgBank->id, 'debit' => 10, 'credit' => 0, 'currency' => 'ZWG', 'fx_rate' => 26, 'currency_debit' => 260],
            ['account_id' => $chart->find($company, '4000')->id, 'debit' => 0, 'credit' => 10],
        ]);
        $employee = \App\Models\Employee::create(['company_id' => $company->id, 'employee_no' => 'E1', 'first_name' => 'A', 'last_name' => 'B',
            'contract_type' => 'permanent', 'pay_frequency' => 'monthly', 'base_salary' => 100, 'split_currency' => 'ZWG', 'split_percent' => 50]);

        $this->actingAs($owner)->put("/settings/currencies/companies/{$company->id}", ['codes' => []])
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'money is still held in') && str_contains($e, 'paid partly in it'));
        $this->assertSame(['USD', 'ZWG'], $company->fresh()->enabledCurrencyCodes());

        // Once nothing ties the company to ZWG, it can go.
        \App\Models\JournalLine::where('account_id', $zwgBank->id)->delete();
        $employee->update(['split_currency' => null, 'split_percent' => null]);
        $this->actingAs($owner)->put("/settings/currencies/companies/{$company->id}", ['codes' => []])->assertSessionHas('success');
        $this->assertSame(['USD'], $company->fresh()->enabledCurrencyCodes());

        // ...and its accounts take no new transactions.
        $rule = ['id' => [\App\Support\CompanyRules::moneyAccount($company->id)]];
        $usdBank = $chart->findBySubtype($company, 'bank');
        $this->assertFalse(\Illuminate\Support\Facades\Validator::make(['id' => $zwgBank->id], $rule)->passes());
        $this->assertTrue(\Illuminate\Support\Facades\Validator::make(['id' => $usdBank->id], $rule)->passes());
    }

    public function test_an_employee_pay_currency_must_be_one_the_company_uses(): void
    {
        $company = $this->org['company'];
        $employee = \App\Models\Employee::create(['company_id' => $company->id, 'employee_no' => 'E1', 'first_name' => 'A', 'last_name' => 'B',
            'contract_type' => 'permanent', 'pay_frequency' => 'monthly', 'base_salary' => 100]);
        $form = ['first_name' => 'A', 'last_name' => 'B', 'contract_type' => 'permanent', 'pay_frequency' => 'monthly', 'base_salary' => 100];

        $this->actingAs($this->org['owner'])->put("/employees/{$employee->id}", $form + ['pay_currency' => 'EUR'])
            ->assertSessionHasErrors('pay_currency');
        $this->actingAs($this->org['owner'])->put("/employees/{$employee->id}", $form + ['pay_currency' => 'USD'])
            ->assertSessionHasNoErrors();
    }
}
