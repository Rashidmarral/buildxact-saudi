<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "now net payable is coming 2925.59 but we have 3113.41... what other
 * software doing this type?" — QuickBooks/Xero/Zoho don't cap a VAT/tax
 * payment at the period's calculated amount; an overpayment just sits as
 * a credit that reduces what's due next period. Mirrors
 * credit_brought_forward/credit_carried_forward exactly, but kept as its
 * own separate pair rather than folded into that one: credit_carried_
 * forward is specifically unconsumed recoverable INPUT TAX, still owed
 * by the VAT_INPUT account's own balance, and feeds the netting journal
 * entry that credits VAT_INPUT next period (see
 * LedgerPostingService::postVatReturnNetting()). A cash overpayment never
 * touched VAT_INPUT at all — mixing the two would credit VAT_INPUT for
 * money that was never actually sitting there. This pair only ever
 * reduces amount_payable directly, dollar for dollar, leaving the
 * output/input netting math untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vat_return_periods', function (Blueprint $table) {
            $table->decimal('cash_credit_brought_forward', 12, 2)->default(0)->after('credit_carried_forward');
            $table->decimal('cash_credit_carried_forward', 12, 2)->default(0)->after('cash_credit_brought_forward');
        });
    }

    public function down(): void
    {
        Schema::table('vat_return_periods', function (Blueprint $table) {
            $table->dropColumn(['cash_credit_brought_forward', 'cash_credit_carried_forward']);
        });
    }
};
