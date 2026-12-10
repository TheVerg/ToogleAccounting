<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeLoan;
use App\Models\PayrollRun;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Carbon\Carbon;

/**
 * Computes payroll runs from each employee's salary structure and posts
 * the accounting impact on approval:
 *   Dr Salaries expense (gross)
 *   Cr PAYE / Pension / Payroll-deduction liabilities
 *   Cr Bank (net pay)
 * Gross = net + deductions, so the entry always balances.
 */
class PayrollService
{
    public function __construct(
        protected JournalService $journal,
        protected ChartOfAccountsService $chart,
        protected StatutoryPayrollService $statutory,
        protected ExchangeRateService $rates,
    ) {}

    /** Build one employee's pay slip. $onceOff: extra [{kind,code,name,amount}]. */
    public function computeItem(Employee $employee, array $onceOff = [], ?EmployeeAssignment $assignment = null, $payDate = null, ?string $currency = null, ?array $priorSplit = null): array
    {
        $basic = round((float) ($assignment?->base_salary ?? $employee->base_salary), 2);

        $lines = [[
            'kind' => 'earning', 'code' => 'basic', 'name' => 'Basic Salary',
            'amount' => $basic, 'source' => 'recurring',
        ]];

        foreach ($employee->components->where('is_active', true) as $component) {
            $lines[] = [
                'kind' => $component->kind,
                'code' => $component->code,
                'name' => $component->name,
                'amount' => $component->resolve($basic),
                'source' => 'recurring',
            ];
        }

        foreach ($employee->loans ?? [] as $loan) {
            if ($loan->status !== 'active' || (float) $loan->outstanding_balance <= 0) {
                continue;
            }
            $amount = min((float) $loan->repayment_amount, (float) $loan->outstanding_balance);
            if ($amount <= 0) {
                continue;
            }
            $lines[] = [
                'kind' => 'deduction',
                'code' => 'loan_repayment',
                'name' => 'Loan repayment '.$loan->loan_no,
                'amount' => round($amount, 2),
                'source' => 'loan',
                'loan_id' => $loan->id,
            ];
        }

        foreach ($onceOff as $adj) {
            $lines[] = [
                'kind' => in_array($adj['kind'] ?? 'earning', ['earning', 'deduction'], true) ? $adj['kind'] : 'earning',
                'code' => $adj['code'] ?? 'adjustment',
                'name' => $adj['name'],
                'amount' => round((float) $adj['amount'], 2),
                'source' => 'once_off',
            ];
        }

        $currency = strtoupper($currency ?? $employee->pay_currency ?? $employee->company->currency);
        $warnings = [];
        $split = $payDate ? $this->splitTerms($employee, $assignment, $currency, $payDate, $priorSplit, $warnings) : null;

        if ($payDate) {
            $grossBeforeStatutory = round(collect($lines)->where('kind', 'earning')->sum('amount'), 2);
            // A split salary with a USD part has its PAYE worked out on the USD
            // table (ZIMRA: "for salaries with both local and USD currency
            // components use the USD tax tables"). NSSA stays in the run currency.
            $result = $this->statutory->calculate(
                $employee, $grossBeforeStatutory, Carbon::parse($payDate),
                $assignment?->pay_frequency ?? $employee->pay_frequency,
                $currency, $split['tax_table'] ?? null, $split['tax_rate'] ?? 1.0,
            );
            // Statutory lines replace legacy hand-entered lines with the same codes.
            $codes = collect($result['lines'])->pluck('code');
            $lines = collect($lines)->reject(fn ($line) => $line['source'] === 'recurring' && $codes->contains($line['code']))
                ->concat($result['lines'])->concat($result['employerCosts'])->values()->all();
            $warnings = array_merge($warnings, $result['warnings']);
        }

        $earnings = round(collect($lines)->where('kind', 'earning')->sum('amount'), 2);
        $deductions = round(collect($lines)->where('kind', 'deduction')->sum('amount'), 2);
        $employerCosts = round(collect($lines)->where('kind', 'employer_cost')->sum('amount'), 2);
        $net = round($earnings - $deductions, 2);

        if ($split) {
            $split = $this->apportion($split, [
                'gross' => $earnings,
                'net' => $net,
                'paye' => round(collect($lines)->where('code', 'paye')->sum('amount'), 2),
                'aids_levy' => round(collect($lines)->where('code', 'aids_levy')->sum('amount'), 2),
            ]);
        }

        return [
            'employee_id' => $employee->id,
            'employee_name' => $employee->full_name,
            'job_title' => $assignment?->job_title ?? $employee->job_title,
            'currency' => $currency,
            'basic' => $basic,
            'earnings_total' => $earnings,
            'deductions_total' => $deductions,
            'gross' => $earnings,
            'net' => $net,
            'employer_costs_total' => $employerCosts,
            'lines' => $lines,
            'split' => $split,
            '_warnings' => $warnings,
        ];
    }

