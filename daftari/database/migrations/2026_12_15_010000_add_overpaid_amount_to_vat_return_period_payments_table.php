<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * External accounts review finding (EX-08/EX-09): a SADAD payment
 * recorded with the wrong date/amount had no way to be corrected —
 * only the whole VAT return period could be deleted and rebuilt from
 * scratch. Lets a payment be removed on its own instead, provided it's
 * the most recent one (recordSadadPayment() already blocks recording a
 * new payment once a period is fully paid, so payments are always
 * recorded in a strictly increasing order — undoing the latest one is
 * always safe). Storing the overpayment amount THIS payment caused at
 * the moment it was recorded (rather than recomputing it later) lets a
 * deletion cleanly subtract back only what it added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vat_return_period_payments', function (Blueprint $table) {
            $table->decimal('overpaid_amount', 12, 2)->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('vat_return_period_payments', function (Blueprint $table) {
            $table->dropColumn('overpaid_amount');
        });
    }
};
