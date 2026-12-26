<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotation_items', function (Blueprint $table) {
            // An optional extra the client may take or leave. It only counts
            // toward the quotation's totals once optional_accepted is true.
            $table->boolean('is_optional')->default(false)->after('sort_order');
            $table->boolean('optional_accepted')->default(false)->after('is_optional');
        });
    }

    public function down(): void
    {
        Schema::table('quotation_items', function (Blueprint $table) {
            $table->dropColumn(['is_optional', 'optional_accepted']);
        });
    }
};
