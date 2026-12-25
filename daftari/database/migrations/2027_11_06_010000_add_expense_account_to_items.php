<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A default expense account on an item, so a bill line for a service ("Subcontractor
 * fee", "Transportation") lands on its own expense account the moment the item is
 * picked, instead of the default Operating Expenses account the line would otherwise
 * use. It only pre-fills the line: the account on the line stays editable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->foreignId('expense_account_id')->nullable()->after('purchase_price')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('expense_account_id');
        });
    }
};
