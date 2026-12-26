<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Write a script to insert historical Manual Journal Entries (where the
 * source is 'Manual' and the debit is an Expense) into the expenses
 * table so they show up in the Expense tab. Do NOT create new General
 * Ledger entries. Link them using a linked_journal_entry_id" — a manual
 * journal entry debiting an expense-type account was already correctly
 * posted to the GL, but had no corresponding Expense row, so it never
 * showed up anywhere the Expense tab/reports read from. See
 * ManualJournalEntryExpenseBackfillSeeder. Nullable: an ordinary Expense
 * (posted the normal way, through ExpenseController) has no manual
 * journal entry behind it at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('linked_journal_entry_id')->nullable()->after('account_id')->constrained('journal_entries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('linked_journal_entry_id');
        });
    }
};
