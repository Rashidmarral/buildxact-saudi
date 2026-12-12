<?php

namespace App\Services\Accounting;

use App\Models\Client;
use App\Models\Supplier;

/**
 * Rules for paying down a customer's/supplier's carried-forward opening
 * balance with a receipt/payment voucher (see
 * LedgerPostingService::syncPartyOpeningBalance). Outstanding = the party's
 * initial balance minus every non-void voucher already flagged as settling it.
 */
class OpeningBalanceSettlement
{
    /**
     * Why this voucher can't settle the opening balance, or null if it can.
     */
    public static function error(Client|Supplier|null $party, float $amount, bool $linkedToDocument, bool $hasCounterAccount): ?string
    {
        if (! $party) {
            return __('Choose a customer or supplier to settle their opening balance.');
        }
        if ($linkedToDocument || $hasCounterAccount) {
            return __('A voucher that settles an opening balance cannot also be linked to an invoice, bill or expense, or use a custom account.');
        }

        $outstanding = $party->openingBalanceOutstanding();

        if ($outstanding <= 0.004) {
            return __(':name has no outstanding opening balance to settle.', ['name' => $party->name]);
        }
        if ($amount > $outstanding + 0.005) {
            return __('The amount exceeds :name\'s outstanding opening balance of :outstanding.', ['name' => $party->name, 'outstanding' => number_format($outstanding, 2)]);
        }

        return null;
    }
}
