<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('mark_reprints_as_copy')->default(false);
        });
        Schema::table('invoices', function (Blueprint $table) {
            // When the invoice PDF was first downloaded from the app (the "original").
            $table->timestamp('first_downloaded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('first_downloaded_at');
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('mark_reprints_as_copy');
        });
    }
};
