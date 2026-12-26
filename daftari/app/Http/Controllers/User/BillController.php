<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesApprovalSeparation;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\CostCenterLink;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PaymentVoucher;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\WhtRate;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Purchases\SupplierBalanceService;
use App\Services\MpdfRenderer;
use App\Support\Currencies;
use App\Support\Money;
use App\Support\RecordRetentionPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class BillController extends Controller
{
    use EnforcesApprovalSeparation, EnforcesStorageQuota, ExportsCsv, ResolvesPerPage;

    public function index(Request $request)
    {
        $query = Bill::with('supplier')
            ->when($request->status, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('bill_date')
            ->orderByDesc('id');

        \App\Support\ListSearch::apply($query, $request->query('search'), ['bill_number','notes'], ['supplier' => ['name', 'name_ar']]);
        \App\Models\Tag::filter($query, $request->query('tag'), 'bill');

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('bills.csv', $this->csvHeader(), $query->get()->map(fn ($bill) => $this->csvRow($bill)));
        }

        $bills = $query->paginate($this->resolvePerPage($request))->withQueryString();

        $counts = [
            'all' => Bill::count(),
            'draft' => Bill::where('status', 'draft')->count(),
            'posted' => Bill::where('status', 'posted')->count(),
            'void' => Bill::where('status', 'void')->count(),
        ];

        return view('user.bills.index', compact('bills', 'counts'));
    }

    /**
     * Audit finding MEDIUM-15: no list page could act on more than one
     * record at a time. Exports exactly the checked rows, independent of
     * the current filter.
     */
    public function bulkExport(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $bills = Bill::with('supplier')->whereIn('id', $ids)->orderByDesc('bill_date')->orderByDesc('id')->get();

        return $this->csvResponse('bills-selected.csv', $this->csvHeader(), $bills->map(fn ($bill) => $this->csvRow($bill)));
    }

    /**
     * Void is the only bulk-safe destructive action a bill has — there's
     * no bill delete at all, and void() reverses both stock and the ledger
     * posting, so only currently-posted bills are eligible; an already-
     * void or still-draft bill is skipped rather than double-reversed.
     */
    /**
     * The selected bills as one ZIP of PDFs (up to 50 at a time), each one
     * rendered exactly like its own "Download PDF".
     */
    public function bulkPdf(Request $request, MpdfRenderer $renderer)
    {
        $ids = $this->validatedBulkIds($request);

        if (count($ids) > \App\Support\PdfZip::MAX_FILES) {
            return back()->withErrors(['bulk' => __('Select at most :max documents at a time for a PDF download.', ['max' => \App\Support\PdfZip::MAX_FILES])]);
        }

        $files = [];

        foreach (Bill::whereIn('id', $ids)->orderBy('id')->get() as $doc) {
            $files[$doc->bill_number.'.pdf'] = $this->downloadPdf($doc, $renderer)->getContent();
        }

        return \App\Support\PdfZip::download('bills-pdfs.zip', $files);
    }

    public function bulkVoid(Request $request, LedgerPostingService $ledger)
    {
        if (Auth::user()->company->require_void_reason) {
            return back()->withErrors(['bills' => __('A reason is required to void a bill, so void them one at a time.')]);
        }

        $ids = $this->validatedBulkIds($request);
        $bills = Bill::whereIn('id', $ids)->get();

        $voided = 0;
        $refused = [];

        foreach ($bills as $bill) {
            if ($bill->status !== 'posted') {
                continue;
            }

            // void() refuses a bill that has payments or purchase returns
            // against it and says so by redirecting back with an error,
            // so what it returned can't be counted as a success — look at
            // whether the bill actually ended up void.
            $response = $this->void($bill, $ledger, $request);

            if ($bill->fresh()->status === 'void') {
                $voided++;
            } else {
                $refused[] = $bill->bill_number;
                // void()'s own error would otherwise sit next to a "voided" total.
                $response->getSession()?->forget('errors');
            }
        }

        $skipped = $bills->count() - $voided;

        $redirect = back()->with('status', $skipped > 0
            ? __(':voided voided, :skipped skipped — only posted bills can be bulk voided.', ['voided' => $voided, 'skipped' => $skipped])
            : __(':voided bill(s) voided.', ['voided' => $voided]));

        if ($refused) {
            $redirect->withErrors(['bills' => __('Not voided: :numbers. A bill with payments or purchase returns recorded against it has to be voided on its own page, after those are voided.', ['numbers' => implode(', ', $refused)])]);
        }

        return $redirect;
    }

    private function validatedBulkIds(Request $request): array
    {
        return $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'];
    }

    private function csvHeader(): array
    {
        return [__('Number'), __('Supplier'), __('Date'), __('Total'), __('Balance'), __('Status')];
    }

    private function csvRow(Bill $bill): array
    {
        return [
            $bill->bill_number,
            $bill->supplier->name,
            $bill->bill_date->format('Y-m-d'),
            number_format($bill->total, 2),
            number_format($bill->balanceDue(), 2),
            $bill->status,
        ];
    }

    public function create()
    {
        $company = Auth::user()->company;

        // Lazily backfills the WHT Payable system account + mapping for
        // companies that existed before this feature shipped — mirrors how
        // FixedAssetController backfills its own accounts, since both rely
        // on Account::seedSystemAccounts()/AccountMapping::seedDefaults()
        // being idempotent.
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        WhtRate::seedDefaults($company->id);

        return view('user.bills.form', [
            'bill' => new Bill(['bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'currency' => $company->currency, 'exchange_rate' => 1]),
            'suppliers' => Supplier::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'warehouses' => Warehouse::orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'whtRates' => WhtRate::active()->orderBy('name')->get(),
            'currencies' => Currencies::catalog(),
            'glAccounts' => Account::where('is_active', true)->orderBy('code')->get(),
            'nextNumberPreview' => $company->bill_prefix.'-'.str_pad((string) $company->next_bill_number, 5, '0', STR_PAD_LEFT),
        ]);
    }

    /**
     * Starts a new bill from an existing one: the supplier, lines, tax and notes are carried
     * over and shown in the normal create form (nothing is saved until you press save). The
     * supplier's own invoice reference and the dates are deliberately left blank.
     */
    public function duplicate(Bill $bill)
    {
        $bill->load('items');

        $input = [
            'supplier_id' => $bill->supplier_id, 'project_id' => $bill->project_id, 'warehouse_id' => $bill->warehouse_id,
            'wht_rate_id' => $bill->wht_rate_id, 'reverse_charge' => $bill->reverse_charge ? '1' : null,
            'currency' => $bill->currency, 'exchange_rate' => $bill->exchange_rate,
            'discount_type' => $bill->discount_type, 'discount_value' => $bill->discount_value, 'notes' => $bill->notes,
            'items' => $bill->items->map(fn ($i) => [
                'item_id' => $i->item_id, 'unit_id' => $i->unit_id, 'account_id' => $i->account_id, 'description' => $i->description,
                'quantity' => (float) $i->quantity, 'unit_price' => (float) $i->unit_price, 'vat_rate' => (float) $i->vat_rate,
            ])->values()->all(),
        ];

        return redirect()->route('app.bills.create')->withInput($input)
            ->with('status', __('Copied from bill :number — review it and save.', ['number' => $bill->bill_number]));
    }

    public function store(Request $request, LedgerPostingService $ledger)
    {
        $data = $this->validated($request);
        $postImmediately = $request->boolean('post_immediately');

        if ($duplicate = $this->duplicateOf($data, $request)) {
            return back()->withInput()->with('duplicate_bill', $duplicate->bill_number)->withErrors([
                'supplier_reference' => __('This supplier already has bill :number with the same reference. Tick "Save anyway" if it is a different invoice.', ['number' => $duplicate->bill_number]),
            ]);
        }

        $bill = DB::transaction(function () use ($data) {
            $company = Auth::user()->company;

            $supplier = Supplier::findOrFail($data['supplier_id']);

            // WHT only applies to non-resident suppliers under Saudi tax
            // law — a resident supplier's bill never withholds, even if a
            // category was somehow submitted.
            $whtRateId = (! $supplier->is_resident && ! empty($data['wht_rate_id'])) ? $data['wht_rate_id'] : null;

            $bill = Bill::create([
                'supplier_id' => $data['supplier_id'],
                'project_id' => $data['project_id'] ?? null,
                'branch_id' => Auth::user()->documentBranchId(),
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'wht_rate_id' => $whtRateId,
                'reverse_charge' => (bool) ($data['reverse_charge'] ?? false),
                'created_by' => Auth::id(),
                'bill_number' => $company->nextBillNumber(),
                'supplier_reference' => $data['supplier_reference'] ?? null,
                'status' => 'draft',
                'bill_date' => $data['bill_date'],
                'due_date' => $data['due_date'] ?? ($supplier->payment_terms_days !== null ? \Carbon\Carbon::parse($data['bill_date'])->addDays((int) $supplier->payment_terms_days)->toDateString() : null),
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'currency' => $data['currency'] ?? $company->currency,
                'exchange_rate' => ($data['currency'] ?? $company->currency) === $company->currency ? 1 : ($data['exchange_rate'] ?? 1),
                'notes' => $data['notes'] ?? null,
            ]);

            $this->syncItems($bill, $data['items']);
            $bill->recalculateTotals();

            if (array_key_exists('cost_center_id', $data)) {
                \App\Support\CostCentreChoice::sync($company->id, 'bill', $bill->id, $data['cost_center_id'] ? (int) $data['cost_center_id'] : null);
            }

            if ($whtRateId) {
                $whtBase = (float) $bill->subtotal - (float) $bill->discount_total;
                $bill->wht_amount = round($whtBase * (float) $bill->whtRate->rate / 100, 2);
                $bill->save();
            }

            return $bill;
        });

        AuditLog::record('bill.create', $bill, __('Created bill :number', ['number' => $bill->bill_number]));

        $status = __('Bill created.');

        if ($postImmediately) {
            $status = $this->postOrQueueForApproval($bill, $ledger);
        }

        return redirect()->route('app.bills.show', $bill)->with('status', $status);
    }

    public function show(Bill $bill)
    {
        $bill->load('items.account', 'items.fixedAsset', 'supplier', 'project', 'billPayments', 'attachments', 'paymentAllocations.paymentVoucher');

        $template = $bill->company->defaultTemplateFor('bill');

        // "The list must ONLY show Payment Vouchers where the
        // supplier_id matches the supplier_id of the current Bill" —
        // showing every unlinked voucher in the company risked linking a
        // Transportation Fee voucher to an Asphalt Material bill from a
        // different supplier entirely. A voucher can also now be
        // partially linked across more than one bill (withSum pulls how
        // much of it other bills have already claimed via
        // BillPaymentAllocation), so this no longer excludes a voucher
        // outright the moment any amount of it is linked anywhere —
        // only once nothing is left of it to apply.
        $linkableVouchers = PaymentVoucher::where('status', 'issued')
            ->whereNull('bill_id')
            ->where('supplier_id', $bill->supplier_id)
            ->withSum('billPaymentAllocations as allocated_amount', 'amount')
            ->orderByDesc('date')
            ->get()
            ->map(function (PaymentVoucher $voucher) {
                $voucher->allocated_amount = round((float) ($voucher->allocated_amount ?? 0), 2);
                // An advance the supplier paid back is no longer there to be linked.
                $voucher->remaining_amount = round((float) $voucher->amount - $voucher->allocated_amount - $voucher->advanceRefunded(), 2);

                return $voucher;
            })
            ->filter(fn (PaymentVoucher $voucher) => $voucher->remaining_amount > 0.004)
            ->values();

        $bankAccounts = $this->isForeign($bill) && $bill->status === 'posted'
            ? BankAccount::where('is_active', true)->orderBy('name')->get()
            : collect();

        // Debits already sitting on this supplier's own ledger account from manual journal entries
        // (a prepayment booked before the bill arrived) — settled here without a second entry.
        $balanceService = app(SupplierBalanceService::class);
        $supplierDebits = ! $this->isForeign($bill) && $bill->status === 'posted' && ! $bill->isFullyPaid()
            ? $balanceService->candidates($bill->supplier)
            : collect();
        $supplierLedgerBalance = $balanceService->ledgerBalance($bill->supplier);

        return view('user.bills.show', compact('bill', 'template', 'linkableVouchers', 'bankAccounts', 'supplierDebits', 'supplierLedgerBalance'));
    }

    public function downloadPdf(Bill $bill, MpdfRenderer $renderer)
    {
        $bill->loadMissing('items', 'supplier');

        $doc = [
            'type_label' => __('Bill'),
            'type_label_ar' => 'فاتورة مشتريات',
            'number' => $bill->bill_number,
            'date_label' => __('Bill date'),
            'date' => $bill->bill_date,
            'date2_label' => __('Due date'),
            'date2_label_ar' => 'الاستحقاق',
            'date2' => $bill->due_date,
            'ref_no' => $bill->supplier_reference,
            'party_label' => __('Supplier'),
            'party_label_ar' => 'المورد',
            'party' => $bill->supplier,
            'lines' => $bill->items,
            'currency' => $bill->currency,
            'subtotal' => $bill->subtotal,
            'discount_total' => $bill->discount_total,
            'discount_percent' => $bill->discount_type === 'percentage' ? $bill->discount_value : null,
            'vat_total' => $bill->vat_total,
            'total' => $bill->total,
            'extra_rows' => array_values(array_filter([
                $bill->currency !== $bill->company->currency ? [
                    'label' => __(':currency equivalent (rate :rate)', ['currency' => $bill->company->currency, 'rate' => rtrim(rtrim(number_format($bill->exchange_rate, 6), '0'), '.')]),
                    'value' => round($bill->total * $bill->exchange_rate, 2),
                    'currency' => $bill->company->currency,
                ] : null,
                ['label' => __('Paid'), 'value' => $bill->amount_paid],
                Money::balanceRow($bill->balanceDue()),
            ])),
            'notes' => $bill->notes,
        ];

        $pdf = $renderer->render('documents.print.pdf', [
            'doc' => $doc,
            'company' => $bill->company,
            'template' => $bill->company->defaultTemplateFor('bill'),
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$bill->bill_number.'.pdf"',
        ]);
    }

    public function post(Bill $bill, LedgerPostingService $ledger)
    {
        if ($bill->status === 'draft' && $blocked = $this->blockedByMissingCostCentre($bill)) {
            return $blocked;
        }

        $status = __('Bill posted.');

        if ($bill->status === 'draft') {
            $status = $this->postOrQueueForApproval($bill, $ledger);
        }

        return back()->with('status', $status);
    }

    /**
     * "add more... required-on-expenses toggle" — a company can require
     * every posted bill to carry a cost centre tag (set from the Cost
     * Centers page's own "Cost Center Links" section). Off by default,
     * so a company that never visits Cost Center settings is unaffected.
     */
    private function blockedByMissingCostCentre(Bill $bill): ?RedirectResponse
    {
        if (! $bill->company->cost_center_required_on_expenses) {
            return null;
        }

        if (CostCenterLink::where('company_id', $bill->company_id)->where('entity_type', 'bill')->where('entity_id', $bill->id)->exists()) {
            return null;
        }

        return back()->withErrors(['bill' => __('This company requires a cost center on every bill before it can be posted — tag it from the Cost Centers page first.')]);
    }

    /**
     * Audit finding CASH-06 — mirrors the Expense/PO/manual-journal
     * approval-threshold pattern. A bill at or above the threshold is
     * routed to 'pending_approval' instead of actually posting (no GL
     * entry, no stock receipt) — only approvePending() ever calls
     * postAndReceiveStock() for one. Returns the flash message, since the
     * caller's wording differs by entry point (create-and-post vs. the
     * standalone Post button).
     */
    private function postOrQueueForApproval(Bill $bill, LedgerPostingService $ledger): string
    {
        $company = Auth::user()->company;

        // A configured approval chain for bills takes over from the flat threshold.
        $chain = app(\App\Services\ApprovalChainService::class);

        if ($chain->isConfigured('bill')) {
            $steps = $chain->applicableSteps('bill', (float) $bill->total);

            if ($steps->isNotEmpty()) {
                $bill->update(['status' => 'pending_approval']);
                $chain->start($bill, $steps);
                $chain->notifyStepApprovers($chain->currentStep($bill), fn (\App\Models\User $user) => $user->notify(new \App\Notifications\GenericNotification(
                    category: 'approvals',
                    title: __('Bill awaiting your approval'),
                    body: __(':number — :amount :currency', ['number' => $bill->bill_number, 'amount' => number_format((float) $bill->total, 2), 'currency' => $company->currency]),
                    url: route('app.bills.show', $bill),
                    icon: 'purchases',
                )));
                AuditLog::record('bill.create_pending', $bill, __('Submitted bill :number for approval (total :total)', ['number' => $bill->bill_number, 'total' => $bill->total]));

                return __('This bill is :total — it has been submitted for approval instead of posted.', ['total' => $bill->total]);
            }
        } elseif ($company->billRequiresApproval((float) $bill->total)) {
            $bill->update(['status' => 'pending_approval']);
            AuditLog::record('bill.create_pending', $bill, __('Submitted bill :number for approval (total :total)', ['number' => $bill->bill_number, 'total' => $bill->total]));

            return __('This bill is :total, at or above your approval threshold — it has been submitted for approval instead of posted.', ['total' => $bill->total]);
        }

        $this->postAndReceiveStock($bill, $ledger);
        AuditLog::record('bill.post', $bill, __('Posted bill :number', ['number' => $bill->bill_number]));

        return trim(__('Bill created and posted.').' '.($bill->supplier->creditLimitWarning() ?? ''));
    }

    public function approvePending(Bill $bill, LedgerPostingService $ledger)
    {
        // Same threshold-approval permission gate as
        // PaymentVoucherController::approvePending() — see that method's
        // comment for why.
        $chain = app(\App\Services\ApprovalChainService::class);
        $currentStep = $bill->status === 'pending_approval' ? $chain->currentStep($bill) : null;

        if ($currentStep) {
            // Chain steps are decided by the step's role (or the owner).
            abort_unless($chain->canActOn($currentStep, Auth::user()), 403);
        } else {
            abort_unless(Auth::user()->hasPermission('approvals'), 403);
        }

        abort_unless($bill->status === 'pending_approval', 404);

        // Audit finding SEC-06: the preparer of this bill must not also be
        // its approver — see EnforcesApprovalSeparation.
        if ($this->approvalBlockedBySelfApproval($bill->created_by, $bill->company_id)) {
            return back()->withErrors(['approve' => __('You submitted this bill — it must be approved by a different user.')]);
        }

        if ($currentStep && ! $chain->approveStep($currentStep, Auth::user())) {
            $chain->notifyStepApprovers($chain->currentStep($bill), fn (\App\Models\User $user) => $user->notify(new \App\Notifications\GenericNotification(
                category: 'approvals',
                title: __('Bill awaiting your approval'),
                body: __(':number — :amount :currency', ['number' => $bill->bill_number, 'amount' => number_format((float) $bill->total, 2), 'currency' => $bill->company->currency]),
                url: route('app.bills.show', $bill),
                icon: 'purchases',
            )));
            AuditLog::record('bill.approve_step', $bill, __('Approved step :n of bill :number', ['n' => $currentStep->step_number, 'number' => $bill->bill_number]));

            return back()->with('status', __('Approved — waiting on the next approver.'));
        }

        $this->postAndReceiveStock($bill, $ledger);
        $bill->update(['approved_by' => Auth::id(), 'approved_at' => now()]);

        AuditLog::record('bill.approve_pending', $bill, __('Approved and posted bill :number', ['number' => $bill->bill_number]));

        return back()->with('status', trim(__('Bill approved and posted.').' '.($bill->supplier->creditLimitWarning() ?? '')));
    }

    public function rejectPending(Request $request, Bill $bill)
    {
        $chain = app(\App\Services\ApprovalChainService::class);
        $currentStep = $bill->status === 'pending_approval' ? $chain->currentStep($bill) : null;

        if ($currentStep) {
            abort_unless($chain->canActOn($currentStep, Auth::user()), 403);
        } else {
            abort_unless(Auth::user()->hasPermission('approvals'), 403);
        }

        abort_unless($bill->status === 'pending_approval', 404);

        $data = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:1000']]);

        if ($currentStep) {
            $chain->rejectCurrent($bill, Auth::user(), $data['rejection_reason'] ?? null);
        }

        $bill->update([
            'status' => 'draft', 'approved_by' => Auth::id(), 'approved_at' => now(),
            'rejection_reason' => $data['rejection_reason'] ?? null,
        ]);

        AuditLog::record('bill.reject_pending', $bill, __('Rejected pending bill :number — returned to draft', ['number' => $bill->bill_number]));

        return back()->with('status', __('Bill rejected and returned to draft.'));
    }

    public function void(Bill $bill, LedgerPostingService $ledger, Request $request)
    {
        if ($bill->status === 'void') {
            return back();
        }

        // A purchase return already took its goods out of stock and out of
        // Inventory. Voiding the whole bill on top of that would take the same
        // goods out a second time (negative stock, negative Inventory) and
        // leave the return's payable entry standing with nothing to offset.
        if ($bill->purchaseReturns()->where('status', 'issued')->exists()) {
            return back()->withErrors(['bill' => __('This bill has issued purchase returns. Void them first, then void the bill.')]);
        }

        // Voiding reverses the purchase but not what was paid for it, which
        // would leave the supplier holding a debit that no bill explains.
        if ((float) $bill->amount_paid > 0.004 || $bill->billPayments()->exists()) {
            return back()->withErrors(['bill' => __('This bill has payments recorded against it. Void the payment vouchers first, then void the bill.')]);
        }

        $reason = \App\Support\VoidReason::resolve($request, $bill->company);

        // Voiding takes the received goods back out; if some were already sold
        // or used, that would drive stock below zero.
        if ($bill->stock_received && $bill->warehouse_id) {
            $bill->loadMissing('items.item');
            $needs = [];
            foreach ($bill->items as $line) {
                if ($line->item && $line->item->track_inventory) {
                    $needs[$line->item_id] = ($needs[$line->item_id] ?? 0) + $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);
                }
            }
            app(\App\Services\StockAvailability::class)->guardOut($bill->company, $needs, (int) $bill->warehouse_id);
        }

        DB::transaction(function () use ($bill, $ledger) {
            if ($bill->stock_received) {
                $this->applyStock($bill, -1);
                $bill->stock_received = false;
            }

            $bill->status = 'void';
            $bill->save();

            $ledger->reverse($bill->company, 'bill', $bill->id, __('Bill :number voided', ['number' => $bill->bill_number]));
        });

        AuditLog::record('bill.void', $bill, \App\Support\VoidReason::describe(__('Voided bill :number', ['number' => $bill->bill_number]), $reason), null, null, $reason ? ['reason' => $reason] : null);

        return back()->with('status', __('Bill voided.'));
    }

    private function isForeign(Bill $bill): bool
    {
        return $bill->currency !== $bill->company->currency;
    }

    /**
     * Pays a bill that is in a foreign currency. A payment voucher can't do
     * it — its amount is in the company currency — so the amount here is in
     * the bill's own currency and the rate is the one the money actually
     * moved at. Payables is relieved at the bill's booked rate, the bank is
     * credited at the payment rate, and the difference is the realized
     * exchange gain or loss (LedgerPostingService::postBillPayment()).
     */
    public function storePayment(Request $request, Bill $bill, LedgerPostingService $ledger)
    {
        $company = $bill->company;

        if (! $this->isForeign($bill)) {
            return back()->withErrors(['payment' => __('This bill is in your base currency — record its payment with a payment voucher.')]);
        }

        if ($bill->status !== 'posted') {
            return back()->withErrors(['payment' => __('A payment can only be recorded against a posted bill.')]);
        }

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:'.max($bill->balanceDue(), 0.01)],
            'exchange_rate' => ['required', 'numeric', 'min:0.000001'],
            'paid_at' => ['required', 'date'],
            'method' => ['nullable', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:255'],
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', $bill->company_id)],
        ]);

        // Money leaving the company is held to the same approval threshold a
        // payment voucher is; this route has no approval step of its own, so
        // only someone who could approve it may record it.
        $baseAmount = round((float) $data['amount'] * (float) $data['exchange_rate'], 2);
        if ($company->paymentVoucherRequiresApproval($baseAmount) && ! Auth::user()->hasPermission('approvals')) {
            return back()->withInput()->withErrors(['amount' => __('A payment of :amount is at or above your approval threshold. Ask someone with approval rights to record it.', ['amount' => Money::format($baseAmount)])]);
        }

        $overdrawn = false;

        DB::transaction(function () use ($bill, $data, $ledger, &$overdrawn) {
            // Re-read under a lock so two payments submitted together can't
            // both pass the balance check above and overpay the bill.
            $locked = Bill::whereKey($bill->id)->lockForUpdate()->first();

            if ((float) $data['amount'] > max($locked->balanceDue(), 0.0) + 0.01) {
                $overdrawn = true;

                return;
            }

            $payment = $locked->billPayments()->create($data);
            $locked->amount_paid = $locked->billPayments()->sum('amount');
            $locked->save();
            $ledger->postBillPayment($payment);

            $bill->setRawAttributes($locked->getAttributes());
        });

        if ($overdrawn) {
            return back()->withInput()->withErrors(['amount' => __('This amount is more than the bill\'s current balance due — another payment may have just been recorded against it. Check the balance and try again.')]);
        }

        AuditLog::record('bill.payment_record', $bill, __('Recorded a payment of :amount :currency on bill :number (rate :rate)', [
            'amount' => number_format((float) $data['amount'], 2), 'currency' => $bill->currency, 'number' => $bill->bill_number, 'rate' => $data['exchange_rate'],
        ]));

        return back()->with('status', __('Payment recorded.'));
    }

    /** Removes a payment made straight against a foreign-currency bill, reversing its entry. */
    public function destroyPayment(Bill $bill, \App\Models\BillPayment $payment, LedgerPostingService $ledger)
    {
        abort_unless($payment->bill_id === $bill->id, 404);

        // A payment that came from a payment voucher is undone by voiding that voucher.
        if ($payment->paymentVoucher()->exists() || \App\Models\BillPaymentAllocation::where('bill_payment_id', $payment->id)->exists()) {
            return back()->withErrors(['payment' => __('This payment came from a payment voucher — void the voucher to undo it.')]);
        }

        DB::transaction(function () use ($bill, $payment, $ledger) {
            $ledger->deletePosting($bill->company, 'bill_payment', $payment->id);
            $payment->delete();
            $bill->amount_paid = $bill->billPayments()->sum('amount');
            $bill->save();
        });

        AuditLog::record('bill.payment_delete', $bill, __('Deleted a payment of :amount :currency on bill :number', [
            'amount' => number_format((float) $payment->amount, 2), 'currency' => $bill->currency, 'number' => $bill->bill_number,
        ]));

        return back()->with('status', __('Payment deleted.'));
    }

    /**
     * "Apply supplier balance": settles this bill against a debit that is already
     * on the supplier's own ledger account — a prepayment recorded as a manual
     * journal entry before the bill arrived. Posts nothing: that debit and this
     * bill's credit are on the same account, so they already net in the ledger.
     * It records a payment on the bill that points back at the journal line, so
     * the bill stops showing as unpaid and the same debit cannot be used twice.
     *
     * Each row of $request->journal_lines is keyed by journal line id, e.g.
     * journal_lines[123][amount]; presence in the array is the selection signal.
     */
    public function applySupplierBalance(Request $request, Bill $bill, SupplierBalanceService $service)
    {
        $request->validate([
            'journal_lines' => ['required', 'array', 'min:1'],
            'journal_lines.*.amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
        ], [
            'journal_lines.required' => __('Select at least one journal debit to apply.'),
        ]);

        $amounts = collect($request->input('journal_lines'))->map(fn ($row) => $row['amount'] ?? 0)->all();

        try {
            $result = $service->apply($bill, $amounts, $request->user()->id);
        } catch (\DomainException $e) {
            return back()->withErrors(['journal_lines' => $e->getMessage()]);
        }

        AuditLog::record('bill.apply_supplier_balance', $bill, __('Applied :amount of the supplier balance to bill :number', [
            'amount' => number_format($result['total'], 2), 'number' => $bill->bill_number,
        ]));

        return back()->with('status', __('Applied :amount of :supplier\'s balance to this bill — no ledger entry was posted, because the debit is already on the supplier\'s account.', [
            'amount' => Money::format($result['total']), 'supplier' => $bill->supplier->name,
        ]));
    }

    /**
     * "Add a 'Link Existing Payment' button on the Bill page. This must
     * allow selecting unallocated Payment Vouchers and linking them to
     * the Bill without duplicating General Ledger entries" — its own GL
     * posting already happened when the voucher was first created, so
     * only a BillPayment (which the bill's own amount_paid/balanceDue()
     * already read from) and the tracking BillPaymentAllocation row are
     * created here — never a second journal entry.
     *
     * Each row of $request->payments is keyed by voucher id, e.g.
     * payments[123][amount] — the view only submits a row for a voucher
     * the user actually checked (see bills/show.blade.php's own note on
     * why the checkbox itself carries no form field), so presence in
     * this array is the selection signal; a user-entered partial amount
     * leaves the rest of that same voucher available to link to a
     * different bill later. Re-scoped to this bill's own supplier and
     * re-capped to what's actually still unallocated on each voucher
     * (never trusting the amount the browser sent) in case either
     * changed since the page was loaded.
     */
    public function linkPayment(Request $request, Bill $bill, LedgerPostingService $ledger)
    {
        // A voucher's amount is in the company currency while a foreign
        // bill's balance is in its own, so linking one would settle the bill
        // by the wrong value (100 SAR clearing a 100 USD bill). Those bills
        // are paid with Record payment, which takes the rate it was paid at.
        if ($this->isForeign($bill)) {
            return back()->withErrors(['payments' => __('This bill is in :currency, so a payment voucher cannot be linked to it. Use Record payment on the bill instead, which takes the exchange rate the payment was made at.', ['currency' => $bill->currency])]);
        }

        $data = $request->validate([
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
        ]);

        $ids = array_keys($data['payments']);
        $vouchers = PaymentVoucher::whereIn('id', $ids)
            ->where('status', 'issued')
            ->whereNull('bill_id')
            ->where('supplier_id', $bill->supplier_id)
            ->withSum('billPaymentAllocations as allocated_amount', 'amount')
            ->get()
            ->keyBy('id');

        // Only the still-linkable ones count toward the balance check —
        // one already fully allocated elsewhere by a race with another
        // tab (or one that quietly belongs to a different supplier) is
        // silently dropped from the batch rather than failing it
        // outright.
        $toLink = collect($ids)
            ->map(function ($id) use ($vouchers, $data) {
                $voucher = $vouchers->get($id);
                if (! $voucher) {
                    return null;
                }

                $remaining = round((float) $voucher->amount - (float) ($voucher->allocated_amount ?? 0) - $voucher->advanceRefunded(), 2);
                if ($remaining <= 0.004) {
                    return null;
                }

                $amount = round(min((float) $data['payments'][$id]['amount'], $remaining), 2);
                if ($amount <= 0.004) {
                    return null;
                }

                return ['voucher' => $voucher, 'amount' => $amount];
            })
            ->filter()
            ->values();

        if ($toLink->isEmpty()) {
            return back()->withErrors(['payments' => __('The selected payment(s) are no longer available to link — they may already be fully allocated elsewhere.')]);
        }

        $total = round((float) $toLink->sum('amount'), 2);

        if ($total > $bill->balanceDue() + 0.01) {
            return back()->withErrors(['payments' => __('These payments total :total, more than the :balance still due on this bill. Reduce one of the amounts and try again.', [
                'total' => Money::format($total), 'balance' => Money::format($bill->balanceDue()),
            ])]);
        }

        DB::transaction(function () use ($bill, $toLink, $ledger) {
            foreach ($toLink as $row) {
                ['voucher' => $voucher, 'amount' => $amount] = $row;

                $payment = $bill->billPayments()->create([
                    'amount' => $amount,
                    'paid_at' => $voucher->date,
                    'method' => $voucher->method,
                    'reference' => $voucher->reference ?: $voucher->voucher_number,
                ]);

                // The voucher's own cash movement already posted — often
                // to Operating Expenses or some other stand-in, since it
                // had no bill to resolve a real payable account from yet
                // (see LedgerPostingService::paymentVoucherCounterpart()).
                // Without this, this bill's own Accounts Payable accrual
                // is never actually relieved on the ledger even though
                // it now shows as paid here.
                $ledger->postBillPaymentLinkCorrection($bill, $voucher, $payment, $amount);

                $bill->paymentAllocations()->create([
                    'payment_voucher_id' => $voucher->id,
                    'bill_payment_id' => $payment->id,
                    'created_by' => Auth::id(),
                    'amount' => $amount,
                ]);
            }

            $bill->amount_paid = $bill->billPayments()->sum('amount');
            $bill->save();
        });

        AuditLog::record('bill.link_payment', $bill, __('Linked :count existing payment(s) totaling :amount to bill :number', [
            'count' => $toLink->count(), 'amount' => Money::format($total), 'number' => $bill->bill_number,
        ]));

        return back()->with('status', __(':count payment(s) linked. :balance still due.', ['count' => $toLink->count(), 'balance' => Money::format($bill->fresh()->balanceDue())]));
    }

    /**
     * Commercial audit finding: posting a bill capitalized cost to the
     * ledger but never touched physical stock — the only way ItemStock
     * ever increased was a disconnected manual Stock Adjustment. Status
     * flip, ledger posting, and the stock receipt now happen in one
     * transaction, matching how InvoiceController::doSend() deducts stock
     * alongside posting revenue — if any step throws, none of them stick.
     */
    private function postAndReceiveStock(Bill $bill, LedgerPostingService $ledger): void
    {
        DB::transaction(function () use ($bill, $ledger) {
            $bill->update(['status' => 'posted']);
            $ledger->postBillPosted($bill);

            if ($bill->warehouse_id && ! $bill->stock_received) {
                $this->applyStock($bill, 1);
                $bill->update(['stock_received' => true]);
            }
        });
    }

    private function applyStock(Bill $bill, int $direction): void
    {
        $bill->loadMissing('items.item');

        foreach ($bill->items as $line) {
            if (! $line->item || ! $line->item->track_inventory) {
                continue;
            }

            $stock = ItemStock::firstOrCreate(
                ['item_id' => $line->item_id, 'warehouse_id' => $bill->warehouse_id],
                ['quantity' => 0]
            );

            $baseQuantity = $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);

            // Weighted-average costing: blend this receipt's cost into the
            // item's purchase price BEFORE adding the stock, weighting by
            // what was already on hand across all warehouses. (Voiding a
            // bill reverses the quantity only — an average is not unwound.)
            if ($direction === 1 && $bill->company->inventory_costing_method === 'weighted_average' && $baseQuantity > 0) {
                $onHand = max(0.0, (float) ItemStock::where('item_id', $line->item_id)->sum('quantity'));
                $receivedCost = (float) $line->quantity * (float) $line->unit_price;
                $oldValue = $onHand * (float) ($line->item->purchase_price ?? 0);
                \App\Support\ChangeLog::without(fn () => $line->item->update(['purchase_price' => round(($oldValue + $receivedCost) / ($onHand + $baseQuantity), 2)]));
            }

            if ($direction === 1 && \App\Services\Inventory\FifoCosting::enabled($bill->company)) {
                app(\App\Services\Inventory\FifoCosting::class)->receive($bill, $line, $line->item, $baseQuantity);
            }

            $stock->increment('quantity', $baseQuantity * $direction);
        }

        if ($direction === -1) {
            app(\App\Services\Inventory\FifoCosting::class)->voidReceipt($bill);
        }
    }

    public function storeAttachment(Request $request, Bill $bill)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($bill->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');

        $bill->attachments()->create([
            'company_id' => $bill->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('bill-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(Bill $bill, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === Bill::class && $attachment->attachable_id === $bill->id, 404);

        if ($bill->status === 'posted' && RecordRetentionPolicy::isWithinRetentionWindow($bill->bill_date)) {
            return back()->withErrors(['attachment' => __('This bill is within the :years-year record retention period required by Saudi VAT law — its attachments cannot be removed.', ['years' => RecordRetentionPolicy::RETENTION_YEARS])]);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }

    private function syncItems(Bill $bill, array $items): void
    {
        foreach ($items as $sort => $row) {
            // See InvoiceController::syncItems — freezes the item's Arabic
            // name/description so later product edits don't rewrite this
            // bill's historical display.
            $item = ! empty($row['item_id']) ? Item::find($row['item_id']) : null;

            $line = new BillItem([
                'bill_id' => $bill->id,
                'item_id' => $row['item_id'] ?? null,
                'unit_id' => $row['unit_id'] ?? null,
                'account_id' => $row['account_id'] ?? null,
                'description' => $row['description'],
                'name_ar' => $item?->name_ar,
                'item_description' => $item?->description,
                'quantity' => $row['quantity'],
                'unit_price' => $row['unit_price'],
                'vat_rate' => $row['vat_rate'] ?? TaxRate::defaultRate($bill->company_id),
                'sort_order' => $sort,
            ]);
            $line->recalculate();
            $line->save();
        }
    }

    /**
     * Opt-in (companies.duplicate_bill_guard): the same supplier reference
     * already on a non-void bill for this supplier is usually the same
     * invoice entered twice. "Save anyway" lets a genuine repeat through.
     */
    private function duplicateOf(array $data, Request $request): ?Bill
    {
        $company = Auth::user()->company;
        $ref = trim((string) ($data['supplier_reference'] ?? ''));

        if (! $company->duplicate_bill_guard || $ref === '' || $request->boolean('confirm_duplicate')) {
            return null;
        }

        return Bill::where('supplier_id', $data['supplier_id'])
            ->where('status', '!=', 'void')
            ->whereRaw('LOWER(TRIM(supplier_reference)) = ?', [mb_strtolower($ref)])
            ->first();
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'cost_center_id' => \App\Support\CostCentreChoice::rule($companyId),
            'warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'wht_rate_id' => ['nullable', Rule::exists('wht_rates', 'id')->where('company_id', $companyId)],
            'reverse_charge' => ['nullable', 'boolean'],
            'supplier_reference' => ['nullable', 'string', 'max:255'],
            'bill_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:bill_date'],
            'currency' => ['nullable', 'string', Rule::in(Currencies::codes())],
            'exchange_rate' => ['nullable', 'numeric', 'min:0.000001'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.unit_id' => ['nullable', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'items.*.account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
    }
}
