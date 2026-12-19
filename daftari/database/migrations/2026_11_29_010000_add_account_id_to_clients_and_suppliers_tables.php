<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Fix the Accounts Payable/Receivable Architecture... Update the
 * Customer and Supplier creation logic. When a new Customer/Supplier is
 * created, the system must automatically generate a sub-account in the
 * Chart of Accounts" — every invoice/bill used to post to one shared
 * "1200 Accounts Receivable"/"2000 Accounts Payable" account regardless
 * of which customer/supplier it was for. Mirrors how bank_accounts.
 * account_id gave each bank/cash account its own dedicated ledger line
 * (see LedgerPostingService::bankOrCashAccount()) — see Client::
 * glAccount()/Supplier::glAccount(). Nullable: an unlinked Client/
 * Supplier (or one created before this feature existed) keeps posting
 * to the shared Accounts Receivable/Payable account, so this never
 * blocks a transaction waiting on setup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->after('company_id')->constrained('accounts')->nullOnDelete();
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->after('company_id')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });
    }
};
