<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_vouchers', function (Blueprint $table) {
            $table->boolean('is_customer_refund')->default(false);
        });
        Schema::table('receipt_vouchers', function (Blueprint $table) {
            $table->boolean('is_supplier_refund')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('payment_vouchers', fn (Blueprint $t) => $t->dropColumn('is_customer_refund'));
        Schema::table('receipt_vouchers', fn (Blueprint $t) => $t->dropColumn('is_supplier_refund'));
    }
};
