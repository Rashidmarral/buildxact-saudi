<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "i have create a bill for fixed asset but that fixed asset not
 * showing into my asset show page" — selecting a Fixed Assets GL
 * account on a Bill line (BillController's per-line "GL Account"
 * override) correctly posts the acquisition cost to the Fixed Assets
 * account, but never created a row in `fixed_assets` at all, so it
 * never shows up in the Fixed Asset Register/Schedule or gets a
 * depreciation run. Registering it there normally (FixedAssetController
 * ::store() -> FixedAssetLifecycleService::acquire()) would double-post
 * the acquisition — the Bill already did. This column lets a fixed
 * asset be linked to the exact BillItem that already paid for it, so
 * acquire() can skip posting its own entry — same shape as
 * Expense::linked_journal_entry_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->foreignId('linked_bill_item_id')->nullable()->after('account_id')->constrained('bill_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('linked_bill_item_id');
        });
    }
};
