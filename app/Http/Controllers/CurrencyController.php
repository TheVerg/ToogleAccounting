<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Currency;
use App\Services\ChartOfAccountsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Currency configuration. The register is shared and seeded; the platform
 * admin can add to it or switch entries off. An organisation's owner picks,
 * per company, which register currencies that company transacts in. Those
 * choices drive every currency picker, the VAT return rows and the rates
 * the company records.
 */
class CurrencyController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $register = Currency::orderBy('code')->get(['id', 'code', 'name', 'symbol', 'decimal_places', 'is_active']);

        return Inertia::render('Settings/Currencies', [
            'register' => $register,
            'companies' => Company::with('currencies:id,code')->orderBy('name')->get(['id', 'name', 'code', 'currency'])
                ->map(fn (Company $c) => [
                    'id' => $c->id, 'name' => $c->name, 'code' => $c->code, 'base' => $c->currency,
                    'enabled' => $c->enabledCurrencyCodes(),
                ]),
            'canManage' => $this->canManage($request),
            'isPlatformAdmin' => (bool) $user->is_platform_admin,
        ]);
    }

    /** Set which currencies one company uses. The base currency always stays on. */
    public function updateCompany(Request $request, Company $company, ChartOfAccountsService $chart): RedirectResponse
    {
        abort_unless($this->canManage($request), 403);

        $data = $request->validate([
            'codes' => ['array'],
            'codes.*' => ['string', Rule::in(Currency::activeCodes())],
        ]);

        $before = $company->enabledCurrencyCodes();
        $codes = collect($data['codes'] ?? [])->map(fn ($c) => strtoupper($c))->push($company->currency)->unique();

        // A currency still in use can't be switched off: its rates could no
        // longer be entered, so its balances could not be revalued or settled.
        $problems = [];
        foreach (array_diff($before, $codes->all()) as $code) {
            foreach ($this->usesOf($company, $code) as $use) {
                $problems[] = "{$code}: {$use}";
            }
        }
        if ($problems) {
            return back()->with('error', "Can't switch off a currency {$company->name} still uses — "
                .implode('; ', $problems).'. Settle or move these first.');
        }
        // Inactive register entries stay attached (they are hidden, not removed).
        $inactive = $company->currencies()->where('is_active', false)->pluck('currencies.id');
        $company->currencies()->sync(Currency::whereIn('code', $codes)->pluck('id')->merge($inactive)->unique()->all());
        $company->unsetRelation('currencies');
        $after = $company->enabledCurrencyCodes();

        if ($before !== $after) {
            AuditLog::record('currencies_changed', $company, ['currencies' => ['old' => $before, 'new' => $after]]);
        }

        // Each currency gets its own cash and bank accounts in the chart.
        $accounts = $chart->ensureCurrencyAccounts($company);

        return back()->with('success', $company->name.' now uses '.implode(', ', $after).'.'
            .($accounts ? ' Added to the chart of accounts: '.implode(', ', $accounts).'.' : ''));
    }

    /** Platform admin: add a currency to the shared register. */
    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->is_platform_admin, 403);
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'size:3', 'alpha', 'unique:currencies,code'],
            'name' => ['required', 'string', 'max:100'],
            'symbol' => ['nullable', 'string', 'max:10'],
            'decimal_places' => ['nullable', 'integer', 'min:0', 'max:4'],
        ]);
        $currency = Currency::create($data + ['decimal_places' => $data['decimal_places'] ?? 2, 'is_active' => true]);

        return back()->with('success', $currency->code.' added to the currency list.');
    }

    /** Platform admin: rename, or switch a register entry on/off. */
    public function update(Request $request, Currency $currency): RedirectResponse
    {
        abort_unless($request->user()->is_platform_admin, 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'symbol' => ['nullable', 'string', 'max:10'],
            'is_active' => ['boolean'],
        ]);

        if (array_key_exists('is_active', $data) && ! $data['is_active']) {
            $baseOf = Company::withoutGlobalScopes()->where('currency', $currency->code)->count();
            if ($baseOf > 0) {
                return back()->with('error', $currency->code.' is the base currency of '.$baseOf.' compan'
                    .($baseOf === 1 ? 'y' : 'ies').' and cannot be switched off.');
            }
        }
        $currency->update($data);

        return back()->with('success', $currency->code.' updated.');
    }

    protected function canManage(Request $request): bool
    {
        $user = $request->user();

        return $user->isSystemAdmin() || $user->can('companies.manage');
    }

    /** What still ties $company to $code, in words; empty when it can be switched off. */
    protected function usesOf(Company $company, string $code): array
    {
        $uses = [];

        $balances = \Illuminate\Support\Facades\DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $company->id)->whereIn('je.status', ['posted', 'reversed'])
            ->where('jl.currency', $code)->whereIn('a.subtype', \App\Models\Account::MONEY_SUBTYPES)
            ->groupBy('a.name')
            ->havingRaw('ABS(SUM(jl.currency_debit) - SUM(jl.currency_credit)) >= 0.005')
            ->pluck('a.name');
        if ($balances->isNotEmpty()) {
            $uses[] = 'money is still held in '.$balances->implode(', ');
        }

        $invoices = \App\Models\Invoice::where('company_id', $company->id)->where('currency', $code)
            ->whereIn('status', ['draft', 'sent', 'partially_paid'])->count();
        if ($invoices) {
            $uses[] = $invoices.' unpaid or draft invoice'.($invoices === 1 ? '' : 's');
        }

        $employees = \App\Models\Employee::where('split_currency', $code)
            ->where(fn ($q) => $q->where('company_id', $company->id)
                ->orWhereHas('assignments', fn ($a) => $a->where('company_id', $company->id)))->count();
        if ($employees) {
            $uses[] = $employees.' employee'.($employees === 1 ? ' is' : 's are').' paid partly in it';
        }

        return $uses;
    }
}
