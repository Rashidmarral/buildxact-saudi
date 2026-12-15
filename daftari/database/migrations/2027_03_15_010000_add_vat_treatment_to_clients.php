<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            // Null / 'standard' = ordinary 15% (or the line's own rate). The others always zero-rate the sale and
            // carry the ZATCA reason code the invoice XML needs.
            $table->string('vat_treatment', 20)->nullable();
            $table->string('vat_exemption_reason_code', 20)->nullable();
            $table->string('vat_exemption_reason_text', 255)->nullable();
            $table->string('vat_exemption_certificate', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['vat_treatment', 'vat_exemption_reason_code', 'vat_exemption_reason_text', 'vat_exemption_certificate']);
        });
    }
};
