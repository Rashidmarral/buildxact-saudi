<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['receipt_vouchers', 'payment_vouchers'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                // A customer receipt / supplier payment that pays down the party's
                // carried-forward opening balance instead of an invoice or bill.
                $t->boolean('settles_opening_balance')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach (['receipt_vouchers', 'payment_vouchers'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('settles_opening_balance');
            });
        }
    }
};
