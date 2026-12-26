<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "we need to manually add categories it should select categorey from
 * the list user have ability to create more categories" — `category`
 * was a free-text field; fixed_asset_category_id replaces it with a
 * per-company managed list (FixedAssetCategoryController), the same
 * pattern Expense Categories already use. The old `category` column is
 * kept rather than dropped — it's still the source of truth for any row
 * this migration couldn't confidently match to a new category (and nothing
 * else reads it once fixed_asset_category_id is set, see FixedAsset's own
 * categoryLabel()).
 *
 * "add more if we are missing in asset form anything that is require" —
 * serial_number and branch_id round out what a register like this is
 * generally expected to track; both nullable, since a huge share of
 * assets (furniture, small tools) genuinely have neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->foreignId('fixed_asset_category_id')->nullable()->after('category')->constrained()->nullOnDelete();
            $table->string('serial_number')->nullable()->after('name');
            $table->foreignId('branch_id')->nullable()->after('bank_account_id')->constrained()->nullOnDelete();
        });

        $this->backfillCategoriesFromFreeText();
    }

    /**
     * Every distinct, non-blank `category` string already in use (per
     * company) becomes a real FixedAssetCategory row, and every asset
     * that used that exact text gets linked to it — so existing data
     * keeps its category instead of silently losing it under the new
     * list-based picker.
     */
    private function backfillCategoriesFromFreeText(): void
    {
        $distinctCategories = DB::table('fixed_assets')
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->select('company_id', 'category')
            ->distinct()
            ->get();

        foreach ($distinctCategories as $row) {
            $categoryId = DB::table('fixed_asset_categories')
                ->where('company_id', $row->company_id)
                ->where('name', $row->category)
                ->value('id');

            if (! $categoryId) {
                $categoryId = DB::table('fixed_asset_categories')->insertGetId([
                    'company_id' => $row->company_id,
                    'name' => $row->category,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('fixed_assets')
                ->where('company_id', $row->company_id)
                ->where('category', $row->category)
                ->update(['fixed_asset_category_id' => $categoryId]);
        }
    }

    public function down(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fixed_asset_category_id');
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn('serial_number');
        });
    }
};
