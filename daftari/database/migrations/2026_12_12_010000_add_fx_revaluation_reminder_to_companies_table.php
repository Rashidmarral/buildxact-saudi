<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "FX revaluation... needs a live exchange-rate source" to run fully
 * unattended, which means picking and trusting a third-party rate API —
 * a real cost/reliability decision, not something to bake in silently.
 * The safe, zero-new-dependency version of "automate it": a monthly
 * reminder once the company actually has an open foreign-currency
 * balance to revalue, rather than it being forgotten until someone
 * happens to open the page. Stores "YYYY-MM" of the last period
 * reminded for, so the monthly command never notifies twice for the
 * same period even if it's run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('fx_revaluation_reminder_sent_for', 7)->nullable()->after('staff_lock_date');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('fx_revaluation_reminder_sent_for');
        });
    }
};