    /**
     * The terms of an employee's split pay for this run, or null when they are
     * paid wholly in the run currency. Rates are foreign units per one unit of
     * the run (base) currency, as stored under Settings > Exchange rates.
     */
    protected function splitTerms(Employee $employee, ?EmployeeAssignment $assignment, string $currency, $payDate, ?array $priorSplit = null, array &$warnings = []): ?array
    {
        $splitCurrency = strtoupper((string) $employee->split_currency);
        $percent = round((float) $employee->split_percent, 2);
        if ($splitCurrency === '' || $splitCurrency === $currency || $percent <= 0) {
            return null;
        }
        $percent = min($percent, 100.0);

        $company = $assignment?->company ?? $employee->company;
        // The split is set once per employee, but they may also work for a
        // company that does not use that currency: there they are paid wholly
        // in the run currency, and the run says so, rather than failing.
        if (! in_array($splitCurrency, $company->enabledCurrencyCodes(), true)) {
            $warnings[] = "{$employee->full_name} is set to be paid {$percent}% in {$splitCurrency}, which {$company->name} does not use; "
                ."they were paid wholly in {$currency}. Switch {$splitCurrency} on under Settings → Currencies and regenerate to split their pay.";

            return null;
        }

        $date = Carbon::parse($payDate);
        // Recomputing an existing payslip (once-off adjustments at approval)
        // keeps the rates it was generated with, so one run has one rate.
        $reuse = $priorSplit && ($priorSplit['currency'] ?? null) === $splitCurrency;
        try {
            $rate = $reuse ? (float) $priorSplit['rate'] : $this->rates->rateFor($company, $splitCurrency, $date);
            $taxTable = in_array('USD', [$currency, $splitCurrency], true) ? 'USD' : $currency;
            $taxRate = $taxTable === $currency ? 1.0
                : ($reuse && isset($priorSplit['tax_rate']) ? (float) $priorSplit['tax_rate'] : $this->rates->rateFor($company, $taxTable, $date));
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("{$employee->full_name} is paid {$percent}% in {$splitCurrency}: ".$e->getMessage());
        }

        return [
            'currency' => $splitCurrency,
            'percent' => $percent,
            'rate' => $rate,
            'tax_table' => $taxTable,
            'tax_rate' => $taxRate,
        ];
    }

    /**
     * Divide the payslip between the two currencies by the split share. The
     * local part is what remains after the foreign share, so the two always
     * add back to the payslip exactly.
     */
    protected function apportion(array $split, array $totals): array
    {
        $share = $split['percent'] / 100;
        $foreignBase = array_map(fn ($v) => round($v * $share, 2), $totals);
        $local = [];
        foreach ($totals as $key => $value) {
            $local[$key] = round($value - $foreignBase[$key], 2);
        }

        return $split + [
            'local' => $local,
            'foreign_base' => $foreignBase,
            'foreign' => array_map(fn ($v) => round($v * $split['rate'], 2), $foreignBase),
        ];
    }

    /**
     * The money account the split share in $currency is paid from: the one
     * chosen for the run, else the company's first active bank account in that
     * currency (cash only if there is no bank account).
     */
    protected function splitAccount(Company $company, string $currency, ?int $chosenId): Account
    {
        $account = $chosenId
            ? Account::where('company_id', $company->id)->whereKey($chosenId)->first()
            : Account::where('company_id', $company->id)->whereIn('subtype', Account::MONEY_SUBTYPES)
                ->where('is_active', true)->where('currency', $currency)
                // Salaries are paid by transfer: a bank account beats cash on hand.
                ->orderByRaw("CASE WHEN subtype = 'bank' THEN 0 ELSE 1 END")->orderBy('code')->first();

        if (! $account) {
            throw new InvalidArgumentException(
                "There is no {$currency} cash or bank account to pay the {$currency} share of salaries from. "
                ."Enable {$currency} under Settings → Currencies (its accounts are added automatically) or add one in the chart of accounts."
            );
        }
        if (! in_array($account->subtype, Account::MONEY_SUBTYPES, true) || $account->effectiveCurrency() !== $currency) {
            throw new InvalidArgumentException("{$account->name} is not a {$currency} cash or bank account, so it can't pay the {$currency} share of salaries.");
        }

        return $account;
    }

