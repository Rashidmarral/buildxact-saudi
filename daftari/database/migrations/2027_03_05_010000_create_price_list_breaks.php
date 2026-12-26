<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_list_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->decimal('min_quantity', 12, 2);
            $table->decimal('price', 14, 2);
            $table->timestamps();
            $table->unique(['price_list_id', 'item_id', 'min_quantity'], 'plb_list_item_qty_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_list_breaks');
    }
};
