<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Users and companies without a tenant used to see every organisation,
     * because the tenant filter skipped tenant-less users. They are the
     * platform team's own (admin@toggle.com and the companies it created),
     * so they move into one "Toggle (platform)" organisation. Clients'
     * rows already carry their tenant and are not touched. Shared rows
     * (standard roles, auto-fetched exchange rates) stay tenant-less.
     */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('is_platform')->default(false)->after('is_active');
        });

        $orphans = DB::table('users')->whereNull('tenant_id')->exists()
            || DB::table('companies')->whereNull('tenant_id')->exists();
        if (! $orphans) {
            return;
        }

        $now = now();
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Toggle (platform)', 'is_active' => true, 'is_platform' => true,
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);

        DB::table('users')->whereNull('tenant_id')->update(['tenant_id' => $tenantId]);
        DB::table('companies')->whereNull('tenant_id')->update(['tenant_id' => $tenantId]);
    }

    public function down(): void
    {
        $platform = DB::table('tenants')->where('is_platform', true)->value('id');
        if ($platform) {
            DB::table('users')->where('tenant_id', $platform)->update(['tenant_id' => null]);
            DB::table('companies')->where('tenant_id', $platform)->update(['tenant_id' => null]);
            DB::table('tenants')->where('id', $platform)->delete();
        }
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('is_platform'));
    }
};
