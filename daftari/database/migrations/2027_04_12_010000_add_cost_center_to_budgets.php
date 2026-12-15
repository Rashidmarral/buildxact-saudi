<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A budget can now belong to one cost center. The old (company, year) unique
 * index is replaced by one that includes the cost center, so a company-wide
 * budget and per-cost-center budgets can share a fiscal year. Company-wide
 * uniqueness (cost_center_id NULL) is enforced in the controller, because
 * unique indexes treat NULLs as distinct.
 *
 * Two separate Schema::table calls keep the order: the new index (which also
 * starts with company_id, so the company foreign key keeps an index) exists
 * before the old one is dropped. The new index has an explicit short name
 * (MySQL's 64-character identifier limit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $t) {
            $t->foreignId('cost_center_id')->nullable()->after('company_id')->constrained()->nullOnDelete();
            $t->unique(['company_id', 'fiscal_year', 'cost_center_id'], 'budgets_co_year_cc_unique');
        });

        Schema::table('budgets', function (Blueprint $t) {
            $t->dropUnique(['company_id', 'fiscal_year']);
        });
    }

    public function down(): void
    {
        Schema::table('budgets', function (Blueprint $t) {
            $t->unique(['company_id', 'fiscal_year']);
        });

        Schema::table('budgets', function (Blueprint $t) {
            $t->dropUnique('budgets_co_year_cc_unique');
            $t->dropConstrainedForeignId('cost_center_id');
        });
    }
};
