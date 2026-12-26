<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('late_fee_enabled')->default(false);
            $table->string('late_fee_type', 10)->default('fixed'); // fixed | percent
            $table->decimal('late_fee_value', 12, 2)->default(0);
            $table->unsignedSmallInteger('late_fee_grace_days')->default(0);
            $table->decimal('late_fee_vat_rate', 5, 2)->default(15);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('late_fee_invoice_id')->nullable();
            $table->unsignedBigInteger('late_fee_for_invoice_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['late_fee_invoice_id', 'late_fee_for_invoice_id']));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['late_fee_enabled', 'late_fee_type', 'late_fee_value', 'late_fee_grace_days', 'late_fee_vat_rate']));
    }
};