    /** Resolve and remember the paying account for every split currency in the run. */
    protected function resolveSplitAccounts(PayrollRun $run, array $chosen = []): array
    {
        $currencies = $run->items()->get()->pluck('split.currency')->filter()->unique()->values();
        $accounts = [];
        foreach ($currencies as $currency) {
            $accounts[$currency] = $this->splitAccount($run->company, $currency,
                isset($chosen[$currency]) ? (int) $chosen[$currency] : (isset($run->split_accounts[$currency]) ? (int) $run->split_accounts[$currency] : null))->id;
        }
        $run->update(['split_accounts' => $accounts ?: null]);

        return $accounts;
    }

    /** Create a draft run with a pay slip for every active employee. */
    public function generate(Company $company, array $data): PayrollRun
    {
        return DB::transaction(function () use ($company, $data) {
            $assignments = EmployeeAssignment::where('employee_assignments.company_id', $company->id)
                ->where('employee_assignments.is_active', true)
                ->with([
                    'employee.components',
                    'employee.loans' => fn ($query) => $query->where('status', 'active'),
                ])
                ->join('employees', 'employees.id', '=', 'employee_assignments.employee_id')
                ->orderBy('employees.employee_no')
                ->select('employee_assignments.*')
                ->get();

            if ($assignments->isEmpty()) {
                throw new InvalidArgumentException('There are no active employees to pay.');
            }

            $this->assertPayableInBaseCurrency($company, (int) $data['money_account_id']);

            $run = PayrollRun::create([
                'company_id' => $company->id,
                'reference' => $this->nextReference($company),
                'period_from' => $data['period_from'],
                'period_to' => $data['period_to'],
                'pay_date' => $data['pay_date'],
                'money_account_id' => $data['money_account_id'],
                'currency' => $company->currency,
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['user_id'] ?? null,
            ]);

            foreach ($assignments as $assignment) {
                if ($assignment->employee) {
                    $computed = $this->computeItem($assignment->employee, [], $assignment, $data['pay_date'], $company->currency);
                    $warnings = array_merge($warnings ?? [], $computed['_warnings']);
                    unset($computed['_warnings']);
                    $run->items()->create($computed);
                }
            }

            $run->update(['compliance_warnings' => array_values(array_unique($warnings ?? []))]);
            $this->resolveSplitAccounts($run, $data['split_accounts'] ?? []);

            return $this->refreshTotals($run);
        });
    }

    /**
     * Approve a run, apply optional once-off adjustments per employee,
     * recompute, and post the payroll journal entry.
     * $adjustments: [employee_id => [{kind,name,amount,code?}, ...]]
     */
    public function approve(PayrollRun $run, array $adjustments, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $adjustments, $userId) {
            // Re-read under a row lock: two approvals of the same run (a
            // double click, two tabs) must not both post to the ledger.
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->isApproved()) {
                throw new InvalidArgumentException('This payroll run is already approved.');
            }

            if ($adjustments) {
                $run->load('items.employee.components');
                $run->load('items.employee.loans');
                foreach ($run->items as $item) {
                    $extra = $adjustments[$item->employee_id] ?? [];
                    if ($extra && $item->employee) {
                        $assignment = EmployeeAssignment::where('employee_id', $item->employee_id)
                            ->where('company_id', $run->company_id)
                            ->first();
                        $computed = $this->computeItem($item->employee, $extra, $assignment, $run->pay_date, $run->currency, $item->split);
                        unset($computed['_warnings']);
                        $item->update($computed);
                    }
                }
            }

            $run = $this->refreshTotals($run->fresh('items'));
            $this->postJournal($run, $userId);
            $this->recordLoanRepayments($run, $userId);

