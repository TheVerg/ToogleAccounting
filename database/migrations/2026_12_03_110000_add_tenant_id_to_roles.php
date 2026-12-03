<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Role definitions per organisation. tenant_id null = a standard role shared
 * as a template; a tenant's own role (custom, or its private copy of a
 * standard role it changed) carries its tenant_id. Existing roles stay
 * standard, so nothing changes for organisations that never customise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->foreignId('tenant_id')->nullable()->after('team_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tenant_id');
        });
    }
};
