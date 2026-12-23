<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\ItemStock;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Services\Accounting\LedgerPostingService;
use App\Services\MpdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PurchaseReturnController extends Controller
{
    use ResolvesPerPage;

    private const ELIGIBLE_STATUSES = ['posted'];

    public function index(Request $request)
    {
        $purchaseReturns = PurchaseReturn::with('supplier', 'bill')
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        return view('user.purchase-returns.index', compact('purchaseReturns'));
    }

    public function eligibleBills(Request $request)
    {
        $search = trim((string) $request->query('q'));

        $bills = Bill::with('supplier')
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->when($search !== '', fn ($q) => $q->where(fn ($q2) => $q2
                ->where('bill_number', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn ($q3) => $q3->where('name', 'like', "%{$search}%"))))
            ->latest('bill_date')
            ->take(20)
            ->get()
            ->filter(fn ($bill) => $bill->remainingReturnableTotal() > 0.01)
            ->map(fn ($bill) => [
                'id' => $bill->id,
                'bill_number' => $bill->bill_number,
                'supplier_name' => $bill->supplier->name,
                'bill_date' => $bill->bill_date->format('Y-m-d'),
                'total' => number_format($bill->total, 2),
                'returnable' => number_format($bill->remainingReturnableTotal(), 2),
            ])
            ->values();

        return response()->json($bills);
    }

    public function create(Request $request)
    {
        $billId = $request->query('bill_id');

        if (! $billId) {
            return view('user.purchase-returns.select-bill');
        }

        $bill = Bill::with(['items.item', 'supplier', 'branch'])->findOrFail($billId);

        if (! in_array($bill->status, self::ELIGIBLE_STATUSES, true) || $bill->remainingReturnableTotal() <= 0.01) {
            return redirect()->route('app.purchase-returns.create')->withErrors(['bill' => __('This bill is no longer eligible for a purchase return.')]);
        }

        $company = Auth::user()->company;

        return view('user.purchase-returns.form', [
            'bill' => $bill,
            'nextNumberPreview' => $company->purchase_return_prefix.'-'.str_pad((string) $company->next_purchase_return_number, 5, '0', STR_PAD_LEFT),
        ]);
    }

    public function store(Request $request)
    {
        $companyId = Auth::user()->company_id;

        // Security audit finding M-23: both were bare, unscoped exists
        // rules — "safe" today only because bill_id is re-fetched through
        // Bill::findOrFail() below (404s instead of failing validation
        // cleanly) and bill_item_id is never looked up directly by that
        // id elsewhere in this method. bill_items has no company_id of
        // its own, so that one scopes through bill_id instead, which is
        // itself now validated as company-owned.
        $data = $request->validate([
            'bill_id' => ['required', Rule::exists('bills', 'id')->where('company_id', $companyId)],
            'issue_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'reason_type' => ['nullable', Rule::in(PurchaseReturn::REASON_TYPES)],
            'items' => ['required', 'array', 'min:1'],
            // bill_item_id deliberately stays unscoped here — see
            // CrossTenantLineItemTest / "commercial audit finding A6":
            // the source line is re-looked-up through $bill->items()
            // below, which already can't cross a tenant boundary, and a
            // foreign id is meant to resolve to null there rather than
            // reject the whole purchase return.
            'items.*.bill_item_id' => ['nullable', Rule::exists('bill_items', 'id')],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $data['items'] = array_values(array_filter($data['items'], fn ($row) => (float) $row['quantity'] > 0));

        if (empty($data['items'])) {
            return back()->withErrors(['items' => __('Return at least one line item.')])->withInput();
        }

        $bill = Bill::findOrFail($data['bill_id']);

        $requestedTotal = array_sum(array_map(function ($row) {
            $lineSubtotal = (float) $row['quantity'] * (float) $row['unit_price'];

            return $lineSubtotal + round($lineSubtotal * ((float) $row['vat_rate'] / 100), 2);
        }, $data['items']));

        if ($requestedTotal - $bill->remainingReturnableTotal() > 0.01) {
            return back()->withErrors(['items' => __('This purchase return exceeds the amount remaining on the bill.')])->withInput();
        }

        $purchaseReturn = DB::transaction(function () use ($data, $bill) {
            $company = Auth::user()->company;

            $purchaseReturn = PurchaseReturn::create([
                'bill_id' => $bill->id,
                'supplier_id' => $bill->supplier_id,
                'branch_id' => $bill->branch_id,
                'created_by' => Auth::id(),
                'return_number' => $company->nextPurchaseReturnNumber(),
                'issue_date' => $data['issue_date'],
                'reason' => $data['reason'] ?? null,
                'reason_type' => $data['reason_type'] ?? null,
                'status' => 'issued',
                'currency' => $bill->currency,
                'exchange_rate' => $bill->exchange_rate,
            ]);

            foreach ($data['items'] as $row) {
                // Scoped through the already-validated (company-owned)
                // $bill rather than BillItem::find() directly — bill_items
                // carries no company_id of its own, so an unscoped find()
                // would happily return another company's line item for a
                // guessed sequential id (only unit_id would actually leak;
                // amounts/description here are attacker-supplied either
                // way, but the read itself is a real cross-tenant boundary
                // violation this closes).
                $sourceLine = ! empty($row['bill_item_id'])
                    ? $bill->items()->find($row['bill_item_id'])
                    : null;

                $item = new PurchaseReturnItem([
                    'purchase_return_id' => $purchaseReturn->id,
                    'bill_item_id' => $row['bill_item_id'] ?? null,
                    'unit_id' => $sourceLine?->unit_id,
                    'description' => $row['description'],
                    // Carried over from the bill line's own frozen snapshot
                    // (see BillController::syncItems) rather than re-read
                    // from the live Item.
                    'name_ar' => $sourceLine?->name_ar,
                    'item_description' => $sourceLine?->item_description,
                    'quantity' => $row['quantity'],
                    'unit_price' => $row['unit_price'],
                    'vat_rate' => $row['vat_rate'],
                ]);
                $item->recalculate();
                $item->save();
            }

            $purchaseReturn->recalculateTotals();

            // Audit finding INV-03: a purchase return previously never
            // touched stock at all — goods physically going back to the
            // supplier left ItemStock exactly as if they were still on
            // hand, so recorded stock silently drifted above what was
            // actually in the warehouse every time one was issued.
            $this->guardStockOut($purchaseReturn, $bill);
            $this->applyStock($purchaseReturn, $bill, -1);

            // Audit finding GL-03: posting used to commit outside this
            // transaction — a ledger-posting failure left a fully issued,
            // numbered purchase return permanently on the books with no
            // corresponding journal entry. Posting inside the same
            // transaction means a failure here rolls back the return too.
            app(LedgerPostingService::class)->postPurchaseReturn($purchaseReturn);

            return $purchaseReturn;
        });

        AuditLog::record('purchase_return.create', $purchaseReturn, __('Issued purchase return :number', ['number' => $purchaseReturn->return_number]));

        return redirect()->route('app.purchase-returns.show', $purchaseReturn)->with('status', __('Purchase return issued.'));
    }

    public function show(PurchaseReturn $purchaseReturn)
    {
        $purchaseReturn->load('items', 'supplier', 'bill');
        $template = $purchaseReturn->company->defaultTemplateFor('bill');

        return view('user.purchase-returns.show', compact('purchaseReturn', 'template'));
    }

    public function downloadPdf(PurchaseReturn $purchaseReturn, MpdfRenderer $renderer)
    {
        $purchaseReturn->loadMissing('items', 'supplier', 'bill');

        $doc = [
            'type_label' => __('Purchase Return'),
            'type_label_ar' => 'مرتجع مشتريات',
            'number' => $purchaseReturn->return_number,
            'date_label' => __('Issued'),
            'date' => $purchaseReturn->issue_date,
            'ref_no' => $purchaseReturn->bill->bill_number,
            'party_label' => __('Return to'),
            'party_label_ar' => 'المورد',
            'party' => $purchaseReturn->supplier,
            'lines' => $purchaseReturn->items,
            'subtotal' => $purchaseReturn->subtotal,
            'vat_total' => $purchaseReturn->vat_total,
            'total' => $purchaseReturn->total,
            'notes' => $purchaseReturn->reasonTypeLabel()
                ? $purchaseReturn->reasonTypeLabel().($purchaseReturn->reason ? ' — '.$purchaseReturn->reason : '')
                : $purchaseReturn->reason,
        ];

        $pdf = $renderer->render('documents.print.pdf', [
            'doc' => $doc,
            'company' => $purchaseReturn->company,
            'template' => $purchaseReturn->company->defaultTemplateFor('bill'),
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$purchaseReturn->return_number.'.pdf"',
        ]);
    }

    public function void(PurchaseReturn $purchaseReturn, LedgerPostingService $ledger)
    {
        if ($purchaseReturn->status === 'void') {
            return back();
        }

        DB::transaction(function () use ($purchaseReturn, $ledger) {
            // Audit finding INV-03: voiding must give the stock back, the
            // same way reversing the ledger entry gives the GL impact back.
            $this->applyStock($purchaseReturn, $purchaseReturn->bill, 1);

            $ledger->reverse($purchaseReturn->company, 'purchase_return', $purchaseReturn->id, __('Purchase return :number voided', ['number' => $purchaseReturn->return_number]));
            $purchaseReturn->update(['status' => 'void']);
        });

        AuditLog::record('purchase_return.void', $purchaseReturn, __('Voided purchase return :number', ['number' => $purchaseReturn->return_number]));

        return back()->with('status', __('Purchase return voided.'));
    }

    /**
     * Audit finding INV-03: a purchase return has no warehouse of its own
     * — it ships stock back out of wherever the original bill received it
     * into, so this only moves anything when that bill actually put stock
     * on hand in the first place ($bill->warehouse_id set and
     * $bill->stock_received true). A freeform return line with no
     * bill_item_id (see the "freeform line" support in store()) has no
     * item to resolve and is silently skipped, same as BillController's
     * own applyStock() skips a non-tracked item.
     */
    /** Goods going back to the supplier leave the warehouse, so the company's stock-control mode applies. */
    private function guardStockOut(PurchaseReturn $purchaseReturn, Bill $bill): void
    {
        if (! $bill->warehouse_id || ! $bill->stock_received) {
            return;
        }

        $purchaseReturn->loadMissing('items.billItem.item');
        $needs = [];
        foreach ($purchaseReturn->items as $line) {
            $item = $line->billItem?->item;
            if ($item && $item->track_inventory) {
                $needs[$item->id] = ($needs[$item->id] ?? 0) + $item->baseQuantityFor((float) $line->quantity, $line->unit_id);
            }
        }

        app(\App\Services\StockAvailability::class)->guardOut($bill->company, $needs, (int) $bill->warehouse_id);
    }

    private function applyStock(PurchaseReturn $purchaseReturn, Bill $bill, int $direction): void
    {
        if (! $bill->warehouse_id || ! $bill->stock_received) {
            return;
        }

        $purchaseReturn->loadMissing('items.billItem.item');

        foreach ($purchaseReturn->items as $line) {
            $item = $line->billItem?->item;

            if (! $item || ! $item->track_inventory) {
                continue;
            }

            $stock = ItemStock::firstOrCreate(
                ['item_id' => $item->id, 'warehouse_id' => $bill->warehouse_id],
                ['quantity' => 0]
            );

            $baseQuantity = $item->baseQuantityFor((float) $line->quantity, $line->unit_id);

            $stock->increment('quantity', $baseQuantity * $direction);
        }
    }
}
