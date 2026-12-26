<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('early_payment_discount_enabled')->default(false);
            $t->decimal('early_discount_percent', 5, 2)->nullable();
            $t->unsignedSmallInteger('early_discount_days')->nullable();
        });
        Schema::table('invoices', function (Blueprint $t) {
            $t->decimal('early_discount_percent', 5, 2)->nullable();
            $t->unsignedSmallInteger('early_discount_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['early_discount_percent', 'early_discount_days']));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['early_payment_discount_enabled', 'early_discount_percent', 'early_discount_days']));
    }
};
