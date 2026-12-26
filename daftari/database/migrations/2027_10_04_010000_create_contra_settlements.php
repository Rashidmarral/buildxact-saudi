<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contra_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('date');
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('issued');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('contra_settlement_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contra_settlement_id')->constrained()->cascadeOnDelete();
            // Exactly one of the two is set: the invoice payment or bill payment this offset created.
            $table->unsignedBigInteger('invoice_payment_id')->nullable();
            $table->unsignedBigInteger('bill_payment_id')->nullable();
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contra_settlement_allocations');
        Schema::dropIfExists('contra_settlements');
    }
};
