<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Add a GL Account dropdown to the Bill screen so you can select Fixed
 * Assets directly when creating the item" — every bill line that isn't a
 * tracked-inventory item currently posts entirely to the one global
 * Default Operating Expenses account (LedgerPostingService::
 * postBillPosted()), with no way to route a specific line (e.g. buying a
 * laptop on a supplier bill) straight to Fixed Assets or any other GL
 * account instead. This is a per-line override, mirroring Expense's own
 * account_id (0001_01_29_000000_add_account_details_to_expenses_table) —
 * null keeps today's default-expense-account behavior unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bill_items', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->after('unit_id')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bill_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });
    }
};
