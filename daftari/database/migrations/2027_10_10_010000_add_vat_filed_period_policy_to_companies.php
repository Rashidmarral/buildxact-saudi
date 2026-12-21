<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What to do when a document with VAT is dated inside a VAT return period
 * that has already been filed: 'off' (nothing), 'warn' (post it, show a
 * warning — the default) or 'block' (refuse until the period is dealt with).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('vat_filed_period_policy', 10)->default('warn');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('vat_filed_period_policy'));
    }
};
