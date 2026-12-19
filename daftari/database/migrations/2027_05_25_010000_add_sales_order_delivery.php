<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('delivery_from_orders_enabled')->default(false);
        });

        Schema::table('delivery_notes', function (Blueprint $table) {
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->nullOnDelete();
        });

        Schema::table('delivery_note_items', function (Blueprint $table) {
            $table->unsignedBigInteger('sales_order_item_id')->nullable();
            $table->foreign('sales_order_item_id', 'dni_sales_order_item_fk')->references('id')->on('sales_order_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_note_items', function (Blueprint $table) {
            $table->dropForeign('dni_sales_order_item_fk');
            $table->dropColumn('sales_order_item_id');
        });
        Schema::table('delivery_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_order_id');
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('delivery_from_orders_enabled');
        });
    }
};
