<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company switch for the item "default expense account" (items.expense_account_id). Off by
 * default: until a company turns it on, the item form hides the field and bill lines are
 * never pre-filled from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->boolean('item_expense_accounts_enabled')->default(false));
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('item_expense_accounts_enabled'));
    }
};
