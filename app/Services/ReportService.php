<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Company;
use App\Models\CustomRatio;
use App\Models\RatioSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReportService
{
    /** Subtypes eliminated when consolidating several companies. */
    public const INTERCOMPANY_SUBTYPES = [
        'intercompany', 'intercompany_investment', 'intercompany_capital',
    ];

    public const MONEY_SUBTYPES = ['cash', 'bank', 'petty_cash'];

    /**
     * Balancing line of a currency view: value exchanged with other
     * currencies. Its amount ('conversions') is positive when value arrived
     * in the viewed currency and negative when it left.
     */
    public const CONVERSIONS_LABEL = 'Currency conversions (net)';

    /**
     * Currencies with posted lines in scope, for the currency-view selector.
     *
     * @param  int[]  $companyIds
     * @return string[]
     */
    public function lineCurrencies(array $companyIds): array
    {
        return DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->whereIn('je.status', ['posted', 'reversed'])
            ->whereIn('je.company_id', $companyIds)
            ->whereNotNull('jl.currency')
            ->distinct()->orderBy('jl.currency')
            ->pluck('jl.currency')->all();
    }

    /**
     * Net movement per account over a period, keyed for consolidation by code.
     *
     * With no $currency this is the official view: every line at its
     * base-currency value. With a $currency it is that currency's own
     * books: only lines transacted in it, at their transaction-currency
     * amounts, unconverted. Realised FX lines carry no transaction amount,
     * so they drop out of a currency view.
     *
     * @param  int[]  $companyIds
     */
    protected function accountMovements(array $companyIds, ?string $from, ?string $to, bool $eliminate, ?string $currency = null): Collection
    {
        [$debit, $credit] = $currency ? ['jl.currency_debit', 'jl.currency_credit'] : ['jl.debit', 'jl.credit'];

        $q = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->whereIn('je.status', ['posted', 'reversed'])
            ->whereIn('je.company_id', $companyIds)
            ->when($currency, fn ($q) => $q->where('jl.currency', strtoupper($currency)))
            ->groupBy('a.code', 'a.name', 'a.type', 'a.subtype')
            ->select(
                'a.code', 'a.name', 'a.type', 'a.subtype',
                DB::raw("SUM({$debit}) as debit"),
                DB::raw("SUM({$credit}) as credit"),
                // Statement presentation metadata (MAX keeps grouping by code).
                DB::raw('MAX(a.statement_group) as statement_group'),
                DB::raw('MAX(a.statement_line) as statement_line'),
                DB::raw('MAX(a.balance_type) as balance_type'),
            )
            ->orderBy('a.code');

        if ($from) {
            $q->whereDate('je.date', '>=', $from);
        }
        if ($to) {
            $q->whereDate('je.date', '<=', $to);
        }
        if ($eliminate) {
            $q->where(function ($w) {
                $w->whereNull('a.subtype')
                    ->orWhereNotIn('a.subtype', self::INTERCOMPANY_SUBTYPES);
            });
        }

        return collect($q->get())->map(function ($r) {
            $r->debit = (float) $r->debit;
            $r->credit = (float) $r->credit;

            return $r;
        });
    }

    protected function shouldEliminate(array $companyIds): bool
    {
        return count($companyIds) > 1;
    }

    public function trialBalance(array $companyIds, ?string $from, ?string $to, ?string $currency = null): array
    {
        $rows = $this->accountMovements($companyIds, $from, $to, $this->shouldEliminate($companyIds), $currency)
            ->map(function ($r) {
                $net = round($r->debit - $r->credit, 2);

                return [
                    'code' => $r->code,
                    'name' => $r->name,
                    'type' => $r->type,
                    'debit' => $net > 0 ? $net : 0,
                    'credit' => $net < 0 ? -$net : 0,
                ];
            })
            ->filter(fn ($r) => $r['debit'] != 0 || $r['credit'] != 0)
            ->values();

        // A currency's own books only balance once value exchanged with
        // other currencies (cross-currency transfers) is shown.
        $conversions = $currency ? round($rows->sum('debit') - $rows->sum('credit'), 2) : 0.0;
        if (abs($conversions) >= 0.01) {
            $rows->push([
                'code' => '', 'name' => self::CONVERSIONS_LABEL, 'type' => 'equity',
                'debit' => $conversions < 0 ? -$conversions : 0,
                'credit' => $conversions > 0 ? $conversions : 0,
            ]);
        }

        return [
            'currency' => $currency ? strtoupper($currency) : null,
            'conversions' => $conversions,
            'rows' => $rows,
            'total_debit' => round($rows->sum('debit'), 2),
            'total_credit' => round($rows->sum('credit'), 2),
        ];
    }

    public function profitLoss(array $companyIds, ?string $from, ?string $to, ?Company $layoutCompany = null, ?string $currency = null): array
    {
        $rows = $this->accountMovements($companyIds, $from, $to, $this->shouldEliminate($companyIds), $currency);

        $income = $rows->where('type', 'income')
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name,
                'amount' => round($r->credit - $r->debit, 2),
                'group' => $r->statement_group, 'line' => $r->statement_line])
            ->filter(fn ($r) => $r['amount'] != 0)->values();

        $expenses = $rows->where('type', 'expense')
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name,
                'amount' => round($r->debit - $r->credit, 2),
                'group' => $r->statement_group, 'line' => $r->statement_line])
            ->filter(fn ($r) => $r['amount'] != 0)->values();

        $totalIncome = round($income->sum('amount'), 2);
        $totalExpenses = round($expenses->sum('amount'), 2);

        return [
            'currency' => $currency ? strtoupper($currency) : null,
            'income' => $income,
            'expenses' => $expenses,
            'total_income' => $totalIncome,
            'total_expenses' => $totalExpenses,
            'net_profit' => round($totalIncome - $totalExpenses, 2),
            // Presentation structure computed from chart-of-accounts metadata.
            'groups' => $this->metadataGroups(['income' => $income->all(), 'expense' => $expenses->all()]),
        ];
    }

    /**
     * The trial balance side by side: a debit/credit pair per transaction
     * currency (its own books, unconverted) and the official pair in the
     * base currency. Each currency balances on its own thanks to its
     * "Currency conversions (net)" line; exchange-difference accounts exist
     * only in the base pair.
     *
     * @return array{currencies: string[], base: string, rows: array, totals: array}
     *         rows: [{code, name, type, amounts: {COL: {debit, credit}}}], COL = currency code or 'total'
     */
    public function trialBalanceByCurrency(array $companyIds, ?string $from, ?string $to, Company $baseCompany): array
    {
        $columns = ['total' => $this->trialBalance($companyIds, $from, $to)];
        foreach ($this->lineCurrencies($companyIds) as $currency) {
            $view = $this->trialBalance($companyIds, $from, $to, $currency);
            if ($view['rows']->isNotEmpty()) {
                $columns[$currency] = $view;
            }
        }
        $currencies = array_values(array_diff(array_keys($columns), ['total']));
        $keys = [...$currencies, 'total'];
        $empty = array_fill_keys($keys, ['debit' => 0.0, 'credit' => 0.0]);

        $rows = [];
        foreach ($columns as $column => $tb) {
            foreach ($tb['rows'] as $row) {
                // The conversions line has no account code; '~' sorts it last.
                $key = $row['code'] !== '' ? $row['code'] : '~'.$row['name'];
                $rows[$key] ??= ['code' => $row['code'], 'name' => $row['name'], 'type' => $row['type'], 'amounts' => $empty];
                // Added, not assigned: in a consolidated view two companies can
                // carry the same account code (possibly under different names).
                $rows[$key]['amounts'][$column]['debit'] = round($rows[$key]['amounts'][$column]['debit'] + (float) $row['debit'], 2);
                $rows[$key]['amounts'][$column]['credit'] = round($rows[$key]['amounts'][$column]['credit'] + (float) $row['credit'], 2);
            }
        }
        ksort($rows, SORT_STRING);

        $totals = [];
        foreach ($keys as $k) {
            $totals[$k] = [
                'debit' => round(collect($rows)->sum(fn ($r) => $r['amounts'][$k]['debit']), 2),
                'credit' => round(collect($rows)->sum(fn ($r) => $r['amounts'][$k]['credit']), 2),
            ];
        }

        return ['currencies' => $currencies, 'base' => $baseCompany->currency, 'rows' => array_values($rows), 'totals' => $totals];
    }

    /**
     * The P&L side by side: one column per transaction currency, each in its
     * own currency and unconverted, plus the official total in the base
     * currency. The currency columns do not add up to the total — they are
     * different units, and exchange gains/losses exist only in the base.
     *
     * Rows are the union of accounts with activity in any column, grouped
     * exactly like the official P&L (the same rows go through
     * metadataGroups() once per column, so the structures line up).
     *
     * @return array{currencies: string[], base: string, groups: ?array, income: array, expenses: array,
     *               total_income: array, total_expenses: array, net_profit: array}
     *         Amount arrays are keyed by currency code plus 'total'.
     */
    public function profitLossByCurrency(array $companyIds, ?string $from, ?string $to, Company $baseCompany): array
    {
        $official = $this->profitLoss($companyIds, $from, $to);
        $views = [];
        foreach ($this->lineCurrencies($companyIds) as $currency) {
            $view = $this->profitLoss($companyIds, $from, $to, null, $currency);
            if ($view['income']->isNotEmpty() || $view['expenses']->isNotEmpty()) {
                $views[$currency] = $view;
            }
        }
        $currencies = array_keys($views);
        $keys = [...$currencies, 'total'];

        // code => row with amounts per column, for income and expenses.
        $union = function (string $side) use ($official, $views, $keys) {
            $rows = [];
            foreach (['total' => $official, ...$views] as $column => $report) {
                foreach ($report[$side] as $row) {
                    $rows[$row['code']] ??= $row + ['amounts' => array_fill_keys($keys, 0.0)];
                    // Added, not assigned: companies in a group can share a code.
                    $rows[$row['code']]['amounts'][$column] = round($rows[$row['code']]['amounts'][$column] + (float) $row['amount'], 2);
                }
            }
            ksort($rows, SORT_STRING);

            return array_values($rows);
        };
        $income = $union('income');
        $expenses = $union('expenses');

        $sum = fn (array $rows) => collect($keys)->mapWithKeys(fn ($k) => [$k => round(collect($rows)->sum(fn ($r) => $r['amounts'][$k]), 2)])->all();
        $totalIncome = $sum($income);
        $totalExpenses = $sum($expenses);
        $net = collect($keys)->mapWithKeys(fn ($k) => [$k => round($totalIncome[$k] - $totalExpenses[$k], 2)])->all();

        // Group once per column, then zip the column amounts together.
        $column = fn (array $rows, string $k) => array_map(fn ($r) => ['amount' => $r['amounts'][$k]] + $r, $rows);
        $grouped = [];
        foreach ($keys as $k) {
            $grouped[$k] = $this->metadataGroups(['income' => $column($income, $k), 'expense' => $column($expenses, $k)]);
        }
        $groups = null;
        if ($grouped['total'] !== null) {
            $groups = [];
            foreach ($grouped['total'] as $gi => $group) {
                $pick = fn (callable $at) => collect($keys)->mapWithKeys(fn ($k) => [$k => $at($grouped[$k][$gi])])->all();
                $rows = [];
                foreach ($group['rows'] as $ri => $row) {
                    $rows[] = [
                        'code' => $row['code'], 'name' => $row['name'],
                        'amounts' => $pick(fn ($g) => $g['rows'][$ri]['amount']),
                        'children' => collect($row['children'] ?? [])->map(fn ($child, $ci) => [
                            'code' => $child['code'], 'name' => $child['name'],
                            'amounts' => $pick(fn ($g) => $g['rows'][$ri]['children'][$ci]['amount']),
                        ])->all(),
                    ];
                }
                $groups[] = ['label' => $group['label'], 'account_type' => $group['account_type'],
                    'rows' => $rows, 'totals' => $pick(fn ($g) => $g['total'])];
            }
        }

        return [
            'currencies' => $currencies,
            'base' => $baseCompany->currency,
            'groups' => $groups,
            'income' => $income,
            'expenses' => $expenses,
            'total_income' => $totalIncome,
            'total_expenses' => $totalExpenses,
            'net_profit' => $net,
        ];
    }

    /**
     * Group statement rows by the statement_group / statement_line tags
     * carried on each chart-of-accounts line item. Accounts sharing a
     * statement_line roll up into one presented line (e.g. "Cash and cash
     * equivalents" = cash on hand + bank). Contra accounts carry negative
     * ledger amounts, so they subtract from their group naturally.
     * Null when no account in scope is tagged.
     */
    protected function metadataGroups(array $rowsByType): ?array
    {
        $tagged = collect($rowsByType)->flatten(1)->contains(fn ($r) => ! empty($r['group']) || ! empty($r['line']));
        if (! $tagged) {
            return null;
        }

        $fallbackLabels = [
            'income' => 'Other Income', 'expense' => 'Other Expenses',
            'asset' => 'Other Assets', 'liability' => 'Other Liabilities', 'equity' => 'Other Equity',
        ];

        $groups = [];
        foreach ($rowsByType as $type => $rows) {
            foreach ($rows as $row) {
                $label = $row['group'] ?: ($fallbackLabels[$type] ?? 'Other');
                $key = $type.'|'.$label;

                $groups[$key] ??= [
                    'label' => $label, 'account_type' => $type,
                    'rows' => [], 'lines' => [], 'total' => 0.0, 'minCode' => $row['code'],
                ];
                $groups[$key]['total'] = round($groups[$key]['total'] + $row['amount'], 2);
                $groups[$key]['minCode'] = min($groups[$key]['minCode'], $row['code']);

                if (! empty($row['line'])) {
                    $line = &$groups[$key]['lines'][$row['line']];
                    $line['amount'] = round(($line['amount'] ?? 0) + $row['amount'], 2);
                    $line['codes'][] = $row['code'];
                    $line['children'][] = ['code' => $row['code'], 'name' => $row['name'], 'amount' => $row['amount']];
                    unset($line);
                } else {
                    $groups[$key]['rows'][] = ['code' => $row['code'], 'name' => $row['name'], 'amount' => $row['amount']];
                }
            }
        }

        return collect($groups)
            ->map(function ($g) {
                foreach ($g['lines'] as $label => $line) {
                    sort($line['codes']);
                    $g['rows'][] = [
                        'code' => $line['codes'][0].(count($line['codes']) > 1 ? ' +'.(count($line['codes']) - 1) : ''),
                        'name' => $label,
                        'amount' => $line['amount'],
                        'rollup' => count($line['codes']),
                        'children' => collect($line['children'])->sortBy('code')->values()->all(),
                    ];
                }
                usort($g['rows'], fn ($a, $b) => strcmp($a['code'], $b['code']));

                return $g;
            })
            ->sortBy('minCode')
            ->map(fn ($g) => collect($g)->except(['lines', 'minCode'])->all())
            ->values()
            ->all();
    }

    public function balanceSheet(array $companyIds, string $asOf, ?Company $layoutCompany = null, ?string $currency = null): array
    {
        $rows = $this->accountMovements($companyIds, null, $asOf, $this->shouldEliminate($companyIds), $currency);

        $section = function (string $type, bool $debitNormal) use ($rows) {
            return $rows->where('type', $type)
                ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name,
                    'amount' => round($debitNormal ? $r->debit - $r->credit : $r->credit - $r->debit, 2),
                    'group' => $r->statement_group, 'line' => $r->statement_line])
                ->filter(fn ($r) => $r['amount'] != 0)->values();
        };

        $assets = $section('asset', true);
        $liabilities = $section('liability', false);
        $equity = $section('equity', false);

        // Profit accumulated to date rolls into equity so the sheet balances.
        $income = $rows->where('type', 'income')->sum(fn ($r) => $r->credit - $r->debit);
        $expense = $rows->where('type', 'expense')->sum(fn ($r) => $r->debit - $r->credit);
        $earnings = round($income - $expense, 2);

        // In a currency view, value exchanged with other currencies sits in
        // equity, so the currency's own sheet balances and shows it.
        $conversions = 0.0;
        if ($currency) {
            $conversions = round($assets->sum('amount') - $liabilities->sum('amount') - $equity->sum('amount') - $earnings, 2);
            if (abs($conversions) >= 0.01) {
                $equity = $equity->push(['code' => '', 'name' => self::CONVERSIONS_LABEL,
                    'amount' => $conversions, 'group' => null, 'line' => null])->values();
            }
        }

        $totalAssets = round($assets->sum('amount'), 2);
        $totalLiabilities = round($liabilities->sum('amount'), 2);
        $totalEquity = round($equity->sum('amount') + $earnings, 2);

        return [
            'currency' => $currency ? strtoupper($currency) : null,
            'conversions' => $conversions,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'current_earnings' => $earnings,
            'total_assets' => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'total_equity' => $totalEquity,
            'total_liabilities_equity' => round($totalLiabilities + $totalEquity, 2),
            'balanced' => abs($totalAssets - ($totalLiabilities + $totalEquity)) < 0.01,
            'groups' => $this->metadataGroups([
                'asset' => $assets->all(),
                'liability' => $liabilities->all(),
                'equity' => $equity->all(),
            ]),
        ];
    }

    /**
     * Direct-method cash flow: every posted line hitting a money account,
     * classified by the counterpart accounts on the same entry.
     */
    /**
     * Direct-method cash flow. With $currency it is that currency's own cash
     * flow: only money accounts held in it, at transaction amounts,
     * unconverted. Money exchanged with another currency (buying ZWG with
     * USD) is real cash for this currency, so it is shown as its own
     * "Currency conversions" section rather than skipped as a transfer.
     */
    public function cashFlow(array $companyIds, ?string $from, ?string $to, ?string $currency = null): array
    {
        $eliminate = $this->shouldEliminate($companyIds);
        $currency = $currency ? strtoupper($currency) : null;
        [$debit, $credit] = $currency ? ['currency_debit', 'currency_credit'] : ['debit', 'credit'];
        $isMoney = fn ($l) => in_array($l->acc_subtype, self::MONEY_SUBTYPES, true)
            && ($currency === null || $l->currency === $currency);

        $lines = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->whereIn('je.status', ['posted', 'reversed'])
            ->whereIn('je.company_id', $companyIds)
            ->when($from, fn ($q) => $q->whereDate('je.date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('je.date', '<=', $to))
            ->select('jl.*', 'je.id as entry_id', 'a.type as acc_type', 'a.subtype as acc_subtype')
            ->get();

        $byEntry = $lines->groupBy('entry_id');
        $sections = [
            'operating' => ['inflows' => 0.0, 'outflows' => 0.0],
            'investing' => ['inflows' => 0.0, 'outflows' => 0.0],
            'financing' => ['inflows' => 0.0, 'outflows' => 0.0],
        ];
        if ($currency) {
            $sections['conversions'] = ['inflows' => 0.0, 'outflows' => 0.0, 'label' => 'Currency conversions'];
        }

        foreach ($byEntry as $entryLines) {
            $moneyLines = $entryLines->filter($isMoney);
            if ($moneyLines->isEmpty()) {
                continue;
            }
            $net = round($moneyLines->sum($debit) - $moneyLines->sum($credit), 2);
            if ($net == 0.0) {
                continue; // transfer within the same currency, or a revaluation
            }

            // Money going the other way in another currency in the same entry
            // means value was exchanged between currencies (a bank conversion,
            // which may also carry an exchange gain/loss line). Money leaving in
            // both currencies at once — a salary paid partly in USD and partly in
            // ZWG — is not an exchange and is classified like any other payment.
            $otherNet = $currency === null ? 0.0 : round($entryLines
                ->filter(fn ($l) => in_array($l->acc_subtype, self::MONEY_SUBTYPES, true) && $l->currency !== $currency)
                ->sum(fn ($l) => (float) $l->debit - (float) $l->credit), 2);
            $exchanged = $otherNet != 0.0 && ($otherNet > 0) !== ($net > 0);
            if ($exchanged) {
                $sections['conversions'][$net > 0 ? 'inflows' : 'outflows'] += abs($net);

                continue;
            }

            $others = $entryLines->reject(fn ($l) => in_array($l->acc_subtype, self::MONEY_SUBTYPES, true));
            if ($others->isEmpty()) {
                continue; // pure transfer between money accounts
            }

            // Skip intercompany flows in consolidated view (they cancel out).
            $counterpart = $others->first();
            if ($eliminate && in_array($counterpart->acc_subtype, self::INTERCOMPANY_SUBTYPES, true)) {
                continue;
            }

            $section = match (true) {
                in_array($counterpart->acc_subtype, self::INTERCOMPANY_SUBTYPES, true) => 'financing',
                $counterpart->acc_type === 'equity' => 'financing',
                in_array($counterpart->acc_subtype, ['loan', 'shareholder_loan'], true) => 'financing',
                $counterpart->acc_subtype === 'fixed_asset' => 'investing',
                default => 'operating',
            };

            if ($net > 0) {
                $sections[$section]['inflows'] += $net;
            } else {
                $sections[$section]['outflows'] += -$net;
            }
        }

        $result = [];
        $netChange = 0.0;
        foreach ($sections as $name => $s) {
            $net = round($s['inflows'] - $s['outflows'], 2);
            $result[$name] = array_filter([
                'inflows' => round($s['inflows'], 2),
                'outflows' => round($s['outflows'], 2),
                'net' => $net,
                'label' => $s['label'] ?? null,
            ], fn ($v) => $v !== null);
            $netChange += $net;
        }

        // Opening balance = money account movement before the period.
        $opening = 0.0;
        if ($from) {
            $opening = (float) DB::table('journal_lines as jl')
                ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'jl.account_id')
                ->whereIn('je.status', ['posted', 'reversed'])
                ->whereIn('je.company_id', $companyIds)
                ->whereIn('a.subtype', self::MONEY_SUBTYPES)
                ->when($currency, fn ($q) => $q->where('jl.currency', $currency))
                ->whereDate('je.date', '<', $from)
                ->selectRaw("COALESCE(SUM(jl.{$debit} - jl.{$credit}), 0) as bal")
                ->value('bal');
        }

        return [
            'currency' => $currency,
            'sections' => $result,
            'net_change' => round($netChange, 2),
            'opening_balance' => round($opening, 2),
            'closing_balance' => round($opening + $netChange, 2),
        ];
    }

    /**
     * Calendar-year monthly cash in/out trend for dashboard charting.
     *
     * @param  int[]  $companyIds
     */
    public function monthlyCashFlowTrend(array $companyIds, int $year): array
    {
        $start = Carbon::create($year, 1, 1)->startOfMonth();

        return collect(range(0, 11))->map(function (int $offset) use ($companyIds, $start) {
            $month = $start->copy()->addMonths($offset);
            $cashFlow = $this->cashFlow(
                $companyIds,
                $month->copy()->startOfMonth()->toDateString(),
                $month->copy()->endOfMonth()->toDateString(),
            );

            $inflows = collect($cashFlow['sections'])->sum('inflows');
            $outflows = collect($cashFlow['sections'])->sum('outflows');

            return [
                'label' => $month->format('M'),
                'period' => $month->format('Y-m'),
                'inflows' => round($inflows, 2),
                'outflows' => round($outflows, 2),
                'net' => round($inflows - $outflows, 2),
                'closing_balance' => $cashFlow['closing_balance'],
            ];
        })->all();
    }

    public function budgetVsActual(Company $company, int $fiscalYear): array
    {
        $budget = Budget::with('lines.account')
            ->where('company_id', $company->id)
            ->where('fiscal_year', $fiscalYear)
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END")
            ->first();

        $actuals = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->whereIn('je.status', ['posted', 'reversed'])
            ->where('je.company_id', $company->id)
            ->whereIn('a.type', ['income', 'expense'])
            ->whereBetween('je.date', [$fiscalYear.'-01-01', $fiscalYear.'-12-31'])
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type')
            ->select('a.id', 'a.code', 'a.name', 'a.type',
                DB::raw('SUM(jl.debit) as debit'), DB::raw('SUM(jl.credit) as credit'))
            ->get()
            ->keyBy('id');

        $rows = collect();
        $budgetByAccount = $budget
            ? $budget->lines->groupBy('account_id')->map(fn ($ls) => round($ls->sum('amount'), 2))
            : collect();

        $accountIds = $budgetByAccount->keys()->merge($actuals->keys())->unique();

        foreach ($accountIds as $accountId) {
            $account = $actuals->get($accountId)
                ?? optional($budget?->lines->firstWhere('account_id', $accountId))->account;
            if (! $account) {
                continue;
            }

            $type = $account->type;
            $actual = 0.0;
            if ($actuals->has($accountId)) {
                $a = $actuals[$accountId];
                $actual = $type === 'income'
                    ? round($a->credit - $a->debit, 2)
                    : round($a->debit - $a->credit, 2);
            }

            $budgeted = (float) ($budgetByAccount[$accountId] ?? 0);
            $rows->push([
                'code' => $account->code,
                'name' => $account->name,
                'type' => $type,
                'budget' => $budgeted,
                'actual' => $actual,
                'variance' => round($budgeted - $actual, 2),
            ]);
        }

        $rows = $rows->sortBy('code')->values();

        return [
            'budget_name' => $budget?->name,
            'fiscal_year' => $fiscalYear,
            'income' => $rows->where('type', 'income')->values(),
            'expenses' => $rows->where('type', 'expense')->values(),
        ];
    }

    /** Output tax charged on invoices vs input tax paid on expenses. */
    public function taxSummary(array $companyIds, ?string $from, ?string $to): array
    {
        $q = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->whereIn('je.status', ['posted', 'reversed'])
            ->whereIn('je.company_id', $companyIds)
            ->where('a.subtype', 'tax')
            ->where('a.type', 'liability')
            ->when($from, fn ($query) => $query->whereDate('je.date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('je.date', '<=', $to));

        $sums = $q->selectRaw('COALESCE(SUM(jl.credit),0) as output_tax, COALESCE(SUM(jl.debit),0) as input_tax')->first();

        $outputTax = round((float) $sums->output_tax, 2);
        $inputTax = round((float) $sums->input_tax, 2);

        return [
            'output_tax' => $outputTax,
            'input_tax' => $inputTax,
            'net_tax_due' => round($outputTax - $inputTax, 2),
        ];
    }

    /**
     * General ledger for one account: opening balance, every posted line
     * in the period with its counterpart accounts, and a running balance.
     * Balances follow the account's normal side (a credit-normal account
     * grows when credited). Also serves the cash book for money accounts,
     * where debits are receipts and credits are payments.
     */
    public function generalLedger(array $companyIds, Account $account, ?string $from, ?string $to): array
    {
        $debitNormal = $account->effectiveBalanceType() === 'debit';
        $sign = fn (float $debit, float $credit) => $debitNormal ? $debit - $credit : $credit - $debit;

        $opening = 0.0;
        $currencyOpening = 0.0;
        if ($from) {
            $movement = DB::table('journal_lines as jl')
                ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
                ->whereIn('je.status', ['posted', 'reversed'])
                ->whereIn('je.company_id', $companyIds)
                ->where('jl.account_id', $account->id)
                ->whereDate('je.date', '<', $from)
                ->selectRaw('COALESCE(SUM(jl.debit),0) as debit, COALESCE(SUM(jl.credit),0) as credit,
                    COALESCE(SUM(jl.currency_debit),0) as currency_debit, COALESCE(SUM(jl.currency_credit),0) as currency_credit')
                ->first();
            $opening = round($sign((float) $movement->debit, (float) $movement->credit), 2);
            $currencyOpening = round($sign((float) $movement->currency_debit, (float) $movement->currency_credit), 2);
        }

        $lines = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->whereIn('je.status', ['posted', 'reversed'])
            ->whereIn('je.company_id', $companyIds)
            ->where('jl.account_id', $account->id)
            ->when($from, fn ($q) => $q->whereDate('je.date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('je.date', '<=', $to))
            ->orderBy('je.date')->orderBy('je.id')->orderBy('jl.id')
            ->select('je.id as entry_id', 'je.date', 'je.entry_no', 'je.description',
                'je.reference', 'jl.memo', 'jl.debit', 'jl.credit',
                'jl.currency', 'jl.fx_rate', 'jl.currency_debit', 'jl.currency_credit')
            ->get();

        // Counterpart accounts on the same entries: the "particulars"
        // column a classic ledger shows against each posting.
        $counterparts = DB::table('journal_lines as jl')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->whereIn('jl.journal_entry_id', $lines->pluck('entry_id')->unique())
            ->where('jl.account_id', '!=', $account->id)
            ->select('jl.journal_entry_id', 'a.name')
            ->get()
            ->groupBy('journal_entry_id')
            ->map(fn ($rows) => $rows->pluck('name')->unique()->implode(', '));

        $running = $opening;
        $currencyRunning = $currencyOpening;
        $rows = $lines->map(function ($l) use (&$running, &$currencyRunning, $sign, $counterparts) {
            $debit = (float) $l->debit;
            $credit = (float) $l->credit;
            $running = round($running + $sign($debit, $credit), 2);
            $currencyRunning = round($currencyRunning + $sign((float) $l->currency_debit, (float) $l->currency_credit), 2);

            return [
                'date' => $l->date,
                'entry_no' => $l->entry_no,
                'description' => $l->description,
                'reference' => $l->reference,
                'memo' => $l->memo,
                'counterpart' => $counterparts[$l->entry_id] ?? null,
                'debit' => $debit,
                'credit' => $credit,
                'balance' => $running,
                'currency' => $l->currency,
                'fx_rate' => (float) $l->fx_rate,
                'currency_debit' => (float) $l->currency_debit,
                'currency_credit' => (float) $l->currency_credit,
                'currency_balance' => $currencyRunning,
            ];
        })->values();

        return [
            'account' => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'currency' => $account->currency,
                'balance_side' => $debitNormal ? 'debit' : 'credit',
            ],
            'opening_balance' => $opening,
            'total_debit' => round($lines->sum('debit'), 2),
            'total_credit' => round($lines->sum('credit'), 2),
            'closing_balance' => $running,
            // Transaction-currency view: meaningful for accounts that hold
            // a single (foreign) currency, i.e. money accounts.
            'currency_opening_balance' => $currencyOpening,
            'currency_total_debit' => round($lines->sum('currency_debit'), 2),
            'currency_total_credit' => round($lines->sum('currency_credit'), 2),
            'currency_closing_balance' => $currencyRunning,
            'rows' => $rows,
        ];
    }

    /**
     * The ledger grouped per calendar month: entry count, total movement,
     * and whether the month is closed (locked) — newest first. The ledger
     * itself is never reset; a "closed" month is simply one the company's
     * period lock no longer allows posting into.
     */
    public function ledgerMonths(Company $company): array
    {
        $entries = DB::table('journal_entries as je')
            ->join('journal_lines as jl', 'jl.journal_entry_id', '=', 'je.id')
            ->where('je.company_id', $company->id)
            ->whereIn('je.status', ['posted', 'reversed'])
            ->groupBy('je.id', 'je.date')
            ->select('je.id', 'je.date', DB::raw('SUM(jl.debit) as debit'))
            ->get();

        return $entries
            ->groupBy(fn ($e) => substr((string) $e->date, 0, 7))
            ->map(function ($group, $month) use ($company) {
                $start = Carbon::parse($month.'-01');
                $end = $start->copy()->endOfMonth();

                return [
                    'month' => $month,
                    'label' => $start->format('F Y'),
                    'from' => $start->toDateString(),
                    'to' => $end->toDateString(),
                    'entries' => $group->count(),
                    'movement' => round((float) $group->sum('debit'), 2),
                    'closed' => $company->locked_before !== null
                        && $end->lt($company->locked_before),
                ];
            })
            ->sortKeysDesc()
            ->values()
            ->all();
    }

    /** Current balance of every money (cash/bank/petty cash) account. */
    /** Exposure buckets: ledger subtypes per heading; liabilities are shown as amounts owed. */
    public const EXPOSURE_BUCKETS = [
        'cash' => ['subtypes' => ['cash', 'bank', 'petty_cash'], 'owed' => false],
        'receivables' => ['subtypes' => ['receivable'], 'owed' => false],
        'payables' => ['subtypes' => ['payable'], 'owed' => true],
        'tax' => ['subtypes' => ['tax'], 'owed' => true],
        'loans' => ['subtypes' => ['loan', 'shareholder_loan'], 'owed' => true],
    ];

    /**
     * Currency exposure as at a date: per currency, what the business holds
     * and is owed (cash, receivables) less what it owes (payables, tax,
     * loans), in that currency; what that net position is carried at in the
     * books (base currency, including revaluations); what it is worth at the
     * rate on the date; and the difference — the gain or loss the rate has
     * caused that the books have not recognised yet.
     *
     * Built from the ledger, so it covers every source document. Lines are
     * attributed to the currency they were transacted in.
     *
     * @return array{base: string, as_of: string, rows: array, totals: array}
     */
    public function currencyExposure(array $companyIds, string $asOf, Company $baseCompany): array
    {
        $subtypes = collect(self::EXPOSURE_BUCKETS)->flatMap(fn ($b) => $b['subtypes'])->all();
        $base = $baseCompany->currency;

        $sums = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->whereIn('je.status', ['posted', 'reversed'])
            ->whereIn('je.company_id', $companyIds)
            ->whereDate('je.date', '<=', $asOf)
            ->whereIn('a.subtype', $subtypes)
            // Tax receivable/payable accounts are liabilities here; skip tax expense.
            ->where(fn ($q) => $q->where('a.subtype', '!=', 'tax')->orWhere('a.type', 'liability'))
            ->groupBy('jl.currency', 'a.subtype')
            ->select('jl.currency', 'a.subtype',
                DB::raw('COALESCE(SUM(jl.currency_debit - jl.currency_credit), 0) as own'),
                DB::raw('COALESCE(SUM(jl.debit - jl.credit), 0) as book'))
            ->get();

        $bucketOf = fn (string $subtype) => collect(self::EXPOSURE_BUCKETS)
            ->search(fn ($b) => in_array($subtype, $b['subtypes'], true));

        $rows = [];
        foreach ($sums->groupBy(fn ($r) => $r->currency ?? $base) as $currency => $lines) {
            $row = ['currency' => $currency] + array_fill_keys(array_keys(self::EXPOSURE_BUCKETS), 0.0);
            $book = 0.0;
            foreach ($lines as $line) {
                $bucket = $bucketOf($line->subtype);
                $sign = self::EXPOSURE_BUCKETS[$bucket]['owed'] ? -1 : 1;
                $own = (float) $line->own;
                // Base-currency lines carry no separate transaction amount.
                if ($currency === $base && $own == 0.0) {
                    $own = (float) $line->book;
                }
                $row[$bucket] = round($row[$bucket] + $sign * $own, 2);
                $book += (float) $line->book;
            }
            $row['net'] = round($row['cash'] + $row['receivables'] - $row['payables'] - $row['tax'] - $row['loans'], 2);
            $row['book_value'] = round($book, 2);

            try {
                $row['rate'] = app(ExchangeRateService::class)->rateFor($baseCompany, $currency, $asOf);
                $row['value_at_rate'] = $currency === $base ? $row['net'] : app(ExchangeRateService::class)->toBase($row['net'], $row['rate']);
                $row['unrecognised'] = round($row['value_at_rate'] - $row['book_value'], 2);
            } catch (\InvalidArgumentException) {
                $row['rate'] = null;   // no rate on file for this date
                $row['value_at_rate'] = null;
                $row['unrecognised'] = null;
            }

            $hasExposure = collect(array_keys(self::EXPOSURE_BUCKETS))->contains(fn ($k) => abs($row[$k]) >= 0.005)
                || abs($row['book_value']) >= 0.005;
            if ($hasExposure) {
                $rows[] = $row;
            }
        }
        // Base currency first, then alphabetical.
        usort($rows, fn ($a, $b) => [$a['currency'] !== $base, $a['currency']] <=> [$b['currency'] !== $base, $b['currency']]);

        // Only base-currency figures can be added across currencies.
        $totals = [
            'book_value' => round(array_sum(array_column($rows, 'book_value')), 2),
            'value_at_rate' => collect($rows)->contains(fn ($r) => $r['value_at_rate'] === null)
                ? null : round(array_sum(array_column($rows, 'value_at_rate')), 2),
        ];
        $totals['unrecognised'] = $totals['value_at_rate'] === null ? null : round($totals['value_at_rate'] - $totals['book_value'], 2);

        return ['base' => $base, 'as_of' => $asOf, 'rows' => $rows, 'totals' => $totals];
    }

    public function moneyBalances(array $companyIds): Collection
    {
        return collect(DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->join('companies as c', 'c.id', '=', 'a.company_id')
            ->whereIn('je.status', ['posted', 'reversed'])
            ->whereIn('je.company_id', $companyIds)
            ->whereIn('a.subtype', self::MONEY_SUBTYPES)
            ->groupBy('a.id', 'a.code', 'a.name', 'a.subtype', 'c.name')
            ->select('a.id', 'a.code', 'a.name', 'a.subtype', 'c.name as company_name',
                DB::raw('SUM(jl.debit - jl.credit) as balance'))
            ->orderBy('c.name')->orderBy('a.code')
            ->get())
            ->map(function ($r) {
                $r->balance = round((float) $r->balance, 2);

                return $r;
            });
    }

    /**
     * Ratio catalogue with formulas, formats and DEFAULT target ranges.
     * Companies override the targets per ratio via ratio_settings
     * (Master Data > Ratio Benchmarks); null min/max = no bound.
     */
    public const RATIO_DEFINITIONS = [
        [
            'title' => 'Liquidity',
            'ratios' => [
                ['key' => 'current_ratio', 'label' => 'Current Ratio', 'format' => 'x',
                    'formula' => 'Current assets ÷ current liabilities', 'min' => 1.5, 'max' => 3.0],
                ['key' => 'quick_ratio', 'label' => 'Quick Ratio (acid test)', 'format' => 'x',
                    'formula' => '(Current assets − inventory) ÷ current liabilities', 'min' => 1.0, 'max' => null],
                ['key' => 'cash_ratio', 'label' => 'Cash Ratio', 'format' => 'x',
                    'formula' => 'Cash & bank ÷ current liabilities', 'min' => 0.5, 'max' => null],
                ['key' => 'working_capital', 'label' => 'Working Capital', 'format' => 'money',
                    'formula' => 'Current assets − current liabilities', 'min' => 0.0, 'max' => null],
            ],
        ],
        [
            'title' => 'Profitability',
            'ratios' => [
                ['key' => 'net_margin', 'label' => 'Net Profit Margin', 'format' => '%',
                    'formula' => 'Net profit ÷ income', 'min' => 10.0, 'max' => null],
                ['key' => 'expense_ratio', 'label' => 'Operating Expense Ratio', 'format' => '%',
                    'formula' => 'Expenses ÷ income', 'min' => null, 'max' => 90.0],
                ['key' => 'roa', 'label' => 'Return on Assets (ROA)', 'format' => '%',
                    'formula' => 'Net profit ÷ total assets', 'min' => 5.0, 'max' => null],
                ['key' => 'roe', 'label' => 'Return on Equity (ROE)', 'format' => '%',
                    'formula' => 'Net profit ÷ total equity', 'min' => 15.0, 'max' => null],
            ],
        ],
        [
            'title' => 'Leverage',
            'ratios' => [
                ['key' => 'debt_to_equity', 'label' => 'Debt-to-Equity', 'format' => 'x',
                    'formula' => 'Total liabilities ÷ total equity', 'min' => null, 'max' => 2.0],
                ['key' => 'debt_ratio', 'label' => 'Debt Ratio', 'format' => 'x',
                    'formula' => 'Total liabilities ÷ total assets', 'min' => null, 'max' => 0.6],
                ['key' => 'equity_ratio', 'label' => 'Equity Ratio', 'format' => 'x',
                    'formula' => 'Total equity ÷ total assets', 'min' => 0.4, 'max' => null],
            ],
        ],
        [
            'title' => 'Efficiency',
            'ratios' => [
                ['key' => 'receivables_turnover', 'label' => 'Receivables Turnover', 'format' => 'x',
                    'formula' => 'Income (period) ÷ accounts receivable', 'min' => null, 'max' => null],
                ['key' => 'dso', 'label' => 'Days Sales Outstanding', 'format' => 'days',
                    'formula' => 'Receivables ÷ (income ÷ days in period)', 'min' => null, 'max' => 45.0],
            ],
        ],
    ];

    /**
     * Figures custom ratios may be built from (key => display label).
     * Values are computed inside ratios() for the selected scope/period.
     */
    public const RATIO_FIGURES = [
        'total_assets' => 'Total assets',
        'current_assets' => 'Current assets',
        'inventory' => 'Inventory',
        'cash' => 'Cash & bank',
        'receivables' => 'Accounts receivable',
        'total_liabilities' => 'Total liabilities',
        'current_liabilities' => 'Current liabilities',
        'total_equity' => 'Total equity',
        'income' => 'Income (period)',
        'expenses' => 'Expenses (period)',
        'net_profit' => 'Net profit (period)',
    ];

    /** Effective target ranges for a company: overrides merged over defaults. */
    public function ratioTargets(?Company $company): array
    {
        $overrides = $company
            ? RatioSetting::where('company_id', $company->id)->get()->keyBy('key')
            : collect();

        $targets = [];
        foreach (self::RATIO_DEFINITIONS as $section) {
            foreach ($section['ratios'] as $def) {
                $override = $overrides->get($def['key']);
                $targets[$def['key']] = $override
                    ? ['min' => $override->target_min, 'max' => $override->target_max, 'overridden' => true]
                    : ['min' => $def['min'], 'max' => $def['max'], 'overridden' => false];
            }
        }

        return $targets;
    }

    /**
     * Key financial ratios: balance-sheet figures as of $to, profitability
     * over $from..$to. Ratios whose denominator is zero come back null.
     * Target ranges come from $settingsCompany's configured benchmarks.
     */
    public function ratios(array $companyIds, string $from, string $to, ?Company $settingsCompany = null): array
    {
        $rows = $this->accountMovements($companyIds, null, $to, $this->shouldEliminate($companyIds));

        $debitBalance = fn ($r) => $r->debit - $r->credit;
        $creditBalance = fn ($r) => $r->credit - $r->debit;

        $assets = $rows->where('type', 'asset');
        $liabilities = $rows->where('type', 'liability');

        $nonCurrentAssetSubtypes = ['fixed_asset', 'intercompany_investment'];
        $totalAssets = round($assets->sum($debitBalance), 2);
        $currentAssets = round($assets->reject(fn ($r) => in_array($r->subtype, $nonCurrentAssetSubtypes, true))->sum($debitBalance), 2);
        $inventory = round($assets->where('subtype', 'inventory')->sum($debitBalance), 2);
        $cash = round($assets->filter(fn ($r) => in_array($r->subtype, self::MONEY_SUBTYPES, true))->sum($debitBalance), 2);
        $receivables = round($assets->where('subtype', 'receivable')->sum($debitBalance), 2);

        // Long-term and shareholder loans are the template's non-current liabilities.
        $totalLiabilities = round($liabilities->sum($creditBalance), 2);
        $currentLiabilities = round($liabilities->reject(fn ($r) => in_array($r->subtype, ['loan', 'shareholder_loan'], true))->sum($creditBalance), 2);

        $allTimeEarnings = round(
            $rows->where('type', 'income')->sum($creditBalance)
            - $rows->where('type', 'expense')->sum($debitBalance),
            2,
        );
        $totalEquity = round($rows->where('type', 'equity')->sum($creditBalance) + $allTimeEarnings, 2);

        $pl = $this->profitLoss($companyIds, $from, $to);
        $income = $pl['total_income'];
        $expenses = $pl['total_expenses'];
        $netProfit = $pl['net_profit'];

        $periodDays = max(1, Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1);

        $ratio = fn (float $num, float $den) => $den != 0.0 ? round($num / $den, 2) : null;
        $pct = fn (float $num, float $den) => $den != 0.0 ? round($num / $den * 100, 1) : null;

        $values = [
            'current_ratio' => $ratio($currentAssets, $currentLiabilities),
            'quick_ratio' => $ratio($currentAssets - $inventory, $currentLiabilities),
            'cash_ratio' => $ratio($cash, $currentLiabilities),
            'working_capital' => round($currentAssets - $currentLiabilities, 2),
            'net_margin' => $pct($netProfit, $income),
            'expense_ratio' => $pct($expenses, $income),
            'roa' => $pct($netProfit, $totalAssets),
            'roe' => $pct($netProfit, $totalEquity),
            'debt_to_equity' => $ratio($totalLiabilities, $totalEquity),
            'debt_ratio' => $ratio($totalLiabilities, $totalAssets),
            'equity_ratio' => $ratio($totalEquity, $totalAssets),
            'receivables_turnover' => $ratio($income, $receivables),
            'dso' => $income != 0.0 ? round($receivables / ($income / $periodDays)) : null,
        ];

        $targets = $this->ratioTargets($settingsCompany);

        $sections = collect(self::RATIO_DEFINITIONS)->map(fn ($section) => [
            'title' => $section['title'],
            'rows' => collect($section['ratios'])->map(function ($def) use ($values, $targets) {
                $value = $values[$def['key']];
                $min = $targets[$def['key']]['min'];
                $max = $targets[$def['key']]['max'];

                return [
                    'key' => $def['key'],
                    'label' => $def['label'],
                    'formula' => $def['formula'],
                    'format' => $def['format'],
                    'value' => $value,
                    'benchmark' => $this->benchmarkLabel($min, $max, $def['format']),
                    'within' => $value === null || ($min === null && $max === null)
                        ? null
                        : (($min === null || $value >= $min) && ($max === null || $value <= $max)),
                ];
            })->values()->all(),
        ])->values()->all();

        // The company's own ratios slot into their chosen section.
        if ($settingsCompany) {
            $figures = [
                'total_assets' => $totalAssets,
                'current_assets' => $currentAssets,
                'inventory' => $inventory,
                'cash' => $cash,
                'receivables' => $receivables,
                'total_liabilities' => $totalLiabilities,
                'current_liabilities' => $currentLiabilities,
                'total_equity' => $totalEquity,
                'income' => $income,
                'expenses' => $expenses,
                'net_profit' => $netProfit,
            ];

            $sectionTitles = [
                'liquidity' => 'Liquidity', 'profitability' => 'Profitability',
                'leverage' => 'Leverage', 'efficiency' => 'Efficiency', 'custom' => 'Custom',
            ];

            CustomRatio::where('company_id', $settingsCompany->id)
                ->orderBy('label')->get()
                ->each(function ($custom) use (&$sections, $figures, $sectionTitles) {
                    $num = $figures[$custom->numerator] ?? 0.0;
                    $den = $figures[$custom->denominator] ?? 0.0;
                    $value = $den != 0.0
                        ? ($custom->format === '%' ? round($num / $den * 100, 1) : round($num / $den, 2))
                        : null;
                    $min = $custom->target_min;
                    $max = $custom->target_max;

                    $row = [
                        'key' => 'custom_'.$custom->id,
                        'id' => $custom->id,
                        'custom' => true,
                        'label' => $custom->label,
                        'formula' => (self::RATIO_FIGURES[$custom->numerator] ?? $custom->numerator)
                            .' ÷ '.(self::RATIO_FIGURES[$custom->denominator] ?? $custom->denominator),
                        'format' => $custom->format,
                        'value' => $value,
                        'benchmark' => $this->benchmarkLabel($min, $max, $custom->format),
                        'within' => $value === null || ($min === null && $max === null)
                            ? null
                            : (($min === null || $value >= $min) && ($max === null || $value <= $max)),
                    ];

                    $title = $sectionTitles[$custom->section] ?? 'Custom';
                    foreach ($sections as $i => $section) {
                        if ($section['title'] === $title) {
                            $sections[$i]['rows'][] = $row;

                            return;
                        }
                    }
                    $sections[] = ['title' => $title, 'rows' => [$row]];
                });
        }

        return [
            'inputs' => [
                ['label' => 'Total assets', 'value' => $totalAssets],
                ['label' => 'Current assets', 'value' => $currentAssets],
                ['label' => 'Total liabilities', 'value' => $totalLiabilities],
                ['label' => 'Current liabilities', 'value' => $currentLiabilities],
                ['label' => 'Total equity', 'value' => $totalEquity],
                ['label' => 'Income (period)', 'value' => $income],
                ['label' => 'Expenses (period)', 'value' => $expenses],
                ['label' => 'Net profit (period)', 'value' => $netProfit],
            ],
            'sections' => $sections,
        ];
    }

    protected function benchmarkLabel(?float $min, ?float $max, string $format): ?string
    {
        if ($min === null && $max === null) {
            return null;
        }

        $fmt = fn (float $v) => match ($format) {
            '%' => rtrim(rtrim(number_format($v, 1), '0'), '.').'%',
            'days' => round($v).' days',
            'money' => number_format($v, 2),
            default => rtrim(rtrim(number_format($v, 2), '0'), '.'),
        };

        return match (true) {
            $min !== null && $max !== null => $fmt($min).' – '.$fmt($max),
            $min !== null => '≥ '.$fmt($min),
            default => '≤ '.$fmt($max),
        };
    }
}
