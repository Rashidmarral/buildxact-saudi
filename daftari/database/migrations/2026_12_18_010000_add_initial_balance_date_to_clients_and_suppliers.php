<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['clients', 'suppliers'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                // The date the carried-forward balance is "as of" — the entry
                // date of its ledger posting and the due date used to age it.
                $t->date('initial_balance_date')->nullable()->after('initial_balance');
            });
        }
    }

    public function down(): void
    {
        foreach (['clients', 'suppliers'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('initial_balance_date');
            });
        }
    }
};
