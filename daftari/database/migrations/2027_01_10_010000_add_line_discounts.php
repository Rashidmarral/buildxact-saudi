<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['invoice_items', 'quotation_items'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                // unit_price keeps meaning "the price actually charged"
                // (net of the discount), so totals, VAT, the ledger and
                // ZATCA XML are untouched. These three only remember what
                // the user entered, so the document can show the discount.
                $t->decimal('list_price', 12, 2)->nullable();
                $t->string('discount_type', 10)->nullable();
                $t->decimal('discount_value', 12, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['invoice_items', 'quotation_items'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['list_price', 'discount_type', 'discount_value']));
        }
    }
};
