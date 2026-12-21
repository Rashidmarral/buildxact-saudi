<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FIFO layers were only ever used up by invoices. A POS sale or a stock
 * write-down now uses them too, so a consumption row can belong to either an
 * invoice (invoice_id, as before) or another source (source_type + source_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_cost_consumptions', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_id')->nullable()->change();
            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->index(['source_type', 'source_id'], 'inv_cost_cons_source_idx');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_cost_consumptions', function (Blueprint $table) {
            $table->dropIndex('inv_cost_cons_source_idx');
            $table->dropColumn(['source_type', 'source_id']);
        });
    }
};
