<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "my company financial year starts from 01 January 2026 but on
 * recording vat it shows me 2025 return overdue" — fiscal_year_start is
 * only a recurring MONTH (1–12: "every fiscal year begins in January"),
 * with no year of its own, so it could never answer "which calendar
 * years does this company actually have books for". VatReturnPeriod's
 * status list generated last year's periods unconditionally and marked
 * every one of them unfiled-and-overdue, even for a company that didn't
 * exist in the system yet. books_start_date is the one-time setup date
 * (QuickBooks' "start date" / Xero's "conversion date") that answers
 * that question, and is meant to gate the same question anywhere else
 * it comes up — not just VAT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->date('books_start_date')->nullable()->after('fiscal_year_start');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('books_start_date');
        });
    }
};
