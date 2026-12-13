<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales_order_items', 'recurring_invoice_items'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('list_price', 12, 2)->nullable();
                $t->string('discount_type', 10)->nullable();
                $t->decimal('discount_value', 12, 2)->nullable();
            });
        }

        Schema::table('recurring_invoices', function (Blueprint $t) {
            $t->string('customer_po', 100)->nullable();
        });
    }

    public function down(): void
    {
        foreach (['sales_order_items', 'recurring_invoice_items'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['list_price', 'discount_type', 'discount_value']));
        }
        Schema::table('recurring_invoices', fn (Blueprint $t) => $t->dropColumn('customer_po'));
    }
};
