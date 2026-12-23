<?php

namespace App\Support;

use App\Models\Client;
use App\Models\JournalEntryLine;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Models\Supplier;
use Illuminate\Validation\ValidationException;

/**
 * A refund hands back money that is owed to the other side. Without a limit a
 * mistyped amount, or a refund to the wrong customer, quietly becomes a loan:
 * the customer's ledger account flips to owing us, and no report flags it.
 *
 * The limit is what the party's own ledger account actually holds — credit for
 * a customer we refund, debit for a supplier that refunds us — less refunds
 * already waiting for approval, since those have not posted yet.
 */
class RefundLimit
{
    /** Credit a customer holds on their ledger account, net of refunds waiting for approval. */
    public static function customerCredit(Client $client, ?int $ignoreVoucherId = null): float
    {
        $account = $client->glAccount();
        $net = (float) JournalEntryLine::where('account_id', $account->id)->sum('credit')
            - (float) JournalEntryLine::where('account_id', $account->id)->sum('debit');

        $pending = (float) PaymentVoucher::where('client_id', $client->id)
            ->where('is_customer_refund', true)
            ->where('status', 'pending_approval')
            ->when($ignoreVoucherId, fn ($q) => $q->where('id', '!=', $ignoreVoucherId))
            ->sum('amount');

        return round($net - $pending, 2);
    }

    /** Debit a supplier holds on their ledger account (they owe us), net of refunds waiting for approval. */
    public static function supplierDebit(Supplier $supplier, ?int $ignoreVoucherId = null): float
    {
        $account = $supplier->glAccount();
        $net = (float) JournalEntryLine::where('account_id', $account->id)->sum('debit')
            - (float) JournalEntryLine::where('account_id', $account->id)->sum('credit');

        $pending = (float) ReceiptVoucher::where('supplier_id', $supplier->id)
            ->where('is_supplier_refund', true)
            ->where('status', 'pending_approval')
            ->when($ignoreVoucherId, fn ($q) => $q->where('id', '!=', $ignoreVoucherId))
            ->sum('amount');

        return round($net - $pending, 2);
    }

    public static function assertCustomerRefund(?Client $client, float $amount, ?int $ignoreVoucherId = null): void
    {
        if (! $client) {
            return;
        }

        $credit = self::customerCredit($client, $ignoreVoucherId);

        if ($amount > max(0.0, $credit) + 0.01) {
            throw ValidationException::withMessages(['amount' => __('This refund of :amount is more than the :credit :party holds as credit with you. A refund can only return money you owe the customer — raise a credit note or record a deposit first.', [
                'amount' => Money::format($amount),
                'credit' => Money::format(max(0.0, $credit)),
                'party' => $client->name,
            ])]);
        }
    }

    public static function assertSupplierRefund(?Supplier $supplier, float $amount, ?int $ignoreVoucherId = null): void
    {
        if (! $supplier) {
            return;
        }

        $debit = self::supplierDebit($supplier, $ignoreVoucherId);

        if ($amount > max(0.0, $debit) + 0.01) {
            throw ValidationException::withMessages(['amount' => __('This refund of :amount is more than the :debit :party owes you. A refund can only return money the supplier owes you — record a purchase return or a supplier advance first.', [
                'amount' => Money::format($amount),
                'debit' => Money::format(max(0.0, $debit)),
                'party' => $supplier->name,
            ])]);
        }
    }
}
