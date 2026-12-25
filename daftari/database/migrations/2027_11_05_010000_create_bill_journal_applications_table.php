<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Apply supplier balance": a supplier was paid through a manual journal entry
 * (debit the supplier's account, credit the bank) before the bill arrived, so
 * the supplier's ledger account already holds that debit. This table records
 * that a bill has used some of it. The BillPayment it points to is what changes
 * the bill's amount_paid / balanceDue(); the row itself is only the traceable
 * link back to the journal line — never a second journal entry, because the
 * debit is already on the supplier's own account (the same shape as
 * bill_payment_allocations does for a payment voucher).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_journal_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_payment_id')->constrained()->cascadeOnDelete();
            // The ledger itself refuses to reverse or rebuild an entry a bill relies on (see
            // LedgerPostingService::guardAgainstAppliedToBills). If the line is nevertheless removed —
            // the admin "wipe manual journal entries" tool does that on purpose — the payment on the
            // bill stays and only this back-link is cleared, instead of the wipe failing on a foreign key.
            $table->foreignId('journal_entry_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->unique('bill_payment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_journal_applications');
    }
};
