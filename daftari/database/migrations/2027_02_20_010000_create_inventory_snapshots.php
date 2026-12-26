<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('snapshot_date');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('warehouse_id');
            // The name and SKU are copied so history stays readable after an item is merged or deleted.
            $table->string('item_name');
            $table->string('sku')->nullable();
            $table->string('warehouse_name')->nullable();
            $table->decimal('quantity', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('value', 15, 2)->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'snapshot_date', 'item_id', 'warehouse_id'], 'inventory_snapshots_unique');
            $table->index(['company_id', 'snapshot_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_snapshots');
    }
};
