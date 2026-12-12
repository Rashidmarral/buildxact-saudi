<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backs the audit:detect-anomalies command's once-a-day dedup — without
 * this, a negative balance or expense spike that's still unresolved
 * tomorrow would send a fresh notification on every scheduled run
 * instead of once per day it's first (still) detected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->date('last_anomaly_alert_sent_at')->nullable()->after('accounting_lock_date');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('last_anomaly_alert_sent_at');
        });
    }
};
