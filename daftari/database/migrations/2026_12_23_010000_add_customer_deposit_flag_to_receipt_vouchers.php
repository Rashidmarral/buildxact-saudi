<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipt_vouchers', function (Blueprint $table) {
            $table->boolean('is_customer_deposit')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('receipt_vouchers', fn (Blueprint $table) => $table->dropColumn('is_customer_deposit'));
    }
};
