<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic fiscal-day close becomes a per-device (per-company) choice of
 * the organisation's owner instead of one server-wide switch. ZIMRA allows
 * a fiscal day to stay open for at most 24 hours, so it defaults to on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_devices', function (Blueprint $table) {
            $table->boolean('auto_close_enabled')->default(true)->after('status');
            $table->string('auto_close_time', 5)->default('23:30')->after('auto_close_enabled');
            // Last automatic close that could not complete, shown on the page
            // until a later close (automatic or manual) succeeds.
            $table->text('auto_close_error')->nullable()->after('auto_close_time');
            $table->timestamp('auto_close_failed_at')->nullable()->after('auto_close_error');
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_devices', function (Blueprint $table) {
            $table->dropColumn(['auto_close_enabled', 'auto_close_time', 'auto_close_error', 'auto_close_failed_at']);
        });
    }
};
