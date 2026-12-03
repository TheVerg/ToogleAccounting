<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Split-currency pay: an employee can be paid part of their salary in a
 * second currency (e.g. 60% ZWG, 40% USD). The salary itself stays in the
 * company's base currency; the split share is converted at the pay-date rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('split_currency', 3)->nullable()->after('pay_currency');
            $table->decimal('split_percent', 5, 2)->nullable()->after('split_currency');
        });

        Schema::table('payroll_items', function (Blueprint $table) {
            $table->json('split')->nullable()->after('lines');
        });

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->json('split_accounts')->nullable()->after('money_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', fn (Blueprint $table) => $table->dropColumn('split_accounts'));
        Schema::table('payroll_items', fn (Blueprint $table) => $table->dropColumn('split'));
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn(['split_currency', 'split_percent']));
    }
};
