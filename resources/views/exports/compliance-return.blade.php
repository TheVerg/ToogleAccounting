@php
    $fmt = fn ($value) => number_format((float) $value, 2);
    $cell = function ($row, $column) use ($fmt) {
        $value = $row[$column['key']] ?? '';
        if (($column['format'] ?? 'text') === 'money') {
            return trim(($row['currency'] ?? '').' '.$fmt($value));
        }
        return $value;
    };
    $rows = $workspace['rows'] ?? $workspace['schedules'] ?? [];
    $columns = $workspace['columns'] ?? [];
    $title = $return->return_type.($return->instalment ? ' instalment '.$return->instalment : '')
        .($return->amendment_no ? ' — amendment '.$return->amendment_no : '');
    $frozen = $return->isFrozen();
    $signoff = [
        ['Prepared', $return->preparer?->name, $return->prepared_at],
        ['Reviewed', $return->reviewer?->name, $return->reviewed_at],
        ['Approved', $return->approver?->name, $return->approved_at],
        ['Filed', $return->filer?->name, $return->filed_at],
    ];
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1e293b; }
        .header { width: 100%; border-bottom: 1px solid #cbd5e1; padding-bottom: 8px; margin-bottom: 10px; }
        .logo { width: 160px; height: 58px; object-fit: contain; }
        h1 { font-size: 16px; margin: 0 0 2px; color: #122036; }
        h2 { font-size: 11px; text-transform: uppercase; letter-spacing: 1px; color: #475569; margin: 16px 0 6px; }
        .meta { color: #64748b; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; text-transform: uppercase; font-size: 8px; letter-spacing: 1px;
             color: #64748b; border-bottom: 1px solid #cbd5e1; padding: 4px 5px; }
        td { padding: 4px 5px; border-bottom: 0.5px solid #e2e8f0; vertical-align: top; }
        .num { text-align: right; }
        .strong { font-weight: bold; }
        .facts td { border: 0; padding: 1px 12px 1px 0; }
        .facts .label { color: #64748b; width: 110px; }
        .banner { padding: 6px 8px; margin-bottom: 8px; border: 1px solid #fcd34d; background: #fffbeb; color: #92400e; }
        .blocking { color: #b91c1c; font-weight: bold; }
        .warning { color: #b45309; }
        .foot { margin-top: 18px; color: #94a3b8; font-size: 8px; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            @if (! empty($logo))
                <td style="width: 180px; border: 0; padding: 0;"><img class="logo" src="{{ $logo }}" alt="Logo"></td>
            @endif
            <td style="border: 0; padding: 0;">
                <h1>{{ $title }}</h1>
                <p class="meta">{{ $return->company->name }}@if ($return->company->tax_number) · Tax number {{ $return->company->tax_number }}@endif</p>
                <p class="meta">Period {{ $return->period_from->format('d M Y') }} – {{ $return->period_to->format('d M Y') }}
                    · Due {{ $return->due_date?->format('d M Y') ?? '—' }} · Status <strong>{{ strtoupper($return->status) }}</strong></p>
            </td>
        </tr>
    </table>

    @unless ($frozen)
        <div class="banner">DRAFT — these figures are calculated live from the books on {{ now()->format('d M Y H:i') }}
            and will change until the return is prepared. Do not file from a draft.</div>
    @endunless

    <table class="facts">
        @if ($return->filing_reference)
            <tr><td class="label">ZIMRA reference</td><td class="strong">{{ $return->filing_reference }}</td></tr>
        @endif
        @if ($return->amends)
            <tr><td class="label">Amends</td><td>Return #{{ $return->amends_return_id }}</td></tr>
        @endif
        @if ($frozen && ! empty($workspace['generated_at']))
            <tr><td class="label">Figures frozen</td><td>{{ \Illuminate\Support\Carbon::parse($workspace['generated_at'])->format('d M Y H:i') }}</td></tr>
        @endif
        @if ($return->notes)
            <tr><td class="label">Notes</td><td>{{ $return->notes }}</td></tr>
        @endif
    </table>

    @if (! empty($workspace['summary']))
        <h2>Summary</h2>
        <table>
            <tr>
                @foreach ($workspace['summary'] as $item)
                    <td style="border: 0;">
                        <div class="meta" style="font-size: 8px; text-transform: uppercase;">{{ $item['label'] }}</div>
                        <div class="strong" style="font-size: 12px;">
                            {{ ($item['format'] ?? '') === 'money' ? trim(($item['currency'] ?? '').' '.$fmt($item['value'])) : $item['value'] }}
                        </div>
                    </td>
                @endforeach
            </tr>
        </table>
    @endif

    <h2>{{ $workspace['label'] ?? 'Working papers' }}</h2>
    <table>
        <thead>
            <tr>
                @foreach ($columns as $column)
                    <th class="{{ ($column['align'] ?? '') === 'right' ? 'num' : '' }}">{{ $column['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach ($columns as $column)
                        <td class="{{ ($column['align'] ?? '') === 'right' ? 'num' : '' }} {{ ! empty($column['emphasis']) ? 'strong' : '' }}">{{ $cell($row, $column) }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ max(count($columns), 1) }}">No figures for this period.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($return->adjustments->isNotEmpty())
        <h2>Adjustments</h2>
        <table>
            <thead><tr><th>Category</th><th>Description</th><th>Currency</th><th class="num">Tax amount</th></tr></thead>
            <tbody>
                @foreach ($return->adjustments as $adjustment)
                    <tr>
                        <td>{{ str_replace('_', ' ', $adjustment->category) }}</td>
                        <td>{{ $adjustment->description }}</td>
                        <td>{{ $adjustment->currency }}</td>
                        <td class="num">{{ $fmt($adjustment->tax_amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Exceptions</h2>
    @if (empty($workspace['exceptions']))
        <p>No reconciliation exceptions.</p>
    @else
        <table>
            <thead><tr><th>Severity</th><th>Reference</th><th>Message</th><th class="num">Amount</th></tr></thead>
            <tbody>
                @foreach ($workspace['exceptions'] as $e)
                    <tr>
                        <td class="{{ $e['severity'] }}">{{ $e['severity'] }}</td>
                        <td>{{ $e['reference'] }}</td>
                        <td>{{ $e['message'] }}</td>
                        <td class="num">{{ ! empty($e['currency']) ? $e['currency'].' '.$fmt($e['amount'] ?? 0) : '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Sign-off</h2>
    <table>
        <thead><tr><th>Step</th><th>By</th><th>On</th></tr></thead>
        <tbody>
            @foreach ($signoff as [$step, $name, $at])
                <tr><td>{{ $step }}</td><td>{{ $name ?? '—' }}</td><td>{{ $at?->format('d M Y H:i') ?? '—' }}</td></tr>
            @endforeach
        </tbody>
    </table>

    <h2>History</h2>
    <table>
        <thead><tr><th>Date</th><th>Action</th><th>Status</th><th>By</th><th>Comment</th></tr></thead>
        <tbody>
            @foreach ($return->events->sortBy('id') as $event)
                <tr>
                    <td>{{ $event->created_at?->format('d M Y H:i') }}</td>
                    <td>{{ str_replace('_', ' ', $event->action) }}</td>
                    <td>{{ $event->from_status ? $event->from_status.' → ' : '' }}{{ $event->to_status }}</td>
                    <td>{{ $event->user?->name ?? '—' }}</td>
                    <td>{{ $event->comment }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="foot">Prepared in Toggle Accounting for filing on ZIMRA TaRMS. Generated {{ now()->format('d M Y H:i') }}.
        This document is a working copy; the return of record is the one submitted on TaRMS.</p>
</body>
</html>
