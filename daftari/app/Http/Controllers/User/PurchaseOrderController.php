<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Item;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\ApprovalChainService;
use App\Services\MpdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class PurchaseOrderController extends Controller
{
    use EnforcesStorageQuota, ExportsCsv, ResolvesPerPage;

    public function index(Request $request)
    {
        $query = PurchaseOrder::with('supplier')
            ->when($request->status, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('order_date')
            ->orderByDesc('id');

        \App\Support\ListSearch::apply($query, $request->query('search'), ['po_number','notes'], ['supplier' => ['name', 'name_ar']]);

        if ($request->query('export') === 'csv') {
            return $this->csvResponse(
                'purchase-orders.csv',
                [__('Number'), __('Supplier'), __('Order date'), __('Total'), __('Status')],
                $query->get()->map(fn ($order) => [
                    $order->po_number,
                    $order->supplier->name,
                    $order->order_date->format('Y-m-d'),
                    number_format($order->total, 2),
                    $order->status,
                ])
            );
        }

        $orders = $query->paginate($this->resolvePerPage($request))->withQueryString();

        $counts = [
            'all' => PurchaseOrder::count(),
            'draft' => PurchaseOrder::where('status', 'draft')->count(),
            'pending_approval' => PurchaseOrder::where('status', 'pending_approval')->count(),
            'approved' => PurchaseOrder::where('status', 'approved')->count(),
            'partially_billed' => PurchaseOrder::where('status', 'partially_billed')->count(),
            'converted' => PurchaseOrder::where('status', 'converted')->count(),
            'void' => PurchaseOrder::where('status', 'void')->count(),
        ];

        return view('user.purchase-orders.index', compact('orders', 'counts'));
    }

    public function create(Request $request)
    {
        $company = Auth::user()->company;

        $fromRequisition = null;
        $prefillItems = collect();

        if ($requisitionId = $request->query('from_requisition')) {
            $fromRequisition = \App\Models\PurchaseRequisition::where('status', 'approved')->with('items')->find($requisitionId);

            if ($fromRequisition) {
                $defaultVatRate = TaxRate::defaultRate($company->id);
                $prefillItems = $fromRequisition->items->map(fn ($requisitionItem) => new PurchaseOrderItem([
                    'item_id' => $requisitionItem->item_id,
                    'unit_id' => $requisitionItem->unit_id,
                    'description' => $requisitionItem->description,
                    'quantity' => $requisitionItem->quantity,
                    'unit_price' => 0,
                    'vat_rate' => $defaultVatRate,
                ]));
            }
        }

        // "Duplicate": the same supplier and lines on a fresh draft.
        $duplicateOf = null;
        if ($duplicateId = $request->query('duplicate')) {
            $duplicateOf = PurchaseOrder::with('items')->find($duplicateId);

            if ($duplicateOf) {
                $prefillItems = $duplicateOf->items->map(fn ($i) => new PurchaseOrderItem([
                    'item_id' => $i->item_id, 'unit_id' => $i->unit_id, 'description' => $i->description,
                    'quantity' => $i->quantity, 'unit_price' => $i->unit_price, 'vat_rate' => $i->vat_rate,
                ]))->values();
            }
        }

        // Award from a request for quotation: the winning supplier, their quote
        // reference and their prices go straight onto a new order.
        $fromRfq = null;
        $rfqOrder = [];

        if ($rfqId = $request->query('from_rfq')) {
            $fromRfq = \App\Models\Rfq::whereIn('status', ['draft', 'sent'])->with('items')->find($rfqId);
            $invite = $fromRfq?->invitations()->with('quoteLines')->where('status', 'quoted')->find($request->query('rfq_supplier'));

            if ($fromRfq && $invite) {
                $defaultVatRate = TaxRate::defaultRate($company->id);
                $prices = $invite->quoteLines->pluck('unit_price', 'rfq_item_id');
                $prefillItems = $fromRfq->items->filter(fn ($line) => $prices->has($line->id))->map(fn ($line) => new PurchaseOrderItem([
                    'item_id' => $line->item_id,
                    'unit_id' => $line->unit_id,
                    'description' => $line->description,
                    'quantity' => $line->quantity,
                    'unit_price' => $prices[$line->id],
                    'vat_rate' => $defaultVatRate,
                ]))->values();
                $rfqOrder = ['supplier_id' => $invite->supplier_id, 'quotation_reference' => $invite->quote_reference ?: $fromRfq->rfq_number, 'project_id' => $fromRfq->project_id];
                // An approved requisition behind the RFQ is converted along with the order.
                $fromRequisition = $fromRfq->requisition?->status === 'approved' ? $fromRfq->requisition : $fromRequisition;
            } else {
                $fromRfq = null;
            }
        }

        return view('user.purchase-orders.form', [
            'fromRfq' => $fromRfq,
            'order' => new PurchaseOrder(array_merge(['order_date' => now()->toDateString(), 'project_id' => $fromRequisition?->project_id], $duplicateOf ? ['supplier_id' => $duplicateOf->supplier_id, 'project_id' => $duplicateOf->project_id, 'discount_type' => $duplicateOf->discount_type, 'discount_value' => $duplicateOf->discount_value, 'notes' => $duplicateOf->notes] : [], $rfqOrder)),
            'suppliers' => Supplier::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'nextNumberPreview' => $company->po_prefix.'-'.str_pad((string) $company->next_po_number, 5, '0', STR_PAD_LEFT),
            'fromRequisition' => $fromRequisition,
            'prefillItems' => $prefillItems,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $postImmediately = $request->boolean('post_immediately');

        $order = DB::transaction(function () use ($data) {
            $company = Auth::user()->company;

            $order = PurchaseOrder::create([
                'supplier_id' => $data['supplier_id'],
                'project_id' => $data['project_id'] ?? null,
                'quotation_reference' => $data['quotation_reference'] ?? null,
                'branch_id' => Auth::user()->documentBranchId(),
                'created_by' => Auth::id(),
                'po_number' => $company->nextPoNumber(),
                'status' => 'draft',
                'order_date' => $data['order_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->syncItems($order, $data['items']);
            $order->recalculateTotals();

            if ($rfqId = $data['from_rfq_id'] ?? null) {
                \App\Models\Rfq::whereIn('status', ['draft', 'sent'])->whereKey($rfqId)->update([
                    'status' => 'awarded',
                    'awarded_supplier_id' => $data['supplier_id'],
                    'purchase_order_id' => $order->id,
                ]);
            }

            if ($requisitionId = $data['from_requisition_id'] ?? null) {
                \App\Models\PurchaseRequisition::where('status', 'approved')->whereKey($requisitionId)->update([
                    'status' => 'converted',
                    'purchase_order_id' => $order->id,
                ]);
            }

            return $order;
        });

        $status = null;

        if ($postImmediately) {
            $status = $this->submitForApproval($order)
                ? __('Purchase order created and submitted for approval.')
                : __('Purchase order created and approved.');
        }

        return redirect()->route('app.purchase-orders.show', $order)->with('status', $status ?? __('Purchase order created.'));
    }

    public function edit(PurchaseOrder $purchaseOrder)
    {
        // Mirrors QuotationController::edit()'s security finding D-2:
        // once a PO leaves draft (submitted for approval, approved,
        // billed, voided) it may already have driven downstream state —
        // an approver's decision, a bill raised against its items, stock
        // received — so editing it after that point could silently
        // invalidate records that point at its current items/totals.
        if ($purchaseOrder->status !== 'draft') {
            return redirect()->route('app.purchase-orders.show', $purchaseOrder)
                ->withErrors(['purchase_order' => __('Only draft purchase orders can be edited — this one has already been submitted. Create a new purchase order instead.')]);
        }

        $purchaseOrder->load('items');

        return view('user.purchase-orders.form', [
            'order' => $purchaseOrder,
            'suppliers' => Supplier::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'nextNumberPreview' => $purchaseOrder->po_number,
        ]);
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder)
    {
        // See edit() — must also be enforced here, not just when loading
        // the form, since this action can be reached directly.
        if ($purchaseOrder->status !== 'draft') {
            return redirect()->route('app.purchase-orders.show', $purchaseOrder)
                ->withErrors(['purchase_order' => __('Only draft purchase orders can be edited — this one has already been submitted. Create a new purchase order instead.')]);
        }

        $data = $this->validated($request);
        $postImmediately = $request->boolean('post_immediately');

        DB::transaction(function () use ($purchaseOrder, $data) {
            $purchaseOrder->update([
                'supplier_id' => $data['supplier_id'],
                'project_id' => $data['project_id'] ?? null,
                'quotation_reference' => $data['quotation_reference'] ?? null,
                'order_date' => $data['order_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'notes' => $data['notes'] ?? null,
            ]);

            $purchaseOrder->items()->delete();
            $this->syncItems($purchaseOrder, $data['items']);
            $purchaseOrder->recalculateTotals();
        });

        $status = null;

        if ($postImmediately) {
            $status = $this->submitForApproval($purchaseOrder->refresh())
                ? __('Purchase order updated and submitted for approval.')
                : __('Purchase order updated and approved.');
        }

        return redirect()->route('app.purchase-orders.show', $purchaseOrder)->with('status', $status ?? __('Purchase order updated.'));
    }

    public function show(PurchaseOrder $purchaseOrder)
    {
        $purchaseOrder->load('items.billItems.bill', 'supplier', 'project', 'bills', 'attachments');

        $template = $purchaseOrder->company->defaultTemplateFor('purchase_order');

        return view('user.purchase-orders.show', ['order' => $purchaseOrder, 'template' => $template]);
    }

    public function emailOrder(PurchaseOrder $purchaseOrder, MpdfRenderer $renderer, \App\Services\CompanyMailService $mailService)
    {
        if (! in_array($purchaseOrder->status, ['approved', 'partially_billed'], true)) {
            return back()->withErrors(['email' => __('Only an approved purchase order can be emailed to the supplier.')]);
        }

        $recipient = $purchaseOrder->supplier?->email;
        if (! $recipient) {
            return back()->withErrors(['email' => __('This supplier has no email address on file. Add one on the supplier record first.')]);
        }

        $pdf = $renderer->render('documents.print.purchase-order-pdf', $purchaseOrder->pdfData());

        $mailService->applyFor($purchaseOrder->company);
        \Illuminate\Support\Facades\Mail::to($recipient)->send(new \App\Mail\PurchaseOrderMail($purchaseOrder, $pdf));

        $purchaseOrder->update(['emailed_at' => now(), 'emailed_to' => $recipient]);
        AuditLog::record('purchase_order.email', $purchaseOrder, __('Emailed purchase order :number to :email', ['number' => $purchaseOrder->po_number, 'email' => $recipient]));

        return back()->with('status', __('Purchase order emailed to :email.', ['email' => $recipient]));
    }

    public function downloadPdf(PurchaseOrder $purchaseOrder, MpdfRenderer $renderer)
    {
        $purchaseOrder->loadMissing('attachments');

        $basePdf = $renderer->render('documents.print.purchase-order-pdf', $purchaseOrder->pdfData());

        // Fold in every PDF attachment (a sub-vendor's own quotation,
        // required approval documents, ...) as trailing pages, so
        // "Download PDF" hands over one complete package instead of
        // leaving the recipient to open several files separately.
        // Non-PDF attachments (images, Word docs) stay downloadable
        // individually from the PO page but aren't merged in here.
        $attachmentPdfs = $purchaseOrder->attachments
            ->where('mime_type', 'application/pdf')
            ->map(fn ($attachment) => Storage::disk('public')->exists($attachment->path) ? Storage::disk('public')->get($attachment->path) : null)
            ->filter()
            ->values()
            ->all();

        $pdf = $renderer->mergePdfs([$basePdf, ...$attachmentPdfs]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$purchaseOrder->po_number.'.pdf"',
        ]);
    }

    public function approve(PurchaseOrder $purchaseOrder)
    {
        // A plain draft (never crossed the approval threshold) can still
        // be self-approved by anyone with the ordinary "purchases"
        // permission this route already requires — the stricter
        // approval check only matters once it's actually sitting in
        // pending_approval, waiting on a designated approver.
        if ($purchaseOrder->status === 'pending_approval') {
            $chain = app(ApprovalChainService::class);
            $currentStep = $chain->currentStep($purchaseOrder);

            if ($currentStep) {
                // A company with a configured chain: the current step's
                // role (or the owner) must sign off, and a non-final step
                // just advances the chain — the order stays pending until
                // the last step approves it.
                abort_unless($chain->canActOn($currentStep, Auth::user()), 403);

                if (! $chain->approveStep($currentStep, Auth::user())) {
                    $chain->notifyStepApprovers($chain->currentStep($purchaseOrder), fn (User $user) => $user->notify(new GenericNotification(
                        category: 'approvals',
                        title: __('Purchase order awaiting your approval'),
                        body: __(':number — :amount :currency', ['number' => $purchaseOrder->po_number, 'amount' => number_format((float) $purchaseOrder->total, 2), 'currency' => $purchaseOrder->company->currency]),
                        url: route('app.purchase-orders.show', $purchaseOrder),
                        icon: 'purchases',
                    )));

                    return back()->with('status', __('Approved — waiting on the next approver.'));
                }
            } else {
                // No chain configured for this company — the older flat
                // "approvals" permission gate.
                abort_unless(Auth::user()->hasPermission('approvals'), 403);
            }

            $purchaseOrder->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            AuditLog::record('purchase_order.approve', $purchaseOrder, __('Approved purchase order :number', ['number' => $purchaseOrder->po_number]));
        } elseif ($purchaseOrder->status === 'draft') {
            $purchaseOrder->update(['status' => 'approved']);
        }

        return back()->with('status', __('Purchase order approved.'));
    }

    public function reject(Request $request, PurchaseOrder $purchaseOrder)
    {
        $chain = app(ApprovalChainService::class);
        $currentStep = $purchaseOrder->status === 'pending_approval' ? $chain->currentStep($purchaseOrder) : null;

        if ($currentStep) {
            abort_unless($chain->canActOn($currentStep, Auth::user()), 403);
        } else {
            abort_unless(Auth::user()->hasPermission('approvals'), 403);
        }

        abort_unless($purchaseOrder->status === 'pending_approval', 404);

        $data = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:1000']]);

        if ($currentStep) {
            $chain->rejectCurrent($purchaseOrder, Auth::user(), $data['rejection_reason'] ?? null);
        }

        $purchaseOrder->update([
            'status' => 'rejected',
            'approved_by' => Auth::id(),
            'approved_at' => now(),
            'rejection_reason' => $data['rejection_reason'] ?? null,
        ]);

        AuditLog::record('purchase_order.reject', $purchaseOrder, __('Rejected purchase order :number', ['number' => $purchaseOrder->po_number]));

        if ($purchaseOrder->created_by) {
            User::find($purchaseOrder->created_by)?->notify(new GenericNotification(
                category: 'approvals',
                title: __('Purchase order rejected'),
                body: __('Purchase order :number was rejected.', ['number' => $purchaseOrder->po_number]),
                url: route('app.purchase-orders.show', $purchaseOrder),
                icon: 'purchases',
            ));
        }

        return back()->with('status', __('Purchase order rejected.'));
    }

    public function void(PurchaseOrder $purchaseOrder)
    {
        // Blocked once any bill has been raised against this order
        // (partially or fully billed) — voiding it at that point would
        // leave real bills pointing at a cancelled order. Previously
        // this silently did nothing and still reported "voided" either
        // way; it now actually says so, and — same as every other
        // void/cancel action in this app (bill.void, invoice.cancel) —
        // logs what happened once it actually does.
        if (in_array($purchaseOrder->status, ['converted', 'partially_billed'], true)) {
            return back()->withErrors(['purchase_order' => __('This purchase order cannot be voided — a bill has already been raised against it.')]);
        }

        $purchaseOrder->update(['status' => 'void']);

        AuditLog::record('purchase_order.void', $purchaseOrder, __('Voided purchase order :number', ['number' => $purchaseOrder->po_number]));

        return back()->with('status', __('Purchase order voided.'));
    }

    /**
     * A purchase order can be delivered — and therefore billed — across
     * several shipments, not just all at once. This shows the remaining
     * (ordered minus already-billed) quantity per line, defaulting the
     * bill quantity to whatever's left; storeBill() below enforces that a
     * bill can never claim more than a line's remaining quantity.
     */
    public function billForm(PurchaseOrder $purchaseOrder)
    {
        if (! in_array($purchaseOrder->status, ['approved', 'partially_billed'], true)) {
            return back()->withErrors(['purchase_order' => __('This purchase order is not open for billing.')]);
        }

        $purchaseOrder->load('items');

        if ($purchaseOrder->isFullyBilled()) {
            return back()->withErrors(['purchase_order' => __('This purchase order has already been fully billed.')]);
        }

        $company = Auth::user()->company;

        return view('user.purchase-orders.bill-form', [
            'order' => $purchaseOrder,
            'warehouses' => \App\Models\Warehouse::orderBy('name')->get(),
            'nextNumberPreview' => $company->bill_prefix.'-'.str_pad((string) $company->next_bill_number, 5, '0', STR_PAD_LEFT),
        ]);
    }

    public function storeBill(Request $request, PurchaseOrder $purchaseOrder)
    {
        if (! in_array($purchaseOrder->status, ['approved', 'partially_billed'], true)) {
            return back()->withErrors(['purchase_order' => __('This purchase order is not open for billing.')]);
        }

        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'bill_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:bill_date'],
            'warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['required', Rule::exists('purchase_order_items', 'id')],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $rows = array_values(array_filter($data['items'], fn ($row) => (float) $row['quantity'] > 0));

        if (empty($rows)) {
            return back()->withErrors(['items' => __('Bill at least one line item.')])->withInput();
        }

        $purchaseOrder->load('items');
        $poItemsById = $purchaseOrder->items->keyBy('id');

        foreach ($rows as $row) {
            $poItem = $poItemsById->get((int) $row['purchase_order_item_id']);

            if (! $poItem || (float) $row['quantity'] - $poItem->remainingQuantity() > 0.01) {
                return back()->withErrors(['items' => __('One or more lines bill more than the remaining ordered quantity.')])->withInput();
            }

            // 3-way match: with goods receipts on, a bill may only cover goods
            // that have actually been received and not yet billed.
            if (Auth::user()->company->goods_receipts_enabled && (float) $row['quantity'] - $poItem->billableReceivedQuantity() > 0.01) {
                return back()->withErrors(['items' => __('One or more lines bill more than has been received. Record a goods receipt first.')])->withInput();
            }
        }

        $bill = DB::transaction(function () use ($purchaseOrder, $data, $rows) {
            $company = Auth::user()->company;

            $bill = Bill::create([
                'supplier_id' => $purchaseOrder->supplier_id,
                'project_id' => $purchaseOrder->project_id,
                'branch_id' => $purchaseOrder->branch_id ?? $company->default_branch_id,
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'purchase_order_id' => $purchaseOrder->id,
                'created_by' => Auth::id(),
                'bill_number' => $company->nextBillNumber(),
                'status' => 'draft',
                'bill_date' => $data['bill_date'],
                'due_date' => $data['due_date'] ?? null,
                'currency' => $company->currency,
                'notes' => $purchaseOrder->notes,
            ]);

            foreach ($rows as $sort => $row) {
                $poItem = $purchaseOrder->items->firstWhere('id', (int) $row['purchase_order_item_id']);

                $line = new BillItem([
                    'bill_id' => $bill->id,
                    'item_id' => $poItem->item_id,
                    'unit_id' => $poItem->unit_id,
                    'purchase_order_item_id' => $poItem->id,
                    'description' => $row['description'],
                    'name_ar' => $poItem->name_ar,
                    'item_description' => $poItem->item_description,
                    'quantity' => $row['quantity'],
                    'unit_price' => $row['unit_price'],
                    'vat_rate' => $row['vat_rate'],
                    'sort_order' => $sort,
                ]);
                $line->recalculate();
                $line->save();
            }

            $bill->recalculateTotals();

            $purchaseOrder->update([
                'status' => $purchaseOrder->fresh(['items.billItems.bill'])->isFullyBilled() ? 'converted' : 'partially_billed',
                'converted_bill_id' => $bill->id,
            ]);

            return $bill;
        });

        AuditLog::record('purchase_order.bill', $purchaseOrder, __('Billed purchase order :number (:bill)', ['number' => $purchaseOrder->po_number, 'bill' => $bill->bill_number]));

        return redirect()->route('app.bills.show', $bill)->with('status', __('Bill created from purchase order.'));
    }

    public function storeAttachment(Request $request, PurchaseOrder $purchaseOrder)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($purchaseOrder->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');

        $purchaseOrder->attachments()->create([
            'company_id' => $purchaseOrder->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('po-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(PurchaseOrder $purchaseOrder, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === PurchaseOrder::class && $attachment->attachable_id === $purchaseOrder->id, 404);

        if (in_array($purchaseOrder->status, ['approved', 'partially_billed', 'converted'], true) && \App\Support\RecordRetentionPolicy::isWithinRetentionWindow($purchaseOrder->order_date)) {
            return back()->withErrors(['attachment' => __('This purchase order is within the :years-year record retention period required by Saudi VAT law — its attachments cannot be removed.', ['years' => \App\Support\RecordRetentionPolicy::RETENTION_YEARS])]);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }

    /**
     * Puts a just-created/edited order through whichever approval gate
     * applies — a configured multi-tier chain if the company has defined
     * one for purchase orders, otherwise the older flat po_approval_threshold
     * gate, unchanged. Returns true when the order was parked in
     * pending_approval, false when it was approved outright.
     */
    private function submitForApproval(PurchaseOrder $order): bool
    {
        $chain = app(ApprovalChainService::class);
        $total = (float) $order->total;

        if ($chain->isConfigured('purchase_order')) {
            $steps = $chain->applicableSteps('purchase_order', $total);

            if ($steps->isEmpty()) {
                $order->update(['status' => 'approved']);

                return false;
            }

            $order->update(['status' => 'pending_approval']);
            $chain->start($order, $steps);
            $chain->notifyStepApprovers($chain->currentStep($order), fn (User $user) => $user->notify(new GenericNotification(
                category: 'approvals',
                title: __('Purchase order awaiting your approval'),
                body: __(':number — :amount :currency', ['number' => $order->po_number, 'amount' => number_format($total, 2), 'currency' => $order->company->currency]),
                url: route('app.purchase-orders.show', $order),
                icon: 'purchases',
            )));

            return true;
        }

        if ($order->company->poRequiresApproval($total)) {
            $order->update(['status' => 'pending_approval']);
            $this->notifyApprovers($order);

            return true;
        }

        $order->update(['status' => 'approved']);

        return false;
    }

    private function notifyApprovers(PurchaseOrder $order): void
    {
        User::where('company_id', $order->company_id)
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('approvals'))
            ->each(fn (User $user) => $user->notify(new GenericNotification(
                category: 'approvals',
                title: __('Purchase order awaiting approval'),
                body: __(':number — :amount :currency', ['number' => $order->po_number, 'amount' => number_format($order->total, 2), 'currency' => $order->company->currency]),
                url: route('app.purchase-orders.show', $order),
                icon: 'purchases',
            )));
    }

    private function syncItems(PurchaseOrder $order, array $items): void
    {
        foreach ($items as $sort => $row) {
            // See InvoiceController::syncItems — freezes the item's Arabic
            // name/description so later product edits don't rewrite this
            // purchase order's historical display.
            $item = ! empty($row['item_id']) ? Item::find($row['item_id']) : null;

            $line = new PurchaseOrderItem([
                'purchase_order_id' => $order->id,
                'item_id' => $row['item_id'] ?? null,
                'unit_id' => $row['unit_id'] ?? null,
                'description' => $row['description'],
                'name_ar' => $item?->name_ar,
                'item_description' => $item?->description,
                'quantity' => $row['quantity'],
                'unit_price' => $row['unit_price'],
                'vat_rate' => $row['vat_rate'] ?? TaxRate::defaultRate($order->company_id),
                'sort_order' => $sort,
            ]);
            $line->recalculate();
            $line->save();
        }
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'quotation_reference' => ['nullable', 'string', 'max:60'],
            'from_requisition_id' => ['nullable', Rule::exists('purchase_requisitions', 'id')->where('company_id', $companyId)],
            'from_rfq_id' => ['nullable', Rule::exists('rfqs', 'id')->where('company_id', $companyId)],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.unit_id' => ['nullable', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
    }
}
