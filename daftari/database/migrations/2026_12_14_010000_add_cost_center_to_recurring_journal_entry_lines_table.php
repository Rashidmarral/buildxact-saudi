<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every correcting entry an external accounts review proposes carries a
 * "Project / CC" column, and a Manual Journal Entry line can now carry
 * one too — but a Recurring Journal Entry's own template line had no
 * such column at all, so a recurring posting (monthly depreciation,
 * accruals, ...) could never be tagged to a cost centre even once the
 * feature existed for a one-off manual entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_journal_entry_lines', function (Blueprint $table) {
            $table->foreignId('cost_center_id')->nullable()->after('account_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_journal_entry_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cost_center_id');
        });
    }
};
