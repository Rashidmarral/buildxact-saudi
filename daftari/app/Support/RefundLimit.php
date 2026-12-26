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
    /**
     * Credit a customer holds besides their deposits — an overpayment, a credit
     * note — which a plain refund may hand back. Deposits are held separately:
     * the refund has to name the deposit it returns, so the same money can't be
     * applied to an invoice and paid back as well.
     *
     * The ledger account carries everything together (a deposit credits it just
     * as a credit note does), so the unapplied deposits are taken out of it, and
     * so are plain refunds still waiting for approval, which haven't posted.
     */
    public static function customerCredit(Client $client, ?int $ignoreVoucherId = null): float
    {
        $account = $client->glAccount();
        $net = (float) JournalEntryLine::where('account_id', $account->id)->sum('credit')
            - (float) JournalEntryLine::where('account_id', $account->id)->sum('debit');

        $pending = (float) PaymentVoucher::where('client_id', $client->id)
            ->where('is_customer_refund', true)
            ->whereNull('refunded_deposit_id')
            ->where('status', 'pending_approval')
            ->when($ignoreVoucherId, fn ($q) => $q->where('id', '!=', $ignoreVoucherId))
            ->sum('amount');

        return round($net - self::unappliedDeposits($client) - $pending, 2);
    }

    /** Deposits received and posted, less what was applied to invoices or refunded and posted. */
    public static function unappliedDeposits(Client $client): float
    {
        return round(ReceiptVoucher::where('client_id', $client->id)->where('is_customer_deposit', true)->where('status', 'issued')->get()
            ->sum(fn (ReceiptVoucher $d) => (float) $d->amount - (float) $d->depositApplications()->sum('amount') - $d->depositRefunded(null, true)), 2);
    }

    /**
     * What a supplier owes us besides their advances, which a plain refund may
     * hand back. Advances are held separately: the refund has to name the
     * advance it returns, so the same money can't be linked to a bill and paid
     * back as well. The ledger carries everything together (an advance debits
     * the supplier's account just as an overpayment does), so unlinked advances
     * come out of it, and so do plain refunds still waiting for approval.
     */
    public static function supplierDebit(Supplier $supplier, ?int $ignoreVoucherId = null): float
    {
        $account = $supplier->glAccount();
        $net = (float) JournalEntryLine::where('account_id', $account->id)->sum('debit')
            - (float) JournalEntryLine::where('account_id', $account->id)->sum('credit');

        $pending = (float) ReceiptVoucher::where('supplier_id', $supplier->id)
            ->where('is_supplier_refund', true)
            ->whereNull('refunded_advance_id')
            ->where('status', 'pending_approval')
            ->when($ignoreVoucherId, fn ($q) => $q->where('id', '!=', $ignoreVoucherId))
            ->sum('amount');

        return round($net - self::unappliedAdvances($supplier) - $pending, 2);
    }

    /** Advances paid and posted, less what bills claimed or the supplier paid back and posted. */
    public static function unappliedAdvances(Supplier $supplier): float
    {
        return round(PaymentVoucher::where('supplier_id', $supplier->id)->where('is_supplier_advance', true)->where('status', 'issued')->get()
            ->sum(fn (PaymentVoucher $a) => (float) $a->amount - (float) $a->billPaymentAllocations()->sum('amount') - $a->advanceRefunded(null, true)), 2);
    }

    /** A refund that returns one particular advance can't exceed what is still available on it. */
    public static function assertAdvanceRefund(PaymentVoucher $advance, float $amount, ?int $ignoreRefundId = null): void
    {
        $remaining = $advance->advanceRemaining($ignoreRefundId);

        if ($amount > max(0.0, $remaining) + 0.01) {
            throw ValidationException::withMessages(['amount' => __('This refund of :amount is more than the :remaining still available on advance :number. Lower the amount, or link the advance to a bill instead.', [
                'amount' => Money::format($amount),
                'remaining' => Money::format(max(0.0, $remaining)),
                'number' => $advance->voucher_number,
            ])]);
        }
    }

    public static function assertCustomerRefund(?Client $client, float $amount, ?int $ignoreVoucherId = null): void
    {
        if (! $client) {
            return;
        }

        $credit = self::customerCredit($client, $ignoreVoucherId);

        if ($amount > max(0.0, $credit) + 0.01) {
            throw ValidationException::withMessages(['amount' => __('This refund of :amount is more than the :credit :party holds as credit with you. A refund can only return money you owe the customer — to hand back a deposit, choose it on the refund; otherwise raise a credit note first.', [
                'amount' => Money::format($amount),
                'credit' => Money::format(max(0.0, $credit)),
                'party' => $client->name,
            ])]);
        }
    }

    /** A refund that hands back one particular deposit can't exceed what is still unapplied on it. */
    public static function assertDepositRefund(ReceiptVoucher $deposit, float $amount, ?int $ignoreRefundId = null): void
    {
        $remaining = $deposit->depositRemaining($ignoreRefundId);

        if ($amount > max(0.0, $remaining) + 0.01) {
            throw ValidationException::withMessages(['amount' => __('This refund of :amount is more than the :remaining still unapplied on deposit :number. Lower the amount, or apply the deposit to an invoice instead.', [
                'amount' => Money::format($amount),
                'remaining' => Money::format(max(0.0, $remaining)),
                'number' => $deposit->voucher_number,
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
            throw ValidationException::withMessages(['amount' => __('This refund of :amount is more than the :debit :party owes you. A refund can only return money the supplier owes you — to return an advance, choose it on the refund; otherwise record a purchase return first.', [
                'amount' => Money::format($amount),
                'debit' => Money::format(max(0.0, $debit)),
                'party' => $supplier->name,
            ])]);
        }
    }
}
