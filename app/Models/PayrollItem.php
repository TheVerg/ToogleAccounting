<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single employee's computed pay slip within a run: a frozen
 * breakdown of earnings and deductions.
 */
class PayrollItem extends Model
{
    protected $fillable = [
        'payroll_run_id', 'employee_id', 'employee_name', 'job_title', 'currency',
        'basic', 'earnings_total', 'deductions_total', 'gross', 'net', 'employer_costs_total', 'lines', 'split',
    ];

    protected $casts = [
        'basic' => 'decimal:2',
        'earnings_total' => 'decimal:2',
        'deductions_total' => 'decimal:2',
        'gross' => 'decimal:2',
        'net' => 'decimal:2',
        'employer_costs_total' => 'decimal:2',
        'lines' => 'array',
        'split' => 'array',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * The payslip broken down by the currency each part is paid in. An
     * ordinary payslip is one portion; a split payslip is two — the base
     * share in base currency and the split share in its own currency — so
     * PAYE is remitted in the currency the income was paid in.
     *
     * @return array<int, array{currency: string, gross: float, net: float, paye: float, aids_levy: float}>
     */
    public function portions(): array
    {
        $line = fn (string $code) => round((float) collect($this->lines)->where('code', $code)->sum('amount'), 2);

        if (empty($this->split)) {
            return [[
                'currency' => strtoupper((string) $this->currency),
                'gross' => round((float) $this->gross, 2),
                'net' => round((float) $this->net, 2),
                'paye' => $line('paye'),
                'aids_levy' => $line('aids_levy'),
            ]];
        }

        $split = $this->split;
        $portion = fn (array $part, string $currency) => ['currency' => $currency] + array_map(
            fn ($v) => round((float) $v, 2),
            array_intersect_key($part, array_flip(['gross', 'net', 'paye', 'aids_levy'])),
        );

        return array_values(array_filter([
            $portion($split['local'], strtoupper((string) $this->currency)),
            $portion($split['foreign'], $split['currency']),
        ], fn ($p) => abs($p['gross']) >= 0.005 || abs($p['net']) >= 0.005));
    }
}
