<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\InvoiceWriteOff;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class InvoiceWriteOffController extends Controller
{
    public function store(Request $request, Invoice $invoice, LedgerPostingService $ledger): RedirectResponse
    {
        abort_unless(in_array($invoice->status, ['sent', 'partially_paid'], true), 422, __('Only a sent invoice with an outstanding balance can be written off.'));

        $companyId = Auth::user()->company_id;
        $balance = $invoice->balanceDue();

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:'.max($balance, 0.01)],
            'expense_account_id' => ['required', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('type', 'expense')->where('is_active', true)],
            'written_off_on' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $writeOff = DB::transaction(function () use ($invoice, $data, $ledger) {
                $writeOff = InvoiceWriteOff::create($data + ['invoice_id' => $invoice->id, 'created_by' => Auth::id()]);
                $ledger->postInvoiceWriteOff($writeOff);

                return $writeOff;
            });
        } catch (PeriodLockedException|InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['write_off' => $e->getMessage()]);
        }

        AuditLog::record('invoice.write_off', $invoice, __('Wrote off :amount of invoice :number as bad debt — :reason', [
            'amount' => number_format((float) $writeOff->amount, 2), 'number' => $invoice->invoice_number, 'reason' => $writeOff->reason,
        ]));

        return back()->with('status', __('Balance written off.'));
    }

    /** One-click settlement of a tiny leftover (cash rounding) within the company's tolerance. */
    public function roundOff(Request $request, Invoice $invoice, LedgerPostingService $ledger): RedirectResponse
    {
        abort_unless(in_array($invoice->status, ['sent', 'partially_paid', 'overdue'], true), 422, __('Only a sent invoice with an outstanding balance can be settled.'));

        $company = Auth::user()->company;
        $tolerance = (float) $company->rounding_tolerance;
        $balance = round($invoice->balanceDue(), 2);

        if ($tolerance <= 0 || $balance <= 0.004 || $balance > $tolerance + 0.004) {
            return back()->withErrors(['write_off' => __('This balance is not within the rounding tolerance set in Settings.')]);
        }

        $expense = \App\Models\AccountMapping::resolve($company->id, 'DEFAULT_OPERATING_EXPENSES');
        if (! $expense) {
            return back()->withErrors(['write_off' => __('No default operating expenses account is mapped.')]);
        }

        try {
            DB::transaction(function () use ($invoice, $balance, $expense, $ledger) {
                $writeOff = InvoiceWriteOff::create([
                    'invoice_id' => $invoice->id, 'expense_account_id' => $expense->id, 'created_by' => Auth::id(), 'amount' => $balance,
                    'written_off_on' => now()->toDateString(), 'reason' => __('Rounding difference'), 'is_rounding' => true,
                ]);
                $ledger->postInvoiceWriteOff($writeOff);
            });
        } catch (PeriodLockedException|InvalidArgumentException $e) {
            return back()->withErrors(['write_off' => $e->getMessage()]);
        }

        AuditLog::record('invoice.round_off', $invoice, __('Settled a rounding difference of :amount on invoice :number', ['amount' => number_format($balance, 2), 'number' => $invoice->invoice_number]));

        return back()->with('status', __('Rounding difference settled.'));
    }

    /** Undo a write-off (e.g. the client paid after all): posts the mirror entry and restores the balance. */
    public function reverse(Invoice $invoice, InvoiceWriteOff $writeOff, LedgerPostingService $ledger): RedirectResponse
    {
        abort_unless($writeOff->invoice_id === $invoice->id && $writeOff->status === 'active', 404);

        try {
            DB::transaction(function () use ($writeOff, $ledger, $invoice) {
                $ledger->reverse($invoice->company, 'invoice_write_off', $writeOff->id, __('Reversal of bad debt write-off — invoice :number', ['number' => $invoice->invoice_number]));
                $writeOff->update(['status' => 'reversed', 'reversed_at' => now()]);
            });
        } catch (PeriodLockedException|InvalidArgumentException $e) {
            return back()->withErrors(['write_off' => $e->getMessage()]);
        }

        AuditLog::record('invoice.write_off_reverse', $invoice, __('Reversed the bad debt write-off on invoice :number', ['number' => $invoice->invoice_number]));

        return back()->with('status', __('Write-off reversed.'));
    }
}
