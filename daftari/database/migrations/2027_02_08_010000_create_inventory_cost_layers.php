<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A previous attempt on MySQL created this (empty) table before failing on the index name; start clean.
        Schema::dropIfExists('inventory_cost_consumptions');
        Schema::dropIfExists('inventory_cost_layers');

        Schema::create('inventory_cost_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_id')->nullable()->constrained()->nullOnDelete();
            $table->date('received_at');
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('quantity_received', 14, 4);
            $table->decimal('quantity_remaining', 14, 4);
            $table->timestamps();
            $table->index(['item_id', 'quantity_remaining', 'received_at'], 'inv_cost_layers_item_fifo_idx'); // explicit: the auto name exceeds MySQL's 64-char limit
        });

        Schema::create('inventory_cost_consumptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('layer_id')->constrained('inventory_cost_layers')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 14, 4);
            $table->decimal('unit_cost', 14, 4);
            $table->timestamps();
            $table->index('invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_cost_consumptions');
        Schema::dropIfExists('inventory_cost_layers');
    }
};
