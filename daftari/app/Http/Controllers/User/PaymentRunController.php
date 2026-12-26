<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\PaymentVoucher;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Pay many supplier bills in one go: tick the bills, pick the bank account,
 * and one ordinary payment voucher is created per bill — exactly what paying
 * them one by one would do (withholding tax, the bill's own payment record,
 * the ledger entry, the approval threshold), so nothing about a run is
 * special downstream.
 */
class PaymentRunController extends Controller
{
    public function index(Request $request)
    {
        $company = Auth::user()->company;
        $within = in_array((int) $request->query('within'), [0, 7, 14, 30, 60], true) ? (int) $request->query('within', 7) : 7;
        $cutoff = now()->addDays($within)->endOfDay();

        $bills = Bill::with('supplier')
            ->where('status', 'posted')
            ->where('currency', $company->currency)
            ->get()
            ->filter(fn (Bill $b) => $b->balanceDue() > 0.004 && ($b->due_date ?? $b->bill_date)->lte($cutoff))
            ->sortBy(fn (Bill $b) => $b->due_date ?? $b->bill_date)
            ->values();

        return view('user.payment-runs.index', [
            'bills' => $bills,
            'within' => $within,
            'accounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'payable' => fn (Bill $b) => $this->payableAmount($b),
        ]);
    }

    public function store(Request $request, LedgerPostingService $ledger)
    {
        $company = Auth::user()->company;
        $data = $request->validate([
            'bank_account_id' => ['required', 'integer'],
            'date' => ['required', 'date'],
            'method' => ['required', 'in:cash,bank_transfer,card'],
            'bills' => ['required', 'array', 'min:1'],
            'bills.*' => ['integer'],
        ]);

        $bank = BankAccount::where('is_active', true)->find($data['bank_account_id']);
        if (! $bank) {
            return back()->withErrors(['bank_account_id' => __('Choose a bank or cash account.')])->withInput();
        }

        $bills = Bill::with('supplier')->whereIn('id', $data['bills'])->where('status', 'posted')->where('currency', $company->currency)->get()
            ->filter(fn (Bill $b) => $b->balanceDue() > 0.004);

        if ($bills->isEmpty()) {
            return back()->withErrors(['bills' => __('None of the selected bills can be paid any more — they may already be settled.')]);
        }

        $paid = 0;
        $pending = 0;
        $total = 0.0;
        $skipped = [];

        foreach ($bills as $bill) {
            $amount = $this->payableAmount($bill);
            if ($amount <= 0.004) {
                continue;
            }

            try {
                DB::transaction(function () use ($bill, $amount, $data, $company, $bank, $ledger, &$paid, &$pending, &$total) {
                    $requiresApproval = $company->paymentVoucherRequiresApproval($amount);
                    $supplier = $bill->supplier;

                    $voucher = PaymentVoucher::create([
                        'bank_account_id' => $bank->id,
                        'party_type' => 'supplier',
                        'supplier_id' => $bill->supplier_id,
                        'bill_id' => $bill->id,
                        'created_by' => Auth::id(),
                        'voucher_number' => $company->nextPaymentVoucherNumber(),
                        'date' => $data['date'],
                        'payee_name' => $supplier->name,
                        'party_name_ar' => $supplier->name_ar,
                        'party_vat_number' => $supplier->vat_number,
                        'amount' => $amount,
                        'wht_amount' => 0,
                        'method' => $data['method'],
                        'reference' => $bill->bill_number,
                        'notes' => __('Payment run'),
                        'status' => $requiresApproval ? 'pending_approval' : 'issued',
                    ]);

                    if ($requiresApproval) {
                        AuditLog::record('payment_voucher.create_pending', $voucher, __('Submitted payment voucher :number for approval (amount :amount)', ['number' => $voucher->voucher_number, 'amount' => $voucher->amount]));
                        $pending++;
                    } else {
                        app(PaymentVoucherController::class)->settleBillAndPost($voucher, $ledger);
                        $paid++;
                    }

                    $total += $amount;
                });
            } catch (PeriodLockedException) {
                $skipped[] = $bill->bill_number;
            }
        }

        AuditLog::record('payment_run.create', null, __('Payment run: :paid paid, :pending awaiting approval, total :total', ['paid' => $paid, 'pending' => $pending, 'total' => number_format($total, 2)]));

        $message = __('Payment run done: :paid bill(s) paid, :pending sent for approval (:total).', ['paid' => $paid, 'pending' => $pending, 'total' => number_format($total, 2)]);
        if ($skipped) {
            $message .= ' '.__('Skipped (locked accounting period): :bills.', ['bills' => implode(', ', $skipped)]);
        }

        return redirect()->route('app.payment-runs.index')->with('status', $message);
    }

    /** The cash to send: the balance due, less withholding tax that will be deducted on this first payment. */
    private function payableAmount(Bill $bill): float
    {
        $wht = ((float) $bill->wht_amount > 0 && ! $bill->wht_withheld) ? (float) $bill->wht_amount : 0.0;

        return round(max(0.0, $bill->balanceDue() - $wht), 2);
    }
}
