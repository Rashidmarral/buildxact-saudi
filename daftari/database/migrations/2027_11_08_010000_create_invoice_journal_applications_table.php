<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Apply customer balance": a customer paid through a manual journal entry (debit the bank,
 * credit the customer's account) before the invoice was issued, so the customer's ledger
 * account already holds that credit. This table records that an invoice has used some of it.
 * The InvoicePayment it points to is what changes the invoice's amount_paid / balanceDue();
 * the row itself is only the traceable link back to the journal line — never a second
 * journal entry, because the credit is already on the customer's own account (the same shape
 * as bill_journal_applications on the purchase side).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_journal_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_payment_id')->constrained()->cascadeOnDelete();
            // Cleared (not blocked) if the line is removed — the admin "wipe manual journal entries"
            // tool does that on purpose; the payment on the invoice stays.
            $table->foreignId('journal_entry_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->unique('invoice_payment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_journal_applications');
    }
};
