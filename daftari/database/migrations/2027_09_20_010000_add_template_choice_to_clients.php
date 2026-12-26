<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            // null = use the company's default template. Short explicit FK
            // names keep MySQL's 64-character identifier limit safe.
            $table->unsignedBigInteger('invoice_template_id')->nullable()->after('document_language');
            $table->unsignedBigInteger('quotation_template_id')->nullable()->after('invoice_template_id');
            $table->foreign('invoice_template_id', 'clients_inv_tpl_fk')->references('id')->on('invoice_templates')->nullOnDelete();
            $table->foreign('quotation_template_id', 'clients_quo_tpl_fk')->references('id')->on('invoice_templates')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropForeign('clients_inv_tpl_fk');
            $table->dropForeign('clients_quo_tpl_fk');
            $table->dropColumn(['invoice_template_id', 'quotation_template_id']);
        });
    }
};
