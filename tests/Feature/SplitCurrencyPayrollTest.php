<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\JournalLine;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryRate;
use App\Models\PayrollTaxBand;
use App\Models\User;
use App\Services\ChartOfAccountsService;
use App\Services\Compliance\PayeP2Workspace;
use App\Services\PayrollService;
use App\Services\ReportService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Employees paid partly in a second currency. The salary stays in base
 * currency; tax is worked out once on the whole salary (on the USD table when
 * either currency is USD — ZIMRA's rule) and the payslip is divided by share.
 */
class SplitCurrencyPayrollTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        // USD table: 0–100 nil, 100–500 at 20%, above 500 at 25%; AIDS levy 3%.
        foreach ([[0, 100, 0], [100, 500, .20], [500, null, .25]] as [$lower, $upper, $rate]) {
            PayrollTaxBand::create(['currency' => 'USD', 'frequency' => 'monthly', 'effective_from' => '2026-01-01',
                'lower_bound' => $lower, 'upper_bound' => $upper, 'rate' => $rate,
                'source_url' => 'https://www.zimra.co.zw/', 'is_approved' => true]);
        }
        PayrollStatutoryRate::create(['code' => 'aids_levy', 'effective_from' => '2026-01-01', 'employee_rate' => .03,
            'source_url' => 'https://www.zimra.co.zw/', 'is_approved' => true]);
    }

    protected function company(string $base, string $other): Company
    {
        $company = Company::create(['name' => 'Employer', 'code' => 'EMP', 'type' => 'holding', 'currency' => $base]);
        $chart = app(ChartOfAccountsService::class);
        $chart->seedDefaultChart($company);
        $company->enableCurrencies($other);
        $chart->ensureCurrencyAccounts($company->fresh());

        $this->user = User::factory()->create(['current_company_id' => $company->id]);
        $this->user->companies()->attach($company->id);

        return $company->fresh();
    }

    protected function employee(Company $company, float $salary, string $splitCurrency, float $percent): Employee
    {
        $employee = Employee::create(['company_id' => $company->id, 'employee_no' => 'EMP-1', 'first_name' => 'Tendai', 'last_name' => 'Moyo',
            'contract_type' => 'permanent', 'pay_frequency' => 'monthly', 'base_salary' => $salary,
            'split_currency' => $splitCurrency, 'split_percent' => $percent, 'tax_number' => '123']);
        $employee->assignments()->create(['company_id' => $company->id, 'pay_frequency' => 'monthly', 'base_salary' => $salary, 'is_active' => true]);

        return $employee;
    }

    protected function generate(Company $company): PayrollRun
    {
        return app(PayrollService::class)->generate($company, [
            'period_from' => '2026-03-01', 'period_to' => '2026-03-31', 'pay_date' => '2026-03-31',
            'money_account_id' => app(ChartOfAccountsService::class)->findBySubtype($company, 'bank')->id,
            'user_id' => $this->user->id,
        ]);
    }

    public function test_a_usd_salary_paid_partly_in_zwg_is_divided_by_share(): void
    {
        $company = $this->company('USD', 'ZWG');
        ExchangeRate::create(['date' => '2026-03-01', 'base_currency' => 'USD', 'quote_currency' => 'ZWG', 'rate' => 26]);
        $this->employee($company, 1000, 'ZWG', 40);

        $item = $this->generate($company)->items->first();

        // Whole salary taxed on the USD table: 400 × 20% + 500 × 25% = 205; levy 6.15.
        $this->assertSame(788.85, (float) $item->net);
        $split = $item->split;
        $this->assertSame('USD', $split['tax_table']);
        $this->assertEquals(315.54, $split['foreign_base']['net']);   // 40% of net, in USD
        $this->assertEquals(473.31, $split['local']['net']);          // the rest, so the two add back exactly
        $this->assertEquals(8204.04, $split['foreign']['net']);       // 315.54 × 26 ZWG
        $this->assertEquals(82.0, $split['foreign_base']['paye']);
        $this->assertEquals(2132.0, $split['foreign']['paye']);
    }

    public function test_approval_pays_and_owes_each_share_in_its_own_currency(): void
    {
        $company = $this->company('USD', 'ZWG');
        ExchangeRate::create(['date' => '2026-03-01', 'base_currency' => 'USD', 'quote_currency' => 'ZWG', 'rate' => 26]);
        $this->employee($company, 1000, 'ZWG', 40);

        $run = $this->generate($company);
        $zwgBank = Account::where('company_id', $company->id)->where('currency', 'ZWG')->where('subtype', 'bank')->first();
        $this->assertSame(['ZWG' => $zwgBank->id], $run->split_accounts);

        app(PayrollService::class)->approve($run, [], $this->user->id);
        $run = $run->fresh();
        $lines = JournalLine::where('journal_entry_id', $run->journal_entry_id)->get();

        $this->assertEquals(round($lines->sum('debit'), 2), round($lines->sum('credit'), 2));

        $zwgNet = $lines->firstWhere('account_id', $zwgBank->id);
        $this->assertSame('ZWG', $zwgNet->currency);
        $this->assertEquals(315.54, (float) $zwgNet->credit);
        $this->assertEquals(8204.04, (float) $zwgNet->currency_credit);

        $usdBank = app(ChartOfAccountsService::class)->findBySubtype($company, 'bank');
        $this->assertEquals(473.31, (float) $lines->firstWhere('account_id', $usdBank->id)->credit);

        // PAYE 205 + levy 6.15 = 211.15; 40% (84.46 USD = 2195.96 ZWG) is owed in ZWG.
        $zwgTax = app(ChartOfAccountsService::class)->taxAccountFor($company, 'ZWG');
        $usdTax = app(ChartOfAccountsService::class)->taxAccountFor($company, 'USD');
        $this->assertEquals(2195.96, (float) $lines->firstWhere('account_id', $zwgTax->id)->currency_credit);
        $this->assertEquals(84.46, (float) $lines->firstWhere('account_id', $zwgTax->id)->credit);
        $this->assertEquals(126.69, (float) $lines->firstWhere('account_id', $usdTax->id)->credit);

        $tb = app(ReportService::class)->trialBalance([$company->id], null, '2026-12-31');
        $this->assertSame($tb['total_debit'], $tb['total_credit']);

        // The PAYE return and remittance follow the money: a row per currency.
        $rows = collect(app(PayeP2Workspace::class)->build($company, '2026-03-01', '2026-03-31')['rows'])->keyBy('currency');
        $this->assertEquals(126.69, $rows['USD']['total_tax']);
        $this->assertEquals(2195.96, $rows['ZWG']['total_tax']);
        $this->assertSame(1, $rows['ZWG']['employees']);
    }

    public function test_split_salaries_are_operating_outflows_in_each_currency_cash_flow(): void
    {
        $company = $this->company('USD', 'ZWG');
        ExchangeRate::create(['date' => '2026-03-01', 'base_currency' => 'USD', 'quote_currency' => 'ZWG', 'rate' => 26]);
        $this->employee($company, 1000, 'ZWG', 40);
        app(PayrollService::class)->approve($this->generate($company), [], $this->user->id);

        $zwg = app(ReportService::class)->cashFlow([$company->id], '2026-03-01', '2026-03-31', 'ZWG');
        $usd = app(ReportService::class)->cashFlow([$company->id], '2026-03-01', '2026-03-31', 'USD');

        // Paid out in both currencies at once: salaries, not a currency exchange.
        $this->assertEquals(8204.04, $zwg['sections']['operating']['outflows']);
        $this->assertEquals(0.0, $zwg['sections']['conversions']['outflows']);
        $this->assertEquals(473.31, $usd['sections']['operating']['outflows']);
    }

    /** NSSA keeps its own currency's rate and ceiling; only PAYE moves to the USD table. */
    public function test_nssa_on_a_split_salary_stays_in_the_run_currency(): void
    {
        $company = $this->company('ZWG', 'USD');
        ExchangeRate::create(['date' => '2026-03-01', 'base_currency' => 'ZWG', 'quote_currency' => 'USD', 'rate' => 0.04]);
        PayrollStatutoryRate::create(['code' => 'nssa_pobs', 'currency' => 'ZWG', 'effective_from' => '2026-01-01',
            'employee_rate' => .045, 'employer_rate' => .045, 'ceiling' => 18000,
            'source_url' => 'https://www.nssa.org.zw/', 'is_approved' => true]);
        $employee = $this->employee($company, 50000, 'USD', 40);
        $employee->update(['nssa_registered' => true]);

        $item = $this->generate($company)->items->first();
        $line = fn ($code) => (float) collect($item->lines)->firstWhere('code', $code)['amount'];

        // NSSA as if unsplit: 4.5% of the ZWG 18,000 ceiling.
        $this->assertSame(810.0, $line('nssa_employee'));
        // PAYE on (50,000 - 810) ZWG = 1,967.60 USD: 80 + 1,467.60 x 25% = 446.90 USD = 11,172.50 ZWG.
        $this->assertSame(11172.5, $line('paye'));
        $this->assertEmpty($item->run->compliance_warnings);
    }

    public function test_an_employee_paid_wholly_in_the_second_currency_keeps_nssa_on_the_p2(): void
    {
        $company = $this->company('ZWG', 'USD');
        ExchangeRate::create(['date' => '2026-03-01', 'base_currency' => 'ZWG', 'quote_currency' => 'USD', 'rate' => 0.04]);
        PayrollStatutoryRate::create(['code' => 'nssa_pobs', 'currency' => 'ZWG', 'effective_from' => '2026-01-01',
            'employee_rate' => .045, 'employer_rate' => .045, 'ceiling' => 18000,
            'source_url' => 'https://www.nssa.org.zw/', 'is_approved' => true]);
        $employee = $this->employee($company, 25000, 'USD', 100);
        $employee->update(['nssa_registered' => true]);
        app(PayrollService::class)->approve($this->generate($company), [], $this->user->id);

        $p2 = app(PayeP2Workspace::class)->build($company, '2026-03-01', '2026-03-31');
        $rows = collect($p2['rows'])->keyBy('currency');
        $this->assertEquals(810.0, $rows['ZWG']['nssa_employee']);
        $this->assertGreaterThan(0, $rows['USD']['total_tax']);

        // Each currency has its own total; nothing is added across currencies.
        $totals = collect($p2['summary'])->filter(fn ($s) => str_starts_with($s['label'], 'Total remittable'));
        $this->assertSame(['ZWG', 'USD'], $totals->pluck('currency')->sort()->reverse()->values()->all());
    }

    public function test_a_zwg_salary_with_a_usd_part_is_taxed_on_the_usd_table(): void
    {
        $company = $this->company('ZWG', 'USD');
        // 0.04 USD per ZWG, i.e. 25 ZWG to the dollar. There is no ZWG tax table at all.
        ExchangeRate::create(['date' => '2026-03-01', 'base_currency' => 'ZWG', 'quote_currency' => 'USD', 'rate' => 0.04]);
        $this->employee($company, 25000, 'USD', 30);

        $item = $this->generate($company)->items->first();
        $paye = (float) collect($item->lines)->firstWhere('code', 'paye')['amount'];

        // 25,000 ZWG = 1,000 USD → PAYE 205 USD → back to 5,125 ZWG.
        $this->assertSame(5125.0, $paye);
        $this->assertSame('USD', $item->split['tax_table']);
        $this->assertEquals(61.5, $item->split['foreign']['paye']); // 30% of 5,125 ZWG = 1,537.50 ZWG = 61.50 USD
        $this->assertEmpty($item->run->compliance_warnings);
    }

    public function test_a_missing_rate_stops_the_run_and_names_the_employee(): void
    {
        $company = $this->company('USD', 'ZWG');
        $this->employee($company, 1000, 'ZWG', 40);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tendai Moyo is paid 40% in ZWG');
        $this->generate($company);
    }

    public function test_an_employee_without_a_split_is_unchanged(): void
    {
        $company = $this->company('USD', 'ZWG');
        $employee = $this->employee($company, 1000, 'ZWG', 40);
        $employee->update(['split_currency' => null, 'split_percent' => null]);

        $run = $this->generate($company);
        $this->assertNull($run->items->first()->split);
        $this->assertNull($run->split_accounts);
        $this->assertSame([['currency' => 'USD', 'gross' => 1000.0, 'net' => 788.85, 'paye' => 205.0, 'aids_levy' => 6.15]], $run->items->first()->portions());
    }

    /** Paid in a company that doesn't use the split currency: paid wholly there, with a warning, not a failed run. */
    public function test_a_company_without_the_split_currency_pays_in_full_and_says_so(): void
    {
        $company = $this->company('USD', 'ZWG');
        $other = Company::create(['name' => 'Second Co', 'code' => 'SC', 'type' => 'subsidiary', 'currency' => 'USD']);
        app(ChartOfAccountsService::class)->seedDefaultChart($other);
        $employee = $this->employee($company, 1000, 'ZWG', 40);
        $employee->assignments()->create(['company_id' => $other->id, 'pay_frequency' => 'monthly', 'base_salary' => 500, 'is_active' => true]);

        $run = $this->generate($other);

        $this->assertNull($run->items->first()->split);
        $this->assertSame(500.0, (float) $run->items->first()->gross);
        $this->assertStringContainsString('does not use', implode(' ', $run->compliance_warnings));
    }

    /** Recomputing a payslip at approval keeps the rate it was generated with. */
    public function test_adjustments_at_approval_keep_the_generation_rate(): void
    {
        $company = $this->company('USD', 'ZWG');
        ExchangeRate::create(['date' => '2026-03-01', 'base_currency' => 'USD', 'quote_currency' => 'ZWG', 'rate' => 26]);
        $employee = $this->employee($company, 1000, 'ZWG', 40);
        $run = $this->generate($company);

        ExchangeRate::create(['date' => '2026-03-31', 'base_currency' => 'USD', 'quote_currency' => 'ZWG', 'rate' => 30]);
        app(PayrollService::class)->approve($run, [$employee->id => [['kind' => 'earning', 'name' => 'Bonus', 'amount' => 100]]], $this->user->id);

        $item = $run->fresh('items')->items->first();
        $this->assertSame(1100.0, (float) $item->gross);
        $this->assertEquals(26, $item->split['rate']);
    }
}
