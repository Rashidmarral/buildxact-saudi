<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Expense;
use App\Models\ExpenseClaim;
use App\Models\Invoice;
use App\Models\PaymentVoucher;
use App\Models\PendingManualJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\ReceiptVoucher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * One list of everything waiting for approval across the app. It only lists and links:
 * each document is still approved on its own page, where that module's own checks run
 * (approver permission, "not your own submission", approval chains, period locks).
 */
class ApprovalInboxController extends Controller
{
    public function __invoke()
    {
        $me = Auth::id();
        $items = collect();

        $add = function (string $type, string $label, Collection $models, callable $map) use (&$items, $me) {
            foreach ($models as $m) {
                $row = $map($m);
                $items->push($row + [
                    'type' => $type, 'label' => $label,
                    'mine' => ($row['created_by'] ?? null) === $me,
                ]);
            }
        };

        $add('invoice', __('Invoice'), Invoice::with('client')->where('status', 'pending_approval')->get(), fn ($m) => [
            'ref' => $m->invoice_number, 'party' => $m->client?->name, 'amount' => (float) $m->total, 'date' => $m->issue_date, 'created_by' => $m->created_by,
            'url' => route('app.invoices.show', $m),
        ]);
        $add('bill', __('Bill'), Bill::with('supplier')->where('status', 'pending_approval')->get(), fn ($m) => [
            'ref' => $m->bill_number, 'party' => $m->supplier?->name, 'amount' => (float) $m->total, 'date' => $m->bill_date, 'created_by' => $m->created_by,
            'url' => route('app.bills.show', $m),
        ]);
        $add('purchase_order', __('Purchase order'), PurchaseOrder::with('supplier')->where('status', 'pending_approval')->get(), fn ($m) => [
            'ref' => $m->po_number, 'party' => $m->supplier?->name, 'amount' => (float) $m->total, 'date' => $m->order_date, 'created_by' => $m->created_by,
            'url' => route('app.purchase-orders.show', $m),
        ]);
        $add('quotation', __('Quotation'), Quotation::with('client')->where('status', 'pending_approval')->get(), fn ($m) => [
            'ref' => $m->quotation_number, 'party' => $m->client?->name, 'amount' => (float) $m->total, 'date' => $m->issue_date, 'created_by' => $m->created_by,
            'url' => route('app.quotations.show', $m),
        ]);
        $add('expense', __('Expense'), Expense::where('status', 'pending_approval')->get(), fn ($m) => [
            'ref' => $m->expense_number ?: $m->description, 'party' => $m->description, 'amount' => (float) $m->amount, 'date' => $m->expense_date, 'created_by' => $m->created_by,
            'url' => route('app.expenses.index', ['search' => $m->expense_number]),
        ]);
        $add('payment_voucher', __('Payment voucher'), PaymentVoucher::where('status', 'pending_approval')->get(), fn ($m) => [
            'ref' => $m->voucher_number, 'party' => $m->payee_name, 'amount' => (float) $m->amount, 'date' => $m->date, 'created_by' => $m->created_by,
            'url' => route('app.payment-vouchers.show', $m),
        ]);
        $add('receipt_voucher', __('Receipt voucher'), ReceiptVoucher::where('status', 'pending_approval')->get(), fn ($m) => [
            'ref' => $m->voucher_number, 'party' => $m->payer_name ?? null, 'amount' => (float) $m->amount, 'date' => $m->date, 'created_by' => $m->created_by,
            'url' => route('app.receipt-vouchers.show', $m),
        ]);
        $add('expense_claim', __('Expense claim'), ExpenseClaim::with('submitter')->where('status', 'submitted')->get(), fn ($m) => [
            'ref' => $m->claim_number, 'party' => $m->title, 'amount' => (float) $m->total, 'date' => $m->submitted_at ?? $m->created_at, 'created_by' => $m->submitted_by,
            'url' => route('app.expense-claims.show', $m),
        ]);
        $add('journal', __('Journal entry'), PendingManualJournalEntry::where('status', 'pending_approval')->get(), fn ($m) => [
            'ref' => '#'.$m->id, 'party' => $m->description, 'amount' => (float) $m->total, 'date' => $m->entry_date, 'created_by' => $m->created_by,
            'url' => route('app.journals.pending.index'),
        ]);

        $items = $items->sortBy(fn ($r) => $r['date']?->timestamp ?? 0)->values();

        return view('user.approvals.inbox', [
            'items' => $items,
            'counts' => $items->groupBy('label')->map->count(),
            'total' => round($items->sum('amount'), 2),
        ]);
    }
}
