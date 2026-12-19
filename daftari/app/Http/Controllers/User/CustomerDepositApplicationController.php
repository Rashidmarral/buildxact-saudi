<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CustomerDepositApplication;
use App\Models\Invoice;
use App\Models\ReceiptVoucher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CustomerDepositApplicationController extends Controller
{
    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        abort_unless(in_array($invoice->status, ['sent', 'partially_paid'], true), 422, __('A deposit can only be applied to a sent invoice with a balance due.'));

        $data = $request->validate([
            'receipt_voucher_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $error = null;

        DB::transaction(function () use ($invoice, $data, &$error) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
            $voucher = ReceiptVoucher::where('id', $data['receipt_voucher_id'])
                ->where('client_id', $locked->client_id)
                ->where('is_customer_deposit', true)
                ->where('status', 'issued')
                ->lockForUpdate()->first();

            if (! $voucher) {
                $error = __('That deposit is not available for this client.');

                return;
            }

            $amount = round((float) $data['amount'], 2);

            if ($amount > $voucher->depositRemaining() + 0.004) {
                $error = __('Only :remaining of that deposit is still unapplied.', ['remaining' => number_format($voucher->depositRemaining(), 2)]);

                return;
            }

            if ($amount > $locked->balanceDue() + 0.004) {
                $error = __('That is more than the invoice\'s balance due of :due.', ['due' => number_format($locked->balanceDue(), 2)]);

                return;
            }

            CustomerDepositApplication::create([
                'receipt_voucher_id' => $voucher->id, 'invoice_id' => $locked->id,
                'applied_by' => Auth::id(), 'amount' => $amount, 'applied_on' => now()->toDateString(),
            ]);

            $locked->unsetRelation('depositApplications');
            $locked->status = $locked->isFullyPaid() ? 'paid' : 'partially_paid';
            $locked->save();
        });

        if ($error) {
            return back()->withErrors(['deposit' => $error]);
        }

        AuditLog::record('invoice.deposit_apply', $invoice, __('Applied customer deposit of :amount to invoice :number', [
            'amount' => number_format((float) $data['amount'], 2), 'number' => $invoice->invoice_number,
        ]));

        return back()->with('status', __('Deposit applied.'));
    }

    public function destroy(Invoice $invoice, CustomerDepositApplication $application): RedirectResponse
    {
        abort_unless($application->invoice_id === $invoice->id, 404);

        DB::transaction(function () use ($invoice, $application) {
            $application->delete();
            $invoice->unsetRelation('depositApplications');
            $invoice->status = $invoice->isFullyPaid() ? 'paid' : ((float) $invoice->amount_paid > 0 || $invoice->depositAppliedTotal() > 0 ? 'partially_paid' : 'sent');
            $invoice->save();
        });

        AuditLog::record('invoice.deposit_unapply', $invoice, __('Removed a customer deposit application from invoice :number', ['number' => $invoice->invoice_number]));

        return back()->with('status', __('Deposit application removed.'));
    }
}
