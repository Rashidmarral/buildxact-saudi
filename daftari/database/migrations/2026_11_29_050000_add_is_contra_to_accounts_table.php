<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Database Schema & Account Type: Ensure the 'Owner's Drawings' account
 * is explicitly flagged as a Contra-Equity account" — until now, whether
 * an account was a contra account (Accumulated Depreciation under
 * 'asset', Owner's Drawings under 'equity', ...) was only ever an
 * implicit side effect of its normal_balance not matching its type's
 * usual direction (Account::naturalNormalBalanceForType()), computed
 * fresh every time a report needed it rather than stored anywhere. This
 * persists that same fact explicitly instead, auto-maintained by
 * Account's own saving() hook (see the model) so nothing that creates or
 * edits an account — a seeder, a controller, this migration's own
 * backfill — ever has to remember to set it by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('is_contra')->default(false)->after('normal_balance');
        });

        // Backfill: a liability/equity/revenue account normally carries a
        // credit balance, an asset/expense account a debit balance —
        // anything already on file with the opposite normal_balance from
        // its own type has always been a contra account in practice
        // (Accumulated Depreciation, Owner's Drawings, ...), whether or
        // not any report ever flagged it as one until now.
        DB::table('accounts')
            ->whereIn('type', ['liability', 'equity', 'revenue'])
            ->where('normal_balance', 'debit')
            ->update(['is_contra' => true]);

        DB::table('accounts')
            ->whereIn('type', ['asset', 'expense'])
            ->where('normal_balance', 'credit')
            ->update(['is_contra' => true]);
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('is_contra');
        });
    }
};