            $run->update([
                'status' => 'approved',
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);

            return $run->fresh(['items', 'moneyAccount']);
        });
    }

    protected function postJournal(PayrollRun $run, int $userId): void
    {
        $company = $run->company;
        $this->chart->ensurePayrollAccounts($company);
        $this->chart->ensureEmployeeLoanAccount($company);

        // Re-checked at posting, not just at generation: the account's currency
        // may have been changed while the run sat in draft.
        $this->assertPayableInBaseCurrency($company, (int) $run->money_account_id);

        $gross = round((float) $run->total_gross, 2);
        $net = round((float) $run->total_net, 2);
        $employerCosts = round((float) $run->total_employer_costs, 2);
        if ($gross <= 0) {
            throw new InvalidArgumentException('Payroll run has no positive gross pay to post.');
        }

        $salaryExpense = $this->chart->find($company, '5010'); // Salaries & Wages
        $employerExpense = $this->chart->find($company, '5090');

        // Aggregate deductions by target liability account.
        $byAccount = [];
        foreach ($run->items as $item) {
            foreach ($item->lines as $line) {
                if ($line['kind'] !== 'deduction') {
                    continue;
                }
                $account = $this->deductionAccount($company, $line['code']);
                $byAccount[$account->id] = round(($byAccount[$account->id] ?? 0) + (float) $line['amount'], 2);
            }
            foreach ($item->lines as $line) {
                if ($line['kind'] !== 'employer_cost') continue;
                $account = $this->deductionAccount($company, $line['code']);
                $byAccount[$account->id] = round(($byAccount[$account->id] ?? 0) + (float) $line['amount'], 2);
            }
        }

        $lines = [
            ['account_id' => $salaryExpense->id, 'debit' => $gross, 'credit' => 0, 'memo' => 'Gross salaries'],
        ];
        if ($employerCosts > 0) $lines[] = ['account_id' => $employerExpense->id, 'debit' => $employerCosts, 'credit' => 0, 'memo' => 'Employer statutory payroll costs'];
        foreach ($byAccount as $accountId => $amount) {
            if ($amount > 0) {
                $lines[] = ['account_id' => $accountId, 'debit' => 0, 'credit' => $amount];
            }
        }
        // Split pay: the foreign share of net pay leaves the foreign-currency
        // account, and the foreign share of PAYE and AIDS levy is owed to ZIMRA
        // in that currency. Both are carried at the pay-date rate.
        $foreignLines = [];
        $splitAccounts = $this->resolveSplitAccounts($run);
        $baseTaxAccountId = $this->chart->taxAccountFor($company, $company->currency)->id;
        $foreign = [];
        foreach ($run->items as $item) {
            if (empty($item->split)) {
                continue;
            }
            $s = $item->split;
            $key = $s['currency'].'|'.$s['rate'];
            $foreign[$key] ??= ['currency' => $s['currency'], 'rate' => (float) $s['rate'], 'net_base' => 0, 'net' => 0, 'tax_base' => 0, 'tax' => 0];
            $foreign[$key]['net_base'] += (float) $s['foreign_base']['net'];
            $foreign[$key]['net'] += (float) $s['foreign']['net'];
            $foreign[$key]['tax_base'] += (float) $s['foreign_base']['paye'] + (float) $s['foreign_base']['aids_levy'];
            $foreign[$key]['tax'] += (float) $s['foreign']['paye'] + (float) $s['foreign']['aids_levy'];
        }
        foreach ($foreign as $f) {
            $common = ['debit' => 0, 'currency' => $f['currency'], 'fx_rate' => $f['rate'], 'currency_debit' => 0];
            if (round($f['net_base'], 2) > 0) {
                $foreignLines[] = $common + ['account_id' => $splitAccounts[$f['currency']], 'credit' => round($f['net_base'], 2),
                    'currency_credit' => round($f['net'], 2), 'memo' => "Net pay — {$f['currency']} share"];
                $net = round($net - $f['net_base'], 2);
            }
            if (round($f['tax_base'], 2) > 0) {
                $foreignLines[] = $common + ['account_id' => $this->chart->taxAccountFor($company, $f['currency'])->id, 'credit' => round($f['tax_base'], 2),
                    'currency_credit' => round($f['tax'], 2), 'memo' => "PAYE and AIDS levy — {$f['currency']} share"];
                $byAccount[$baseTaxAccountId] = round(($byAccount[$baseTaxAccountId] ?? 0) - $f['tax_base'], 2);
            }
        }
        foreach ($lines as $i => $line) {
            if ($line['account_id'] === $baseTaxAccountId && $line['credit'] > 0) {
                $lines[$i]['credit'] = $byAccount[$baseTaxAccountId];
            }
        }
        $lines = array_values(array_filter($lines, fn ($line) => $line['debit'] > 0 || $line['credit'] > 0));

        if ($net > 0) {
            $lines[] = ['account_id' => $run->money_account_id, 'debit' => 0, 'credit' => $net, 'memo' => 'Net pay'];
        }

        // Stated rather than left to JournalService's default: base-currency
        // legs are at par; split legs already carry their own currency and rate.
        $lines = array_map(fn ($line) => $line + ['currency' => $company->currency, 'fx_rate' => 1], $lines);
        $lines = array_merge($lines, $foreignLines);

        $entry = $this->journal->post(
            $company,
            $run->pay_date->toDateString(),
            'Payroll '.$run->reference,
            $lines,
            $run,
            $run->reference,
            $userId,
        );

        $run->update(['journal_entry_id' => $entry->id]);
    }

    /**
     * Payroll is computed in the company's base currency and the run's main
     * account pays the base share. Split shares are paid from their own
     * currency's account (see splitAccount()), so the main account must be base.
     */
    protected function assertPayableInBaseCurrency(Company $company, int $moneyAccountId): void
    {
        $account = Account::find($moneyAccountId);
        if (! $account) {
            return; // The controller's exists rule already rejects unknown accounts.
        }

        $accountCurrency = $account->effectiveCurrency();
        if ($accountCurrency !== $company->currency) {
            throw new InvalidArgumentException(
                "Payroll is posted in {$company->currency}, but {$account->name} transacts in {$accountCurrency}. "
                ."Choose a {$company->currency} account, or transfer funds first."
            );
        }
    }

    /** Map a deduction component code to its liability account. */
    protected function deductionAccount(Company $company, string $code)
    {
        return match (strtolower($code)) {
            'paye', 'tax', 'paye_tax', 'income_tax', 'aids_levy' => $this->chart->findBySubtype($company, 'tax'),
            'pension', 'nssf', 'napsa', 'nssa_employee', 'nssa_employer', 'nssa_apwcs' => $this->chart->findBySubtype($company, 'pension'),
            'loan', 'loan_repayment', 'employee_loan' => $this->chart->findBySubtype($company, 'employee_loan'),
            default => $this->chart->findBySubtype($company, 'payroll_deduction'),
        };
    }

    protected function recordLoanRepayments(PayrollRun $run, int $userId): void
    {
        foreach ($run->items as $item) {
            foreach ($item->lines as $line) {
                if (($line['code'] ?? null) !== 'loan_repayment' || empty($line['loan_id'])) {
                    continue;
                }

                $loan = EmployeeLoan::whereKey($line['loan_id'])->lockForUpdate()->first();
                if (! $loan || $loan->status !== 'active') {
                    continue;
                }

                $amount = min(round((float) $line['amount'], 2), round((float) $loan->outstanding_balance, 2));
                if ($amount <= 0) {
                    continue;
                }

                $loan->payments()->create([
                    'payroll_run_id' => $run->id,
                    'payroll_item_id' => $item->id,
                    'date' => $run->pay_date->toDateString(),
                    'amount' => $amount,
                    'source' => 'payroll',
                    'reference' => $run->reference,
                    'created_by' => $userId,
                ]);

                $totalRepaid = round((float) $loan->total_repaid + $amount, 2);
                $outstanding = round((float) $loan->principal - $totalRepaid, 2);
                $loan->update([
                    'total_repaid' => $totalRepaid,
                    'outstanding_balance' => max($outstanding, 0),
                    'status' => $outstanding <= 0.005 ? 'settled' : 'active',
                ]);
            }
        }
    }

    protected function refreshTotals(PayrollRun $run): PayrollRun
    {
        $items = $run->items;
        $run->update([
            'total_gross' => round($items->sum('gross'), 2),
            'total_deductions' => round($items->sum('deductions_total'), 2),
            'total_net' => round($items->sum('net'), 2),
            'total_employer_costs' => round($items->sum('employer_costs_total'), 2),
        ]);

        return $run;
    }

    protected function nextReference(Company $company): string
    {
        $seq = PayrollRun::withTrashed()->where('company_id', $company->id)->lockForUpdate()->count() + 1;

        return 'PAY-'.str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
    }
}
