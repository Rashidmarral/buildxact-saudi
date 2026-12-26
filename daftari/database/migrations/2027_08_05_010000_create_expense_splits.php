<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('expense_id');
            $table->unsignedBigInteger('expense_category_id')->nullable();
            // Net (before VAT) share booked to this category, and the
            // tax-inclusive amount the user typed in.
            $table->decimal('amount', 14, 2);
            $table->decimal('gross_amount', 14, 2);
            $table->timestamps();

            $table->foreign('expense_id', 'expense_splits_expense_fk')->references('id')->on('expenses')->cascadeOnDelete();
            $table->foreign('expense_category_id', 'expense_splits_category_fk')->references('id')->on('expense_categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_splits');
    }
};
