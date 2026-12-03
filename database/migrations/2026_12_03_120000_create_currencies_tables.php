<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shared currency register (seeded; maintained by the platform admin)
     * and the currencies each company has chosen to transact in. A company's
     * base currency (companies.currency) is always enabled.
     */
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->char('code', 3)->unique();
            $table->string('name');
            $table->string('symbol', 10)->nullable();
            $table->unsignedTinyInteger('decimal_places')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('company_currency', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('currency_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'currency_id']);
        });

        $now = now();
        $register = collect(\App\Models\Currency::SEED);

        // Any code already in use (a company base, an exchange rate) joins the register.
        $inUse = DB::table('companies')->pluck('currency')
            ->merge(DB::table('exchange_rates')->pluck('base_currency'))
            ->merge(DB::table('exchange_rates')->pluck('quote_currency'))
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter(fn ($c) => strlen($c) === 3);
        foreach ($inUse->unique() as $code) {
            if (! $register->has($code)) {
                $register[$code] = [$code, null];
            }
        }

        DB::table('currencies')->insert($register->map(fn ($meta, $code) => [
            'code' => $code, 'name' => $meta[0], 'symbol' => $meta[1], 'decimal_places' => 2,
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ])->values()->all());

        // Existing companies keep every currency they already hold records in,
        // so nothing they have entered becomes unselectable.
        $ids = DB::table('currencies')->pluck('id', 'code');
        $tables = ['invoices', 'expenses', 'payments', 'accounts', 'journal_lines', 'equity_transactions',
            'shareholder_loans', 'dividend_payments'];
        foreach (DB::table('companies')->get(['id', 'currency']) as $company) {
            $codes = collect([$company->currency]);
            foreach ($tables as $table) {
                if (Schema::hasColumn($table, 'currency') && Schema::hasColumn($table, 'company_id')) {
                    $codes = $codes->merge(DB::table($table)->where('company_id', $company->id)
                        ->whereNotNull('currency')->distinct()->pluck('currency'));
                }
            }
            $rows = $codes->map(fn ($c) => $ids[strtoupper(trim((string) $c))] ?? null)->filter()->unique()
                ->map(fn ($id) => ['company_id' => $company->id, 'currency_id' => $id, 'created_at' => $now, 'updated_at' => $now]);
            if ($rows->isNotEmpty()) {
                DB::table('company_currency')->insert($rows->values()->all());
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_currency');
        Schema::dropIfExists('currencies');
    }
};
