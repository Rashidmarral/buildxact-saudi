<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['receipt_vouchers', 'payment_vouchers'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->date('cheque_bounced_at')->nullable()->after('cheque_cleared_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['receipt_vouchers', 'payment_vouchers'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->dropColumn('cheque_bounced_at');
            });
        }
    }
};
