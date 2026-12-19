<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('branch_document_numbering')->default(false);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->string('invoice_prefix', 10)->nullable();
            $table->unsignedInteger('next_invoice_number')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['invoice_prefix', 'next_invoice_number']);
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('branch_document_numbering');
        });
    }
};
