<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // 'half_up' matches PHP's own plain round()'s default
            // behaviour exactly, so every existing company (and every
            // existing test that creates one without setting this)
            // keeps computing identical vat_amount/line_total figures to
            // before this column existed.
            $table->string('rounding_mode')->default('half_up')->after('negative_number_format');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('rounding_mode');
        });
    }
};
