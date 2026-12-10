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
