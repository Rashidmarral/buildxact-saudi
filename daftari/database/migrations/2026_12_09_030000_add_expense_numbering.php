<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "this should be for payment vouchers, receipt vouchers, journal
 * entries, expenses, ledger entries, anything else that fall in this
 * category" — unlike Bills/Vouchers, an Expense never had its own
 * sequential document number at all, so there was nothing for the
 * renumbering tool to resequence. Existing expenses are left with a
 * null expense_number (a unique index allows any number of nulls) —
 * DocumentRenumberingService assigns every one of them a real number,
 * oldest date first, the next time an admin runs it for this company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('expense_prefix', 10)->default('EXP')->after('next_asset_number');
            $table->unsignedInteger('next_expense_number')->default(1)->after('expense_prefix');
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->string('expense_number')->nullable()->after('company_id');
            $table->unique(['company_id', 'expense_number']);
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'expense_number']);
            $table->dropColumn('expense_number');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['expense_prefix', 'next_expense_number']);
        });
    }
};
