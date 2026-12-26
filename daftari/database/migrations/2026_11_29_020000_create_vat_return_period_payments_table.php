<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Add a 'Record SADAD Payment' button. It must generate the Netting
 * Journal Entry (Debit VAT Output / Credit VAT Input) and the Payment
 * Entry (Debit VAT Output / Credit Bank), and show the remaining
 * balance" — a filed VatReturnPeriod's amount_payable was never actually
 * settled anywhere: there was no way to record that it had been paid to
 * ZATCA via SADAD, and VAT_OUTPUT/VAT_INPUT's own GL balances kept
 * accumulating every quarter's activity with nothing ever netting them
 * down. One row per SADAD payment (a return can be settled in more than
 * one payment, mirroring BillPayment/InvoicePayment) — see
 * VatReturnPeriod::remainingBalance().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vat_return_period_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vat_return_period_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_account_id')->constrained();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('paid_at');
            $table->string('reference')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vat_return_period_payments');
    }
};
