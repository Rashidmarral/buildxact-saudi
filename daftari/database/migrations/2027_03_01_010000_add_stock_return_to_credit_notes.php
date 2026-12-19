<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $t) {
            $t->boolean('stock_returned')->default(false);
            $t->decimal('stock_return_cost', 14, 2)->default(0);
            $t->foreignId('stock_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
        });

        Schema::table('inventory_cost_layers', function (Blueprint $t) {
            $t->foreignId('credit_note_id')->nullable()->constrained('credit_notes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_cost_layers', function (Blueprint $t) {
            $t->dropConstrainedForeignId('credit_note_id');
        });
        Schema::table('credit_notes', function (Blueprint $t) {
            $t->dropConstrainedForeignId('stock_warehouse_id');
            $t->dropColumn(['stock_returned', 'stock_return_cost']);
        });
    }
};
