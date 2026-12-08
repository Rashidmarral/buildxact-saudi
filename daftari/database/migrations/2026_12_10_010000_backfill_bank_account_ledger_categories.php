<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "why it's showing only one account" (Cash Flow report) — every report
 * that groups accounts by category (Trial Balance Detailed, Balance
 * Sheet, Cash Flow) relies on `accounts.category` to find every cash/bank
 * ledger line; BankAccount::glAccount() never set it on the per-bank-
 * account sub-ledger it auto-creates (1004, 1101, 1104, ...), so only the
 * two generic parent accounts (1000, 1100) — which nothing ever actually
 * posts to directly — ever counted. This backfills every such sub-account
 * already created, for every company, the same way the model itself now
 * does for a new one. Never overwrites a category a row already has (one
 * company's accounts were hand-corrected at some point and must be left
 * exactly as they are).
 */
return new class extends Migration
{
    public function up(): void
    {
        $bankAccounts = DB::table('bank_accounts')->whereNotNull('account_id')->get(['company_id', 'account_id', 'type']);

        foreach ($bankAccounts as $bankAccount) {
            $mappingKey = $bankAccount->type === 'cash' ? 'DEFAULT_CASH' : 'DEFAULT_BANK';

            $parentAccountId = DB::table('account_mappings')
                ->where('company_id', $bankAccount->company_id)
                ->where('key', $mappingKey)
                ->value('account_id');

            $parentCategory = $parentAccountId
                ? DB::table('accounts')->where('id', $parentAccountId)->value('category')
                : null;

            DB::table('accounts')
                ->where('id', $bankAccount->account_id)
                ->whereNull('category')
                ->update([
                    'category' => $parentCategory ?? 'Cash and cash equivalents',
                    'parent_account_id' => $parentAccountId,
                ]);
        }
    }

    public function down(): void
    {
        // Intentionally irreversible — there is no record of which rows
        // this filled in versus already had a category of their own
        // (company 1's own hand-corrected accounts, for one).
    }
};
