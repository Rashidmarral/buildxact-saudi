<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->boolean('reverse_charge')->default(false)->after('stock_received');
            $table->decimal('reverse_charge_vat', 14, 2)->default(0)->after('reverse_charge');
        });

        Schema::table('vat_return_periods', function (Blueprint $table) {
            $table->decimal('import_vat', 14, 2)->default(0);
            $table->decimal('reverse_charge_vat', 14, 2)->default(0);
            $table->json('boxes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bills', fn (Blueprint $t) => $t->dropColumn(['reverse_charge', 'reverse_charge_vat']));
        Schema::table('vat_return_periods', fn (Blueprint $t) => $t->dropColumn(['import_vat', 'reverse_charge_vat', 'boxes']));
    }
};
