<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Owner is Pakistani (non-Saudi, non-GCC): corporate income tax at 20%
 * of adjusted profit, not zakat" (external accounts review, EX-19/
 * CJE-09) — the app had a Zakat estimate calculator but nothing at all
 * for the other KSA tax base a company can owe: corporate income tax on
 * the share of profit attributable to non-Saudi/non-GCC ownership.
 * Mirrors zakat_calculations' own shape (a snapshot of the real ledger
 * figure plus the manual inputs this app has no way to derive on its
 * own), but based on profit rather than equity, and with no Hijri/
 * Gregorian rate choice — the 20% rate is fixed by the Income Tax Law,
 * not a lunar/solar filing-calendar convention.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('income_tax_calculations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('period_end_date');
            // Profit before tax as of period_end_date, pulled from the real
            // posted ledger at the moment this calculation was created —
            // stored as a snapshot so a later transaction doesn't
            // retroactively change a saved calculation's numbers.
            $table->decimal('profit_before_tax', 14, 2)->default(0);
            // A mixed-ownership company Zakats on the Saudi/GCC-owned
            // share and pays income tax only on the rest — this app has
            // no shareholder register, so the percentage is entered
            // directly. Defaults to 100 (a wholly non-Saudi-owned company,
            // the case that prompted this feature).
            $table->decimal('non_saudi_ownership_percent', 5, 2)->default(100);
            // Costs ZATCA may disallow (payments with no supporting
            // invoice/contract, non-deductible penalties, ...) that add
            // back onto the ledger's own profit figure — this app has no
            // way to tell a supported cost from an unsupported one on its
            // own, so it's a manual input, same reasoning as Zakat's
            // long_term_liabilities/net_fixed_assets/other_deductions.
            $table->decimal('disallowed_expenses', 14, 2)->default(0);
            // Any other signed adjustment to taxable profit not already
            // covered above (e.g. a provision deductible only once paid).
            $table->decimal('other_adjustments', 14, 2)->default(0);
            $table->decimal('taxable_profit', 14, 2);
            $table->decimal('tax_due', 14, 2);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('income_tax_calculations');
    }
};
