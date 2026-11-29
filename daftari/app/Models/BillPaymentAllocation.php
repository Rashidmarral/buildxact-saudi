<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Create a bill_payment_allocations table... linking them to the Bill
 * without duplicating General Ledger entries" — see this table's own
 * migration. One row per Payment Voucher linked to a Bill after the
 * fact (BillController::linkPayment()); the BillPayment it points to is
 * the only thing that actually changes the bill's amount_paid/
 * balanceDue() — this row is purely the traceable link between the two,
 * the same shape as ReceiptVoucherAllocation on the receivable side.
 */
class BillPaymentAllocation extends Model
{
    protected $fillable = ['bill_id', 'payment_voucher_id', 'bill_payment_id', 'created_by', 'amount'];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function paymentVoucher(): BelongsTo
    {
        return $this->belongsTo(PaymentVoucher::class);
    }

    public function billPayment(): BelongsTo
    {
        return $this->belongsTo(BillPayment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
