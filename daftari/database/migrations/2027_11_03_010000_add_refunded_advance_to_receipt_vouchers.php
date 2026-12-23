<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipt_vouchers', function (Blueprint $table) {
            // The supplier advance this refund returns. Without the link an
            // advance the supplier had already paid back still looked fully
            // available, and could be linked to a bill afterwards.
            $table->foreignId('refunded_advance_id')->nullable()->after('is_supplier_refund')
                ->constrained('payment_vouchers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('receipt_vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refunded_advance_id');
        });
    }
};
