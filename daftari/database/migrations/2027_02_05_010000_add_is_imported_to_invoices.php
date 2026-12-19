<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // Historical invoices brought over from another system. They were
            // already issued (and reported to ZATCA) there, so they must never
            // be submitted to ZATCA from here.
            $table->boolean('is_imported')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('is_imported');
        });
    }
};
