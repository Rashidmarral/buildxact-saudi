<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opt-in: under standard costing, post the gap between what a bill paid for
 * stock and the item's standard cost to a Purchase Price Variance account,
 * so the Inventory account stays at standard cost and agrees with the stock
 * valuation. Off by default — turning it on changes how new bills post.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('inventory_ppv_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('inventory_ppv_enabled'));
    }
};
