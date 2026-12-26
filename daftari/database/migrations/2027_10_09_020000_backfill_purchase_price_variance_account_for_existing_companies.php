<?php

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use Illuminate\Database\Migrations\Migration;

/**
 * New companies get the "Purchase Price Variance" system account (code 5210)
 * and its PURCHASE_PRICE_VARIANCE mapping at creation. A company that already
 * existed never runs that again on its own, so back-fill its chart of
 * accounts and mapping once — both calls are idempotent (firstOrCreate),
 * the same way the card-processing-fee account was added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Company::query()->pluck('id')->each(function (int $companyId) {
            Account::seedSystemAccounts($companyId);
            AccountMapping::seedDefaults($companyId);
        });
    }

    public function down(): void
    {
        // Back-fill only — not reversed, since journal entries may reference it.
    }
};
