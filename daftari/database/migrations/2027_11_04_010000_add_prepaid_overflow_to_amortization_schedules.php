<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A prepaid schedule may only have so much prepaid to draw on (say 9,000 paid
 * in advance against 66,000 of rent over 36 months). Once that is used up the
 * rest of each period is credited to an accrued-liability account instead, and
 * the period where it runs out is split between the two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('amortization_schedules', function (Blueprint $table) {
            $table->foreignId('overflow_account_id')->nullable()->after('target_account_id')->constrained('accounts')->restrictOnDelete();
            $table->decimal('prepaid_available', 14, 2)->nullable()->after('overflow_account_id');
        });

        Schema::table('amortization_schedule_entries', function (Blueprint $table) {
            $table->decimal('overflow_amount', 14, 2)->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('amortization_schedule_entries', function (Blueprint $table) {
            $table->dropColumn('overflow_amount');
        });

        Schema::table('amortization_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('overflow_account_id');
            $table->dropColumn('prepaid_available');
        });
    }
};
