<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every change to an item's quantity in a warehouse, written by the
        // ItemStock model itself, so the stock card has one place to read
        // from whichever screen moved the stock. Short explicit index names
        // keep MySQL's 64-character limit out of the way.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->decimal('quantity_delta', 14, 4);
            $table->decimal('balance_after', 14, 4);
            $table->string('reason', 120)->nullable();
            $table->string('source_type', 120)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['item_id', 'created_at'], 'sm_item_created');
            $table->index(['company_id', 'created_at'], 'sm_company_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
