<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_vouchers', function (Blueprint $table) {
            // The customer deposit this refund hands back. Without the link a
            // refunded deposit still looked fully unapplied, and could be
            // applied to an invoice after the cash had already gone back.
            $table->foreignId('refunded_deposit_id')->nullable()->after('is_customer_refund')
                ->constrained('receipt_vouchers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refunded_deposit_id');
        });
    }
};
