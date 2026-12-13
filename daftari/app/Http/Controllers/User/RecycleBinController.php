<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankTransfer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PaymentVoucher;
use App\Models\Quotation;
use App\Models\ReceiptVoucher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lets an owner bring back records that were deleted by mistake. Only
 * records whose deletion left the books untouched can be restored:
 * drafts (never posted) and vouchers/transfers that were voided first
 * (so their ledger effect was already reversed). A deleted posted
 * expense or an income had its journal reversed on delete, so bringing
 * the record back without re-posting would leave books and record
 * disagreeing — those are listed in the bin but cannot be restored.
 */
class RecycleBinController extends Controller
{
    /** key => [label, model, number column, date column, amount column, restorable status check] */
    private function types(): array
    {
        return [
            'invoices' => ['label' => __('Draft invoices'), 'model' => Invoice::class, 'number' => 'invoice_number', 'date' => 'issue_date', 'amount' => 'total', 'restorable' => fn ($r) => $r->status === 'draft'],
            'quotations' => ['label' => __('Draft quotations'), 'model' => Quotation::class, 'number' => 'quotation_number', 'date' => 'issue_date', 'amount' => 'total', 'restorable' => fn ($r) => $r->status === 'draft'],
            'payment-vouchers' => ['label' => __('Payment vouchers'), 'model' => PaymentVoucher::class, 'number' => 'voucher_number', 'date' => 'date', 'amount' => 'amount', 'restorable' => fn ($r) => in_array($r->status, ['void', 'rejected'], true)],
            'receipt-vouchers' => ['label' => __('Receipt vouchers'), 'model' => ReceiptVoucher::class, 'number' => 'voucher_number', 'date' => 'date', 'amount' => 'amount', 'restorable' => fn ($r) => in_array($r->status, ['void', 'rejected'], true)],
            'bank-transfers' => ['label' => __('Bank transfers'), 'model' => BankTransfer::class, 'number' => 'id', 'date' => 'date', 'amount' => 'amount', 'restorable' => fn ($r) => $r->status === 'void'],
            'expenses' => ['label' => __('Expenses'), 'model' => Expense::class, 'number' => 'expense_number', 'date' => 'expense_date', 'amount' => 'gross_amount', 'restorable' => fn ($r) => $r->status !== 'approved'],
        ];
    }

    public function index(Request $request)
    {
        abort_unless(Auth::user()->isOwner(), 403);

        $types = $this->types();
        $current = array_key_exists($request->query('type'), $types) ? $request->query('type') : 'invoices';
        $def = $types[$current];

        $counts = [];
        foreach ($types as $key => $t) {
            $counts[$key] = $t['model']::onlyTrashed()->count();
        }

        $rows = $def['model']::onlyTrashed()->orderByDesc('deleted_at')->paginate(25)->withQueryString();

        return view('user.recycle-bin.index', ['types' => $types, 'current' => $current, 'def' => $def, 'rows' => $rows, 'counts' => $counts]);
    }

    public function restore(Request $request, string $type, int $id)
    {
        abort_unless(Auth::user()->isOwner(), 403);

        $types = $this->types();
        abort_unless(isset($types[$type]), 404);
        $def = $types[$type];

        $record = $def['model']::onlyTrashed()->findOrFail($id);

        if (! ($def['restorable'])($record)) {
            return back()->withErrors(['restore' => __('This record was posted to the books before it was deleted, so it cannot simply be restored. Post a new entry instead.')]);
        }

        try {
            $record->restore();
        } catch (\Illuminate\Database\QueryException $e) {
            return back()->withErrors(['restore' => __('It could not be restored — its number is probably in use by a newer record.')]);
        }

        AuditLog::record('recycle_bin.restore', $record, __('Restored :type #:ref from the recycle bin', ['type' => $def['label'], 'ref' => $record->{$def['number']}]));

        return back()->with('status', __('Record restored.'));
    }
}
