<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The private key of a certificate renewal in progress. Saved before ZIMRA is
 * asked for the certificate, so the key behind a certificate ZIMRA issues is
 * never held only in memory.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_devices', function (Blueprint $table) {
            $table->text('renewal_private_key')->nullable()->after('private_key');
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_devices', fn (Blueprint $table) => $table->dropColumn('renewal_private_key'));
    }
};
