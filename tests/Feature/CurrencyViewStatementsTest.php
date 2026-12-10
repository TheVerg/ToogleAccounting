<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ExchangeRate;
use App\Models\FinancialStatement;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\ChartOfAccountsService;
use App\Services\FxRevaluationService;
use App\Services\ReportService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Currency views: the trial balance, P&L and balance sheet shown as one
 * currency's own books, at transaction amounts and unconverted. The
 * official base-currency statements are unchanged.
 */
class CurrencyViewStatementsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $user;

    protected Account $usdBank;

    protected Account $zwgBank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $chart = app(ChartOfAccountsService::class);

        $this->company = Company::create(['name' => 'Zim Co', 'code' => 'Z', 'type' => 'holding', 'currency' => 'USD']);
        $chart->seedDefaultChart($this->company);

        $this->usdBank = $chart->findBySubtype($this->company, 'bank');
        $this->zwgBank = Account::create([
            'company_id' => $this->company->id, 'code' => '1011', 'name' => 'CBZ ZWG Account',
            'type' => 'asset', 'subtype' => 'bank', 'currency' => 'ZWG', 'is_active' => true,
            'statement_group' => 'Current Assets', 'statement_line' => 'Cash and cash equivalents',
        ]);

        $this->user = User::factory()->create(['current_company_id' => $this->company->id]);
        setPermissionsTeamId($this->company->id);
        $this->user->assignRole('holding-admin');
        $this->user->companies()->attach($this->company->id);
    }

    protected function rate(string $date, float $rate): void
    {
        ExchangeRate::create(['date' => $date, 'base_currency' => 'USD', 'quote_currency' => 'ZWG', 'rate' => $rate]);
    }

    protected function issueZwgInvoice(float $amount, string $date): Invoice
    {
        $client = Contact::firstOrCreate(['company_id' => $this->company->id, 'name' => 'Client'], ['type' => 'customer']);
        $invoice = Invoice::create([
            'company_id' => $this->company->id, 'contact_id' => $client->id,
            'invoice_no' => 'INV-'.uniqid(), 'issue_date' => $date, 'status' => 'draft',
            'subtotal' => $amount, 'tax_amount' => 0, 'total' => $amount, 'currency' => 'ZWG',
        ]);
        $invoice->items()->create([
            'account_id' => app(ChartOfAccountsService::class)->find($this->company, '4000')->id,
            'description' => 'Work', 'quantity' => 1, 'unit_price' => $amount, 'amount' => $amount,
        ]);

        return app(AccountingService::class)->issueInvoice($invoice->fresh(['items', 'contact', 'company']), $this->user->id);
    }

    protected function rows(array $tb): \Illuminate\Support\Collection
    {
        return collect($tb['rows'])->keyBy(fn ($r) => $r['code'] ?: $r['name']);
    }

    public function test_a_currency_view_shows_transaction_amounts_and_no_fx_while_official_is_unchanged(): void
    {
        $this->rate('2026-01-01', 27);
        $invoice = $this->issueZwgInvoice(27000, '2026-01-05');
        $this->rate('2026-02-01', 30); // settled at a weaker rate: realised loss of $100
        app(AccountingService::class)->recordInvoicePayment($invoice->fresh('company'), [
            'date' => '2026-02-05', 'amount' => 27000, 'deposit_account_id' => $this->zwgBank->id,
        ], $this->user->id);

        $reports = app(ReportService::class);
        $ids = [$this->company->id];

        // Official: base currency, includes the realised FX loss.
        $official = $reports->profitLoss($ids, '2026-01-01', '2026-12-31');
        $this->assertSame(1000.0, $official['total_income']);
        $this->assertSame(100.0, $official['total_expenses']);
        $this->assertNull($official['currency']);

        // ZWG's own books: ZWG 27,000 earned, no FX (it only exists after conversion).
        $zwg = $reports->profitLoss($ids, '2026-01-01', '2026-12-31', null, 'ZWG');
        $this->assertSame('ZWG', $zwg['currency']);
        $this->assertSame(27000.0, $zwg['total_income']);
        $this->assertSame(0.0, $zwg['total_expenses']);

        $tb = $reports->trialBalance($ids, null, '2026-12-31', 'ZWG');
        $this->assertSame($tb['total_debit'], $tb['total_credit']);
        $this->assertSame(0.0, $tb['conversions']);
        $this->assertSame(27000.0, $this->rows($tb)['1011']['debit']);

        $bs = $reports->balanceSheet($ids, '2026-12-31', null, 'ZWG');
        $this->assertTrue($bs['balanced']);
        $this->assertSame(27000.0, $bs['total_assets']);
    }

    public function test_a_cross_currency_transfer_balances_each_currency_through_conversions(): void
    {
        $acc = app(AccountingService::class);
        $this->rate('2026-01-01', 25);
        $acc->recordEquityTransaction($this->company, [
            'type' => 'contribution', 'date' => '2026-01-02', 'owner_name' => 'Owner',
            'amount' => 1000, 'money_account_id' => $this->usdBank->id,
        ], $this->user->id);
        $acc->recordPayment($this->company, [
            'kind' => 'transfer', 'date' => '2026-01-10', 'amount' => 100,
            'from_account_id' => $this->usdBank->id, 'to_account_id' => $this->zwgBank->id, 'to_amount' => 2400,
        ], $this->user->id);

        $reports = app(ReportService::class);
        $ids = [$this->company->id];

        $usd = $reports->trialBalance($ids, null, '2026-12-31', 'USD');
        $this->assertSame($usd['total_debit'], $usd['total_credit']);
        $this->assertSame(-100.0, $usd['conversions']); // $100 left USD
        $this->assertSame(100.0, $this->rows($usd)[ReportService::CONVERSIONS_LABEL]['debit']);

        $zwg = $reports->trialBalance($ids, null, '2026-12-31', 'ZWG');
        $this->assertSame($zwg['total_debit'], $zwg['total_credit']);
        $this->assertSame(2400.0, $zwg['conversions']); // ZWG 2,400 arrived
        $this->assertSame(2400.0, $this->rows($zwg)[ReportService::CONVERSIONS_LABEL]['credit']);
        $this->assertSame(2400.0, $this->rows($zwg)['1011']['debit']);

        foreach (['USD', 'ZWG'] as $currency) {
            $this->assertTrue($reports->balanceSheet($ids, '2026-12-31', null, $currency)['balanced'], "{$currency} sheet");
        }

        // The official statement still balances in base and keeps its FX loss.
        $official = $reports->trialBalance($ids, null, '2026-12-31');
        $this->assertSame($official['total_debit'], $official['total_credit']);
        $this->assertSame(0.0, $official['conversions']);
    }

    public function test_month_end_revaluation_does_not_move_a_currency_view(): void
    {
        $acc = app(AccountingService::class);
        $this->rate('2026-01-01', 25);
        $acc->recordEquityTransaction($this->company, [
            'type' => 'contribution', 'date' => '2026-01-02', 'owner_name' => 'Owner',
            'amount' => 25000, 'money_account_id' => $this->zwgBank->id,
        ], $this->user->id);

        $this->rate('2026-01-31', 30);
        app(FxRevaluationService::class)->revalueAtClose($this->company, Carbon::parse('2026-01-31'), $this->user->id);

        $reports = app(ReportService::class);
        $zwg = $reports->balanceSheet([$this->company->id], '2026-01-31', null, 'ZWG');
        $this->assertSame(25000.0, $zwg['total_assets']);
        $this->assertTrue($zwg['balanced']);
    }

    public function test_official_and_currency_view_statements_are_registered_and_approved_side_by_side(): void
    {
        $this->rate('2026-01-01', 25);
        app(AccountingService::class)->recordEquityTransaction($this->company, [
            'type' => 'contribution', 'date' => '2026-01-02', 'owner_name' => 'Owner',
            'amount' => 25000, 'money_account_id' => $this->zwgBank->id,
        ], $this->user->id);

        foreach (['', 'ZWG'] as $currency) {
            $this->actingAs($this->user)->post('/statements/register', [
                'type' => 'balance-sheet', 'scope' => 'current', 'currency' => $currency, 'to' => '2026-06-30',
            ])->assertSessionHasNoErrors();
        }
        [$official, $zwg] = FinancialStatement::orderBy('id')->get()->all();

        $this->assertStringNotContainsString('transactions only', $official->scope_label);
        $this->assertStringContainsString('ZWG transactions only', $zwg->scope_label);
        $this->assertContains(25000, collect($zwg->lines)->firstWhere('name', 'TOTAL ASSETS')['values']);
        $this->assertContains(1000, collect($official->lines)->firstWhere('name', 'TOTAL ASSETS')['values']);

        $reviewer = User::factory()->create(['current_company_id' => $this->company->id]);
        $reviewer->assignRole('holding-admin');
        $reviewer->companies()->attach($this->company->id);
        foreach ([$official, $zwg] as $statement) {
            $this->actingAs($reviewer)->post("/statements/register/{$statement->id}/approve")->assertSessionHas('success');
        }
    }

    public function test_currency_views_are_refused_for_other_types_and_unused_currencies(): void
    {
        $this->rate('2026-01-01', 25);
        app(AccountingService::class)->recordEquityTransaction($this->company, [
            'type' => 'contribution', 'date' => '2026-01-02', 'owner_name' => 'Owner',
            'amount' => 25000, 'money_account_id' => $this->zwgBank->id,
        ], $this->user->id);

        $this->actingAs($this->user)->post('/statements/register', [
            'type' => 'tax-summary', 'scope' => 'current', 'currency' => 'ZWG', 'to' => '2026-06-30',
        ])->assertSessionHasErrors('currency');

        $this->actingAs($this->user)->post('/statements/register', [
            'type' => 'balance-sheet', 'scope' => 'current', 'currency' => 'EUR', 'to' => '2026-06-30',
        ])->assertSessionHasErrors('currency');

        $this->assertSame(0, FinancialStatement::count());
    }

    protected function issueUsdInvoice(float $amount, string $date): Invoice
    {
        $client = Contact::firstOrCreate(['company_id' => $this->company->id, 'name' => 'Client'], ['type' => 'customer']);
        $invoice = Invoice::create([
            'company_id' => $this->company->id, 'contact_id' => $client->id,
            'invoice_no' => 'INV-'.uniqid(), 'issue_date' => $date, 'status' => 'draft',
            'subtotal' => $amount, 'tax_amount' => 0, 'total' => $amount, 'currency' => 'USD',
        ]);
        $invoice->items()->create([
            'account_id' => app(ChartOfAccountsService::class)->find($this->company, '4000')->id,
            'description' => 'Work', 'quantity' => 1, 'unit_price' => $amount, 'amount' => $amount,
        ]);

        return app(AccountingService::class)->issueInvoice($invoice->fresh(['items', 'contact', 'company']), $this->user->id);
    }

    /** USD 500 and ZWG 27,000 (= USD 1,000) of sales; the ZWG side settles at a $100 FX loss. */
    protected function mixedCurrencyYear(): void
    {
        $this->rate('2026-01-01', 27);
        $this->issueUsdInvoice(500, '2026-01-04');
        $invoice = $this->issueZwgInvoice(27000, '2026-01-05');
        $this->rate('2026-02-01', 30);
        app(AccountingService::class)->recordInvoicePayment($invoice->fresh('company'), [
            'date' => '2026-02-05', 'amount' => 27000, 'deposit_account_id' => $this->zwgBank->id,
        ], $this->user->id);
    }

    public function test_the_side_by_side_pl_has_a_column_per_currency_and_the_official_total(): void
    {
        $this->mixedCurrencyYear();

        $r = app(ReportService::class)->profitLossByCurrency([$this->company->id], '2026-01-01', '2026-12-31', $this->company);

        $this->assertSame(['USD', 'ZWG'], $r['currencies']);
        $this->assertSame(['USD' => 500.0, 'ZWG' => 27000.0, 'total' => 1500.0], $r['total_income']);
        // The FX loss exists only after conversion, so only in the total.
        $this->assertSame(['USD' => 0.0, 'ZWG' => 0.0, 'total' => 100.0], $r['total_expenses']);
        $this->assertSame(['USD' => 500.0, 'ZWG' => 27000.0, 'total' => 1400.0], $r['net_profit']);
        // The total column is exactly the official P&L.
        $this->assertSame(
            app(ReportService::class)->profitLoss([$this->company->id], '2026-01-01', '2026-12-31')['net_profit'],
            $r['net_profit']['total'],
        );
    }

    public function test_a_side_by_side_pl_can_be_generated_and_exported(): void
    {
        $this->mixedCurrencyYear();

        $this->actingAs($this->user)->post('/statements/register', [
            'type' => 'profit-loss', 'scope' => 'current', 'layout' => 'by_currency',
            'from' => '2026-01-01', 'to' => '2026-12-31',
        ])->assertSessionHasNoErrors();

        $statement = FinancialStatement::latest('id')->firstOrFail();
        $this->assertSame(['USD', 'ZWG', 'Total (USD)'], $statement->columns);
        $this->assertStringContainsString('by currency', $statement->scope_label);

        $lines = collect($statement->lines);
        $sales = $lines->firstWhere('code', '4000');
        $this->assertEquals([500, 27000, 1500], $sales['values']);
        $fx = $lines->firstWhere('code', '5960');
        $this->assertEquals(['', '', 100], $fx['values'], 'blank in the currency columns, in the total only');
        $this->assertEquals([500, 27000, 1400], $lines->firstWhere('line_type', 'total')['values']);
        $this->assertEquals([0, 0, 0], $lines->firstWhere('line_type', 'check')['values']);

        $this->actingAs($this->user)->get("/statements/register/{$statement->id}/export?format=pdf")->assertOk();
        $csv = $this->actingAs($this->user)->get("/statements/register/{$statement->id}/export?format=csv")->getContent();
        $this->assertStringStartsWith('Code,Item,USD,ZWG,Total (USD)', $csv);
    }

    public function test_side_by_side_is_refused_for_statements_that_do_not_support_it_or_with_one_currency(): void
    {
        $this->mixedCurrencyYear();

        $this->actingAs($this->user)->post('/statements/register', [
            'type' => 'balance-sheet', 'scope' => 'current', 'layout' => 'by_currency', 'to' => '2026-12-31',
        ])->assertSessionHasErrors('layout');
        $this->actingAs($this->user)->post('/statements/register', [
            'type' => 'profit-loss', 'scope' => 'current', 'layout' => 'by_currency', 'currency' => 'ZWG', 'to' => '2026-12-31',
        ])->assertSessionHasErrors('layout');
    }

    public function test_a_side_by_side_trial_balance_has_a_debit_credit_pair_per_currency(): void
    {
        $this->mixedCurrencyYear();

        $this->actingAs($this->user)->post('/statements/register', [
            'type' => 'trial-balance', 'scope' => 'current', 'layout' => 'by_currency',
            'from' => '2026-01-01', 'to' => '2026-12-31',
        ])->assertSessionHasNoErrors();

        $statement = FinancialStatement::latest('id')->firstOrFail();
        $this->assertSame(['USD Dr', 'USD Cr', 'ZWG Dr', 'ZWG Cr', 'Total (USD) Dr', 'Total (USD) Cr'], $statement->columns);

        $lines = collect($statement->lines);
        // The ZWG bank: ZWG 27,000 in its own books, USD 900 at the payment-date rate.
        $this->assertEquals(['', '', 27000, '', 900, ''], $lines->firstWhere('code', '1011')['values']);
        // Sales: USD 500 and ZWG 27,000 in their own columns, USD 1,500 officially.
        $this->assertEquals(['', 500, '', 27000, '', 1500], $lines->firstWhere('code', '4000')['values']);
        // The realised FX loss only exists in the base.
        $this->assertEquals(['', '', '', '', 100, ''], $lines->firstWhere('code', '5960')['values']);
        // Every currency balances on its own, and so does the official total.
        $this->assertEquals([500, 500, 27000, 27000, 1500, 1500], $lines->firstWhere('name', 'TOTAL')['values']);
        $this->assertEquals([0, '', 0, '', 0, ''], $lines->firstWhere('line_type', 'check')['values']);
    }

    public function test_the_side_by_side_trial_balance_total_equals_the_official_trial_balance(): void
    {
        $this->mixedCurrencyYear();
        $reports = app(ReportService::class);
        $ids = [$this->company->id];

        $byCurrency = $reports->trialBalanceByCurrency($ids, null, '2026-12-31', $this->company);
        $official = $reports->trialBalance($ids, null, '2026-12-31');

        $this->assertSame($official['total_debit'], $byCurrency['totals']['total']['debit']);
        $this->assertSame($official['total_credit'], $byCurrency['totals']['total']['credit']);
        foreach ($official['rows'] as $row) {
            $match = collect($byCurrency['rows'])->firstWhere('code', $row['code']);
            $this->assertEquals(['debit' => $row['debit'], 'credit' => $row['credit']], $match['amounts']['total'], $row['code']);
        }
    }

    public function test_currency_exposure_shows_the_position_per_currency_and_the_unrecognised_loss(): void
    {
        $this->rate('2026-01-01', 27);
        $this->issueUsdInvoice(500, '2026-01-04');
        $this->issueZwgInvoice(27000, '2026-01-05');   // booked at USD 1,000
        $this->rate('2026-01-20', 30);                   // ZWG weakens: now worth USD 900

        $this->actingAs($this->user)->get('/statements/currency-exposure?as_of=2026-01-31')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/CurrencyExposure')
                ->where('report.rows.0.currency', 'USD')
                ->where('report.rows.0.receivables', 500)
                ->where('report.rows.0.unrecognised', 0)
                ->where('report.rows.1.currency', 'ZWG')
                ->where('report.rows.1.receivables', 27000)
                ->where('report.rows.1.net', 27000)
                ->where('report.rows.1.book_value', 1000)
                ->where('report.rows.1.value_at_rate', 900)
                ->where('report.rows.1.unrecognised', -100)
                ->where('report.totals.book_value', 1500)
                ->where('report.totals.unrecognised', -100));
    }

    public function test_once_settled_the_loss_is_recognised_and_the_cash_is_carried_at_the_rate(): void
    {
        $this->mixedCurrencyYear();   // ZWG 27,000 received into the ZWG bank at 30 (USD 900)

        $r = app(ReportService::class)->currencyExposure([$this->company->id], '2026-02-28', $this->company);
        $zwg = collect($r['rows'])->firstWhere('currency', 'ZWG');

        $this->assertSame(27000.0, $zwg['cash']);
        $this->assertSame(0.0, $zwg['receivables']);
        $this->assertSame(900.0, $zwg['book_value']);
        $this->assertSame(0.0, $zwg['unrecognised'], 'the $100 loss is already in the books');
    }

    public function test_currency_exposure_flags_a_missing_rate_instead_of_failing(): void
    {
        $this->rate('2026-01-01', 27);
        $this->issueZwgInvoice(27000, '2026-01-05');

        $r = app(ReportService::class)->currencyExposure([$this->company->id], '2025-12-31', $this->company);
        $this->assertSame([], $r['rows'], 'nothing existed yet');

        \App\Models\ExchangeRate::query()->delete();
        $r = app(ReportService::class)->currencyExposure([$this->company->id], '2026-01-31', $this->company);
        $zwg = collect($r['rows'])->firstWhere('currency', 'ZWG');
        $this->assertNull($zwg['rate']);
        $this->assertNull($zwg['unrecognised']);
        $this->assertNull($r['totals']['value_at_rate']);
    }

    public function test_a_currency_view_of_the_cash_flow_shows_conversions_separately(): void
    {
        $acc = app(AccountingService::class);
        $this->rate('2026-01-01', 25);
        $acc->recordEquityTransaction($this->company, [
            'type' => 'contribution', 'date' => '2026-01-02', 'owner_name' => 'Owner',
            'amount' => 1000, 'money_account_id' => $this->usdBank->id,
        ], $this->user->id);
        // Buy ZWG 2,400 with USD 100 at the bank.
        $acc->recordPayment($this->company, [
            'kind' => 'transfer', 'date' => '2026-01-10', 'amount' => 100,
            'from_account_id' => $this->usdBank->id, 'to_account_id' => $this->zwgBank->id, 'to_amount' => 2400,
        ], $this->user->id);
        // Collect a ZWG 5,000 invoice into the ZWG bank.
        $invoice = $this->issueZwgInvoice(5000, '2026-01-12');
        $acc->recordInvoicePayment($invoice->fresh('company'), [
            'date' => '2026-01-15', 'amount' => 5000, 'deposit_account_id' => $this->zwgBank->id,
        ], $this->user->id);

        $reports = app(ReportService::class);
        $zwg = $reports->cashFlow([$this->company->id], '2026-01-01', '2026-01-31', 'ZWG');
        $this->assertSame('ZWG', $zwg['currency']);
        $this->assertSame(5000.0, $zwg['sections']['operating']['inflows'], 'the customer receipt');
        $this->assertSame(2400.0, $zwg['sections']['conversions']['inflows'], 'ZWG bought with USD');
        $this->assertSame(0.0, $zwg['sections']['financing']['inflows'], 'the owner put in USD, not ZWG');
        $this->assertSame(7400.0, $zwg['closing_balance']);

        $usd = $reports->cashFlow([$this->company->id], '2026-01-01', '2026-01-31', 'USD');
        $this->assertSame(1000.0, $usd['sections']['financing']['inflows']);
        $this->assertSame(100.0, $usd['sections']['conversions']['outflows'], 'USD spent buying ZWG');
        $this->assertSame(900.0, $usd['closing_balance']);

        // The official cash flow has no conversions section and is unchanged.
        $this->assertArrayNotHasKey('conversions', $reports->cashFlow([$this->company->id], '2026-01-01', '2026-01-31')['sections']);

        // And it can be generated as a statement.
        $this->actingAs($this->user)->post('/statements/register', [
            'type' => 'cash-flow', 'scope' => 'current', 'currency' => 'ZWG', 'from' => '2026-01-01', 'to' => '2026-01-31',
        ])->assertSessionHasNoErrors();
        $lines = collect(FinancialStatement::latest('id')->firstOrFail()->lines);
        $this->assertEquals([2400, 0, 2400], $lines->firstWhere('name', 'Currency conversions')['values']);
    }

    /**
     * In a consolidated view two companies can carry the same account code,
     * even under different names. The side-by-side layouts must add them, as
     * the official statements do, not let one overwrite the other.
     */
    public function test_side_by_side_layouts_add_accounts_that_share_a_code_across_companies(): void
    {
        $chart = app(ChartOfAccountsService::class);
        $sub = Company::create(['name' => 'Sub Co', 'code' => 'S', 'type' => 'subsidiary', 'currency' => 'USD', 'parent_id' => $this->company->id]);
        $chart->seedDefaultChart($sub);
        $chart->find($sub, '4000')->update(['name' => 'Revenue']);

        $journal = app(\App\Services\JournalService::class);
        foreach ([[$this->company, 100.0], [$sub, 40.0]] as [$company, $amount]) {
            $journal->post($company, '2026-03-10', 'Cash sale', [
                ['account_id' => $chart->findBySubtype($company, 'bank')->id, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $chart->find($company, '4000')->id, 'debit' => 0, 'credit' => $amount],
            ]);
        }

        $ids = [$this->company->id, $sub->id];
        $reports = app(ReportService::class);

        $tb = $reports->trialBalanceByCurrency($ids, null, '2026-12-31', $this->company);
        $sales = collect($tb['rows'])->firstWhere('code', '4000');
        $this->assertEquals(140.0, $sales['amounts']['USD']['credit']);
        $this->assertEquals(140.0, $sales['amounts']['total']['credit']);
        $this->assertEquals($tb['totals']['USD']['debit'], $tb['totals']['USD']['credit']);

        $pl = $reports->profitLossByCurrency($ids, '2026-01-01', '2026-12-31', $this->company);
        $income = collect($pl['income'] ?? $pl['rows'] ?? [])->firstWhere('code', '4000');
        $this->assertEquals(140.0, $income['amounts']['total']);
    }
}
