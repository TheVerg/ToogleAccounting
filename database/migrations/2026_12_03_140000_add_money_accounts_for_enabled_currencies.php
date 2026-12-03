<?php

use App\Models\Company;
use App\Services\ChartOfAccountsService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Companies already enabled for a currency (by the currency register
     * migration) get cash and bank accounts in it, as enabling one on
     * Settings > Currencies now does. Adds accounts only; never removes.
     */
    public function up(): void
    {
        $chart = app(ChartOfAccountsService::class);
        Company::withoutGlobalScopes()->whereNull('deleted_at')->each(fn (Company $company) => $chart->ensureCurrencyAccounts($company));
    }

    public function down(): void
    {
        // Accounts may have been posted to since; leave them.
    }
};
