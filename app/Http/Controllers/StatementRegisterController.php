<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\FinancialStatement;
use App\Services\StatementSnapshotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The statement register: generated statements saved as frozen
 * snapshots with a draft -> approved lifecycle. Approved statements
 * are locked; drafts can be soft deleted, while approved statements
 * remain view-only in the register.
 */
class StatementRegisterController extends ReportController
{
    public function register(Request $request): Response
    {
        $companyIds = $this->reportingCompanyIds($request);
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(array_keys(FinancialStatement::TYPES))],
            'status' => ['nullable', Rule::in(['draft', 'approved', 'deleted'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $statements = FinancialStatement::withTrashed()
            ->whereIn('company_id', $companyIds)
            ->with(['company:id,name,parent_id', 'company.parent:id,name', 'generator:id,name', 'approver:id,name', 'deleter:id,name'])
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['status'] ?? null, function ($query, $status) {
                if ($status === 'deleted') {
                    $query->onlyTrashed();
                } else {
                    $query->whereNull('deleted_at')->where('status', $status);
                }
            })
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('period_to', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('period_to', '<=', $to))
            ->orderByDesc('period_to')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('Reports/Register', [
            'statements' => $statements,
            'types' => FinancialStatement::TYPES,
            'filters' => [
                'type' => $filters['type'] ?? '',
                'status' => $filters['status'] ?? '',
                'from' => $filters['from'] ?? '',
                'to' => $filters['to'] ?? '',
            ],
            'canApprove' => $request->user()->can('companies.manage'),
            'viewCurrencies' => $this->reports->lineCurrencies($companyIds),
            'currencyViewTypes' => StatementSnapshotService::CURRENCY_VIEW_TYPES,
            'byCurrencyTypes' => StatementSnapshotService::BY_CURRENCY_TYPES,
        ]);
    }

    public function store(Request $request, StatementSnapshotService $snapshots): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(FinancialStatement::TYPES))],
            'scope' => ['required', Rule::in(['current', 'consolidated'])],
            'currency' => ['nullable', 'string', 'size:3'],
            // 'by_currency': one column per currency plus the base total.
            'layout' => ['nullable', Rule::in(['official', 'by_currency'])],
            'from' => ['nullable', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        $request->merge(['scope' => $data['scope']]);
        [$ids, $label] = $this->scope($request);
        $company = $request->user()->currentCompany;

        // Blank = the official statement in the base currency. A currency =
        // that currency's own books, unconverted; the label carries it so an
        // official and a currency-view statement can both be approved.
        $currency = strtoupper((string) ($data['currency'] ?? '')) ?: null;
        if ($currency) {
            if (! in_array($data['type'], StatementSnapshotService::CURRENCY_VIEW_TYPES, true)) {
                return back()->withErrors(['currency' => 'Only the trial balance, profit & loss, balance sheet and cash flow can be shown in one currency.']);
            }
            if (! in_array($currency, $this->reports->lineCurrencies($ids), true)) {
                return back()->withErrors(['currency' => "There are no {$currency} transactions in this scope."]);
            }
            $label .= ' — '.$currency.' transactions only';
        }

        $byCurrency = ($data['layout'] ?? 'official') === 'by_currency';
        if ($byCurrency) {
            if (! in_array($data['type'], StatementSnapshotService::BY_CURRENCY_TYPES, true)) {
                return back()->withErrors(['layout' => 'Only the trial balance and profit & loss can be laid out by currency so far.']);
            }
            if ($currency) {
                return back()->withErrors(['layout' => 'Choose either one currency or the side-by-side layout, not both.']);
            }
            $label .= ' — '.StatementSnapshotService::BY_CURRENCY_LABEL;
        }

        $snapshot = $byCurrency
            ? $snapshots->buildByCurrency($data['type'], $ids, $data['from'] ?? null, $data['to'], $company)
            : $snapshots->build($data['type'], $ids, $data['from'] ?? null, $data['to'], $company, $currency);

        $statement = FinancialStatement::create([
            'company_id' => $company->id,
            'type' => $data['type'],
            'name' => FinancialStatement::TYPES[$data['type']].' — '.$label.' — '.$data['to'],
            'scope_label' => $label,
            'period_from' => $data['from'] ?? null,
            'period_to' => $data['to'],
            'status' => 'draft',
            'columns' => $snapshot['columns'],
            'lines' => $snapshot['lines'],
            'generated_by' => $request->user()->id,
        ]);

        // Generated from a statement type page? Return there with it selected.
        if ($request->boolean('stay')) {
            return redirect('/statements/'.$data['type'].'?statement='.$statement->id)
                ->with('success', $statement->name.' generated (draft).');
        }

        return redirect()->route('statements.register.show', $statement)
            ->with('success', $statement->name.' generated (draft).');
    }

    public function show(Request $request, FinancialStatement $financialStatement): Response
    {
        abort_unless($this->canViewCompany($request, $financialStatement->company_id), 403);

        return Inertia::render('Reports/RegisterShow', [
            'statement' => $financialStatement->load(['generator:id,name', 'approver:id,name']),
            'canApprove' => $request->user()->can('companies.manage'),
        ]);
    }

    public function approve(Request $request, FinancialStatement $financialStatement): RedirectResponse
    {
        abort_unless($this->canViewCompany($request, $financialStatement->company_id), 403);

        if ($financialStatement->isApproved()) {
            return back()->with('error', 'This statement is already approved.');
        }

        // Four eyes: whoever generated the statement does not approve it,
        // unless they are a system admin (a business may have only one).
        if ((int) $financialStatement->generated_by === $request->user()->id && ! $request->user()->isSystemAdmin()) {
            return back()->with('error', 'You generated this statement, so someone else must approve it.');
        }

        // Only one approved statement per type and period.
        $duplicate = FinancialStatement::where('company_id', $financialStatement->company_id)
            ->where('type', $financialStatement->type)
            ->where('status', 'approved')
            ->whereDate('period_to', $financialStatement->period_to)
            ->where('scope_label', $financialStatement->scope_label)
            ->exists();
        if ($duplicate) {
            return back()->with('error', 'An approved '.FinancialStatement::TYPES[$financialStatement->type].' already exists for this period. Remove it first.');
        }

        $financialStatement->update([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        AuditLog::record('statement_approved', $financialStatement);

        return back()->with('success', $financialStatement->name.' approved and locked.');
    }

    public function destroy(Request $request, FinancialStatement $financialStatement): RedirectResponse
    {
        abort_unless($this->canViewCompany($request, $financialStatement->company_id), 403);

        if ($financialStatement->isApproved()) {
            $data = $request->validate([
                'force' => ['required', 'accepted'],
                'reason' => ['required', 'string', 'max:255'],
            ]);
            AuditLog::record('statement_force_deleted', $financialStatement, [
                'reason' => ['old' => null, 'new' => $data['reason']],
            ]);
        }

        $financialStatement->forceFill(['deleted_by' => $request->user()->id])->save();
        $financialStatement->delete(); // soft delete — stays in the register with deleted_at

        return redirect()->route('statements.register')
            ->with('success', $financialStatement->name.' deleted (kept in the register with a deletion record).');
    }
}
