<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InvoicePayment extends Model
{
    protected $fillable = ['invoice_id', 'payment_transaction_id', 'bank_account_id', 'amount', 'fee_amount', 'exchange_rate', 'paid_at', 'method', 'reference', 'notes', 'import_batch_id'];

    protected function casts(): array
    {
        return [
            'paid_at' => 'date',
            'fee_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        // Opt-in client confirmation (companies.payment_receipt_email). Runs
        // for every way a payment is recorded; skipped for imported history
        // and for clients with no email (e.g. POS walk-ins).
        static::created(function (self $payment) {
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($payment) {
                try {
                    $invoice = Invoice::withoutGlobalScopes()->with('client', 'company')->find($payment->invoice_id);

                    if (! $invoice || ! $invoice->company?->payment_receipt_email || $invoice->is_imported || ! $invoice->client?->email || (float) $payment->amount <= 0) {
                        return;
                    }

                    app(\App\Services\CompanyMailService::class)->applyFor($invoice->company);
                    \Illuminate\Support\Facades\Mail::to($invoice->client->email)->send(new \App\Mail\InvoicePaymentReceivedMail($payment->setRelation('invoice', $invoice)));
                } catch (\Throwable $e) {
                    report($e); // a failed courtesy email must never break recording the payment
                }
            });
        });
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * The Receipt Voucher this payment was settled through, when it was
     * recorded that way — ReceiptVoucherController sets
     * invoice_payment_id back onto the voucher once it creates this row
     * (see settleInvoiceAndPost()). Not every payment has one: the
     * "Record Payment" button directly on an invoice creates one with
     * no voucher at all.
     */
    public function receiptVoucher(): HasOne
    {
        return $this->hasOne(ReceiptVoucher::class, 'invoice_payment_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /**
     * The same wording as the "Method" dropdown on the Record Payment
     * form (InvoiceController::storePayment()'s view) — reused on the
     * printed document's own "Payment Type" field (sage_classic/
     * retail_classic layouts) so the two never drift apart.
     */
    public static function methodLabel(?string $method): ?string
    {
        return match ($method) {
            'cash' => __('Cash'),
            'bank_transfer' => __('Bank transfer'),
            'card' => __('Card'),
            'contra' => __('Offset against supplier balance'),
            'customer_balance' => __('Customer balance'),
            'other' => __('Other'),
            default => null,
        };
    }
}
