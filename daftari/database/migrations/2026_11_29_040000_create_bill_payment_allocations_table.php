<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Create a bill_payment_allocations table. Add a 'Link Existing
 * Payment' button on the Bill page. This must allow selecting
 * unallocated Payment Vouchers and linking them to the Bill without
 * duplicating General Ledger entries" — a Payment Voucher paid for a
 * bill but entered without picking that specific bill (so it posted as
 * a direct, unaccrued expense — see LedgerPostingService::
 * postPaymentVoucher()) never showed the bill as paid. This table is the
 * link (mirrors subcontract_payments linking an existing voucher to a
 * Subcontract after the fact): one row per linked voucher, with the
 * BillPayment it creates for the bill's own amount_paid/balanceDue() —
 * never a second journal entry, since the voucher's original payment
 * already posted to the GL once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_voucher_id')->constrained();
            $table->foreignId('bill_payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_payment_allocations');
    }
};
