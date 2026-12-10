<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('journal_entries')
            ->whereNotNull('reversal_of_id')
            ->groupBy('reversal_of_id')
            ->havingRaw('COUNT(*) > 1')
            ->first(['reversal_of_id']);

        if ($duplicate) {
            throw new RuntimeException(
                "Journal entry {$duplicate->reversal_of_id} has multiple reversals. Reconcile them before adding the unique index."
            );
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->unique('reversal_of_id');
        });
    }

    public function down(): void
    {
        // InnoDB can replace its implicit foreign-key index with the unique index.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            && ! Schema::hasIndex('journal_entries', 'journal_entries_reversal_of_id_index')) {
            Schema::table('journal_entries', function (Blueprint $table) {
                $table->index('reversal_of_id');
            });
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropUnique(['reversal_of_id']);
        });
    }
};
