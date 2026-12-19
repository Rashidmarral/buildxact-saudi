<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->decimal('mileage_rate', 8, 2)->nullable();
            $t->decimal('per_diem_rate', 10, 2)->nullable();
        });
        Schema::table('expense_claim_items', function (Blueprint $t) {
            $t->string('kind', 20)->default('expense');
            $t->decimal('quantity', 10, 2)->nullable();
            $t->decimal('unit_rate', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('expense_claim_items', fn (Blueprint $t) => $t->dropColumn(['kind', 'quantity', 'unit_rate']));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['mileage_rate', 'per_diem_rate']));
    }
};
