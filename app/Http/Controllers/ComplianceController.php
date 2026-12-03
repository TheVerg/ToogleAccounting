<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\ComplianceAdjustment;
use App\Models\ComplianceDeadline;
use App\Models\ComplianceReturn;
use App\Models\ComplianceTask;
use App\Services\Compliance\ComplianceReturnTypeRegistry;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ComplianceController extends Controller
{
    /**
     * The returns register: every return the company has prepared, newest
     * period first, plus live working papers for any period, the calendar and
     * client tasks. A single return opens on its own page (show).
     */
    public function index(Request $request, ComplianceReturnTypeRegistry $registry): Response|RedirectResponse
    {
        // Old links pointed at /compliance?return_id=N.
        if ($request->filled('return_id')) {
            return redirect()->route('compliance.returns.show', (int) $request->input('return_id'));
        }

        $company = $request->user()->currentCompany;
        $filters = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'tab' => ['nullable', Rule::in(['returns', 'working', 'exceptions', 'calendar', 'tasks'])],
        ]);
        $from = $filters['from'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['to'] ?? now()->endOfMonth()->toDateString();

        return Inertia::render('Compliance/Index', [
            'filters' => compact('from', 'to') + ['tab' => $filters['tab'] ?? 'returns'],
            // Live VAT working papers for any period, without creating a return.
            'workspace' => $registry->default()->build($company, $from, $to),
            'returns' => ComplianceReturn::where('company_id', $company->id)
                ->with(['preparer:id,name', 'approver:id,name'])
                ->orderByDesc('period_to')->orderByDesc('amendment_no')->orderByDesc('id')->get()
                ->map(fn (ComplianceReturn $r) => $this->listRow($r)),
            'deadlines' => ComplianceDeadline::where('company_id', $company->id)
                ->with('assignee:id,name')->orderBy('due_date')->get(),
            'tasks' => ComplianceTask::where('company_id', $company->id)->with('assignee:id,name')->latest()->get(),
            'users' => $company->users()->orderBy('name')->get(['users.id', 'users.name']),
            'returnTypes' => $registry->keys(),
            'deadlineTypes' => ComplianceDeadline::TYPES,
        ]);
    }

    /** One return: its working papers, exceptions, adjustments and history. */
    public function show(Request $request, ComplianceReturn $complianceReturn, ComplianceReturnTypeRegistry $registry): Response
    {
        $this->authorizeReturn($request, $complianceReturn);
        $return = $complianceReturn->load([
            'adjustments', 'events.user:id,name', 'attachments',
            'preparer:id,name', 'reviewer:id,name', 'approver:id,name', 'filer:id,name',
        ]);
        $company = $request->user()->currentCompany;

        // The same type/period/instalment across the original and its amendments.
        $versions = ComplianceReturn::where('company_id', $return->company_id)
            ->where('return_type', $return->return_type)
            ->whereDate('period_from', $return->period_from)
            ->whereDate('period_to', $return->period_to)
            ->where('instalment', $return->instalment)
            ->orderBy('amendment_no')->get(['id', 'amendment_no', 'status', 'filed_at', 'filing_reference']);

        return Inertia::render('Compliance/Return', [
            'complianceReturn' => $this->listRow($return) + [
                'notes' => $return->notes,
                'prepared_at' => $return->prepared_at, 'reviewed_at' => $return->reviewed_at,
                'approved_at' => $return->approved_at, 'filed_at' => $return->filed_at,
                'reviewed_by_name' => $return->reviewer?->name, 'filed_by_name' => $return->filer?->name,
                'prepared_by' => $return->prepared_by,
                'adjustments' => $return->adjustments,
                'events' => $return->events->sortByDesc('id')->values()->map(fn ($e) => [
                    'id' => $e->id, 'action' => $e->action, 'from_status' => $e->from_status, 'to_status' => $e->to_status,
                    'comment' => $e->comment, 'user' => $e->user?->name, 'created_at' => $e->created_at,
                ]),
                'attachments' => $return->attachments,
                'has_workspace' => $return->hasWorkspace(),
            ],
            'workspace' => $this->workspaceFor($return, $registry),
            'versions' => $versions,
            'tasks' => ComplianceTask::where('company_id', $company->id)
                ->where('compliance_return_id', $return->id)->with('assignee:id,name')->latest()->get(),
            'returnTypes' => $registry->keys(),
            'currencies' => $this->currencies($company),
        ]);
    }

    /**
     * Rebuild a draft's working papers from the books as they stand now. A
     * draft always shows live figures, so this records that someone refreshed
     * it (and when) after correcting the books; frozen returns refuse.
     */
    public function recalculate(Request $request, ComplianceReturn $complianceReturn): RedirectResponse
    {
        $this->authorizeReturn($request, $complianceReturn);
        if ($complianceReturn->status !== 'draft') {
            return back()->with('error', 'Only draft returns can be recalculated. Prepared, approved and filed returns keep '
                .'the figures they were signed off on; reopen a prepared return or create an amendment instead.');
        }
        $complianceReturn->events()->create([
            'action' => 'recalculated', 'from_status' => 'draft', 'to_status' => 'draft', 'user_id' => $request->user()->id,
        ]);

        return back()->with('success', 'Working papers recalculated from the current books.');
    }

    /** A printable copy of the return for the file and for the client. */
    public function pdf(Request $request, ComplianceReturn $complianceReturn, ComplianceReturnTypeRegistry $registry): HttpResponse
    {
        $this->authorizeReturn($request, $complianceReturn);
        $return = $complianceReturn->load(['company', 'adjustments', 'events.user:id,name',
            'preparer:id,name', 'reviewer:id,name', 'approver:id,name', 'filer:id,name']);

        $filename = Str::slug(implode('-', array_filter([
            $return->company->code, $return->return_type, $return->instalment ? 'qpd'.$return->instalment : null,
            $return->period_from->format('Y-m-d'), 'to', $return->period_to->format('Y-m-d'),
            $return->amendment_no ? 'amendment-'.$return->amendment_no : null,
        ]))).'.pdf';

        return Pdf::loadView('exports.compliance-return', [
            'return' => $return,
            'workspace' => $this->workspaceFor($return, $registry),
            'logo' => $this->logoDataUri(),
        ])->setPaper('a4', 'landscape')->download($filename);
    }

    public function store(Request $request, ComplianceReturnTypeRegistry $registry): RedirectResponse
    {
        $company = $request->user()->currentCompany;

        // The filing deadline's relationship to the period is a property of the
        // return type. A QPD falls due inside the year it estimates, so a blanket
        // `after_or_equal:period_to` would make it impossible to record.
        $type = (string) $request->input('return_type');
        $workspace = $registry->has($type) ? $registry->for($type) : null;
        $instalments = $workspace?->instalments() ?? 1;

        $data = $request->validate([
            'return_type' => ['required', Rule::in($registry->keys())],
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from'],
            'due_date' => array_filter(['required', 'date',
                $workspace?->dueDateFollowsPeriod() ? 'after_or_equal:period_to' : null]),
            'instalment' => $instalments > 1
                ? ['required', 'integer', 'min:1', 'max:'.$instalments]
                : ['nullable', 'integer', 'in:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $data['instalment'] = $instalments > 1 ? (int) $data['instalment'] : 0;

        if ($existing = $this->existingReturn($company->id, $data)) {
            return $this->openExisting($existing, $data);
        }

        try {
            $return = DB::transaction(function () use ($company, $data, $request) {
                $return = ComplianceReturn::create($data + ['company_id' => $company->id]);
                $return->events()->create(['action' => 'created', 'to_status' => 'draft', 'user_id' => $request->user()->id]);
                ComplianceDeadline::updateOrCreate(
                    ['company_id' => $company->id, 'return_type' => $data['return_type'], 'period_from' => $data['period_from'],
                        'period_to' => $data['period_to'], 'instalment' => $data['instalment']],
                    ['due_date' => $data['due_date'], 'compliance_return_id' => $return->id, 'status' => 'open']
                );
                return $return;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->openExisting($this->existingReturn($company->id, $data), $data);
        }

        return redirect()->route('compliance.returns.show', $return)->with('success', 'Compliance return workspace created.');
    }

    public function addAdjustment(Request $request, ComplianceReturn $complianceReturn): RedirectResponse
    {
        $this->authorizeReturn($request, $complianceReturn);
        if ($complianceReturn->status !== 'draft') {
            return back()->with('error', 'Adjustments are locked after preparation. Reopen the return before changing adjustments.');
        }
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3', Rule::in($complianceReturn->company->enabledCurrencyCodes())],
            'category' => ['required', Rule::in(['imported_goods', 'imported_services', 'vat_withholding', 'output_adjustment', 'input_adjustment', 'other'])],
            'description' => ['required', 'string', 'max:255'],
            'tax_amount' => ['required', 'numeric', 'between:-999999999999.99,999999999999.99'],
        ]);
        $complianceReturn->adjustments()->create($data + ['currency' => strtoupper($data['currency']), 'created_by' => $request->user()->id]);
        return back()->with('success', 'VAT adjustment added.');
    }

    public function deleteAdjustment(Request $request, ComplianceReturn $complianceReturn, ComplianceAdjustment $adjustment): RedirectResponse
    {
        $this->authorizeReturn($request, $complianceReturn);
        if ($adjustment->compliance_return_id !== $complianceReturn->id || $complianceReturn->status !== 'draft') {
            return back()->with('error', 'This adjustment cannot be removed because it does not belong to this draft return or the return is locked.');
        }
        $adjustment->delete();
        return back()->with('success', 'Adjustment removed.');
    }

    public function transition(Request $request, ComplianceReturn $complianceReturn, ComplianceReturnTypeRegistry $registry): RedirectResponse
    {
        $this->authorizeReturn($request, $complianceReturn);
        $data = $request->validate([
            'action' => ['required', Rule::in(['prepare', 'review', 'approve', 'file', 'reopen'])],
            'comment' => ['nullable', 'string', 'max:1000'],
            'filing_reference' => ['nullable', 'string', 'max:255'],
            'acknowledgement' => ['nullable', 'file', 'max:10240', 'mimes:pdf,png,jpg,jpeg'],
        ]);
        $action = $data['action'];

        // Returns of a type that no longer has a working-paper builder are
        // read-only: advancing one would sign off VAT workings, lock the period
        // and archive a VAT evidence pack against the wrong obligation.
        if (! $complianceReturn->hasWorkspace() && $action !== 'reopen') {
            return back()->with('error',
                $complianceReturn->return_type.' has no working papers in this version, so it cannot be prepared, '
                .'approved or filed. Track it on the compliance calendar and file it directly with ZIMRA.'
            );
        }

        if (in_array($action, ['review', 'approve', 'file'], true)) {
            abort_unless($request->user()->can('compliance.review'), 403);
        }
        $map = [
            'prepare' => ['draft', 'prepared'], 'review' => ['prepared', 'reviewed'],
            'approve' => ['reviewed', 'approved'], 'file' => ['approved', 'filed'],
            'reopen' => ['prepared', 'draft'],
        ];
        [$expected, $next] = $map[$action];
        if ($complianceReturn->status !== $expected) {
            return back()->with('error', "Return must be {$expected} before it can be {$action}d.");
        }
        if (in_array($action, ['review', 'approve'], true)) {
            if ((int) $complianceReturn->prepared_by === (int) $request->user()->id) {
                return back()->with('error', 'Maker-checker control requires another user to review and approve this return.');
            }
        }
        if ($action === 'file') {
            if (blank($data['filing_reference'] ?? null)) {
                return back()->with('error', 'Enter the TaRMS filing or acknowledgement reference before marking the return as filed.');
            }
        }

        $workspace = $registry->for($complianceReturn->return_type);

        $snapshot = null;
        if ($action === 'prepare') {
            $snapshot = $workspace->build(
                $complianceReturn->company,
                $complianceReturn->period_from->toDateString(),
                $complianceReturn->period_to->toDateString(),
                $complianceReturn,
            );
            $blockers = collect($snapshot['exceptions'])->where('severity', 'blocking');
            if ($blockers->isNotEmpty()) {
                $references = $blockers->pluck('reference')->unique()->implode(', ');

                return back()->with('error',
                    'Preparation blocked by '.$blockers->count().' reconciliation exception(s): '.$references.'. Open the Exceptions tab to resolve them.'
                );
            }
        }

        // Inside the transaction: the proof of filing and the filed status must
        // commit together, or a failed upload leaves a return marked filed with
        // no acknowledgement behind it.
        DB::transaction(function () use ($request, $complianceReturn, $action, $next, $data, $snapshot, $workspace) {
            $old = $complianceReturn->status;
            $updates = ['status' => $next];
            if ($action === 'prepare') {
                $updates += ['snapshot' => $snapshot, 'prepared_by' => $request->user()->id, 'prepared_at' => now()];
            } elseif ($action === 'review') {
                $updates += ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()];
            } elseif ($action === 'approve') {
                $updates += ['approved_by' => $request->user()->id, 'approved_at' => now()];
                // Per type: two locking returns for one period would mean whichever
                // is approved first freezes the other's ability to correct anything.
                if ($workspace->locksPeriodOnApproval()) {
                    $lockDate = $complianceReturn->period_to->copy()->addDay();
                    if (! $complianceReturn->company->locked_before || $lockDate->gt($complianceReturn->company->locked_before)) {
                        $complianceReturn->company->update(['locked_before' => $lockDate]);
                    }
                }
            } elseif ($action === 'file') {
                $updates += ['filed_by' => $request->user()->id, 'filed_at' => now(), 'filing_reference' => $data['filing_reference']];
                ComplianceDeadline::where('compliance_return_id', $complianceReturn->id)->update(['status' => 'completed', 'completed_at' => now()]);
            }
            $complianceReturn->update($updates);
            $complianceReturn->events()->create(['action' => $action, 'from_status' => $old, 'to_status' => $next, 'comment' => $data['comment'] ?? null, 'user_id' => $request->user()->id]);

            if ($request->hasFile('acknowledgement')) {
                Attachment::storeFor($complianceReturn, $request->file('acknowledgement'), $complianceReturn->company_id, $request->user()->id);
            }
        });

        return back()->with('success', 'Return moved to '.$next.'.');
    }

    public function storeDeadline(Request $request): RedirectResponse
    {
        $company = $request->user()->currentCompany;
        $data = $request->validate([
            // Constrained, not free text: a "QPD1" deadline would never reconcile
            // against a "QPD" return or roll up on the accountant dashboard.
            'return_type' => ['required', Rule::in(ComplianceDeadline::TYPES)], 'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from'], 'due_date' => ['required', 'date'],
            // Deliberately no `after_or_equal:period_to`: a QPD falls due inside
            // the year it estimates.
            'instalment' => ['nullable', 'integer', 'min:0', 'max:4'],
            'assigned_to' => ['nullable', 'integer', Rule::exists('company_user', 'user_id')->where('company_id', $company->id)],
        ]);
        $data['instalment'] = (int) ($data['instalment'] ?? 0);
        ComplianceDeadline::updateOrCreate(
            ['company_id' => $company->id, 'return_type' => $data['return_type'], 'period_from' => $data['period_from'],
                'period_to' => $data['period_to'], 'instalment' => $data['instalment']],
            $data + ['company_id' => $company->id]
        );
        return back()->with('success', 'Compliance deadline saved.');
    }

    public function amend(Request $request, ComplianceReturn $complianceReturn): RedirectResponse
    {
        $this->authorizeReturn($request, $complianceReturn);
        if (! in_array($complianceReturn->status, ['approved', 'filed'], true)) {
            return back()->with('error', 'Only approved or filed returns can be amended.');
        }
        $amendment = DB::transaction(function () use ($request, $complianceReturn) {
            $next = ComplianceReturn::where('company_id', $complianceReturn->company_id)
                ->where('return_type', $complianceReturn->return_type)
                ->whereDate('period_from', $complianceReturn->period_from)
                ->whereDate('period_to', $complianceReturn->period_to)
                ->where('instalment', $complianceReturn->instalment)->max('amendment_no') + 1;
            $amendment = ComplianceReturn::create([
                'company_id' => $complianceReturn->company_id, 'return_type' => $complianceReturn->return_type,
                'period_from' => $complianceReturn->period_from, 'period_to' => $complianceReturn->period_to,
                'instalment' => $complianceReturn->instalment,
                'due_date' => now()->addDays(7), 'status' => 'draft', 'amendment_no' => $next,
                'amends_return_id' => $complianceReturn->id, 'notes' => 'Amendment to return #'.$complianceReturn->id,
            ]);
            foreach ($complianceReturn->adjustments as $adjustment) {
                $amendment->adjustments()->create($adjustment->only(['currency', 'category', 'description', 'tax_amount']) + ['created_by' => $request->user()->id]);
            }
            $amendment->events()->create(['action' => 'amendment_created', 'to_status' => 'draft', 'comment' => 'Amends return #'.$complianceReturn->id, 'user_id' => $request->user()->id]);
            return $amendment;
        });
        return redirect()->route('compliance.returns.show', $amendment)->with('success', 'Amendment workspace created.');
    }

    public function storeTask(Request $request): RedirectResponse
    {
        $company = $request->user()->currentCompany;
        $data = $request->validate([
            'compliance_return_id' => ['nullable', Rule::exists('compliance_returns', 'id')->where('company_id', $company->id)],
            'type' => ['required', Rule::in(['missing_document', 'client_query', 'checklist'])],
            'title' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:2000'],
            'due_date' => ['nullable', 'date'],
            'assigned_to' => ['nullable', 'integer', Rule::exists('company_user', 'user_id')->where('company_id', $company->id)],
        ]);
        ComplianceTask::create($data + ['company_id' => $company->id, 'requested_by' => $request->user()->id]);
        return back()->with('success', 'Compliance task created.');
    }

    public function completeTask(Request $request, ComplianceTask $task): RedirectResponse
    {
        abort_unless($task->company_id === $request->user()->current_company_id, 403);
        $task->update(['status' => 'completed', 'completed_at' => now()]);
        return back()->with('success', 'Compliance task completed.');
    }

    /** What the returns register shows for one return. */
    protected function listRow(ComplianceReturn $r): array
    {
        return [
            'id' => $r->id, 'return_type' => $r->return_type, 'instalment' => $r->instalment,
            'period_from' => $r->period_from->toDateString(), 'period_to' => $r->period_to->toDateString(),
            'due_date' => $r->due_date?->toDateString(), 'status' => $r->status,
            'amendment_no' => $r->amendment_no, 'amends_return_id' => $r->amends_return_id,
            'headline' => $r->headline(),
            'filing_reference' => $r->filing_reference, 'filed_at' => $r->filed_at?->toDateString(),
            'prepared_by_name' => $r->preparer?->name, 'approved_by_name' => $r->approver?->name,
            'overdue' => ! in_array($r->status, ['filed'], true) && $r->due_date?->lt(today()),
            'has_snapshot' => ! empty($r->snapshot),
        ];
    }

    /** Frozen snapshot once prepared; live figures while still a draft. */
    protected function workspaceFor(ComplianceReturn $return, ComplianceReturnTypeRegistry $registry): array
    {
        if ($return->isFrozen()) {
            return $return->snapshot;
        }
        $builder = $registry->has($return->return_type) ? $registry->for($return->return_type) : $registry->default();

        return $builder->build($return->company, $return->period_from->toDateString(), $return->period_to->toDateString(), $return);
    }

    /** Currencies an adjustment may be booked in: the company's enabled currencies. */
    protected function currencies($company): array
    {
        return $company->enabledCurrencyCodes();
    }

    protected function authorizeReturn(Request $request, ComplianceReturn $return): void
    {
        abort_unless($return->company_id === $request->user()->current_company_id, 403);
    }

    /** The original (non-amendment) return for this type, period and instalment. */
    protected function existingReturn(int $companyId, array $data): ?ComplianceReturn
    {
        return ComplianceReturn::query()
            ->where('company_id', $companyId)
            ->where('return_type', $data['return_type'])
            ->whereDate('period_from', $data['period_from'])
            ->whereDate('period_to', $data['period_to'])
            ->where('instalment', $data['instalment'])
            ->where('amendment_no', 0)
            ->first();
    }

    protected function openExisting(?ComplianceReturn $existing, array $data): RedirectResponse
    {
        abort_unless($existing !== null, 409, 'This return already exists but could not be opened.');
        $label = $data['return_type'].($data['instalment'] ? ' instalment '.$data['instalment'] : '');

        return redirect()->route('compliance.returns.show', $existing)
            ->with('error', 'A '.$label.' return already exists for this reporting period. The existing return has been opened.');
    }
}
