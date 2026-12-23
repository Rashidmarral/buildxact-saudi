<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which real bank or cash account a payment made straight against a bill
 * (the foreign-currency route) came out of — the same column invoice payments
 * already carry, so the money shows on that account's own statement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->foreignId('bank_account_id')->nullable()->after('bill_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_account_id');
        });
    }
};
