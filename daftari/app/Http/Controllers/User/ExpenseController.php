<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankStatementLine;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\MachineryAsset;
use App\Models\MachineryHireInContract;
use App\Models\Project;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Accounting\LedgerPostingService;
use App\Services\ApprovalChainService;
use App\Services\MpdfRenderer;
use App\Services\ReceiptOcrService;
use App\Support\RecordRetentionPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ExpenseController extends Controller
{
    use EnforcesStorageQuota, ResolvesPerPage;

    public function index(Request $request)
    {
        $expenses = \App\Support\ListSearch::apply(Expense::with('category', 'bankAccount', 'employee', 'account')->orderByDesc('expense_date'), $request->query('search'), ['expense_number', 'description', 'reference'])->paginate($this->resolvePerPage($request))->withQueryString();
        $categories = ExpenseCategory::orderBy('name')->get();
        $glAccounts = Account::where('is_active', true)->orderBy('code')->get();

        return view('user.expenses.index', compact('expenses', 'categories', 'glAccounts'));
    }

    /**
     * "how can i get it's voucher to record it as pdf or in hard form" —
     * a printable voucher for this expense, reusing the same look as
     * Payment/Receipt Vouchers. Deliberately does NOT create a
     * PaymentVoucher record: the expense has already posted straight to
     * the ledger itself (see LedgerPostingService::postExpense()), so a
     * second real voucher document here would risk double-posting the
     * same amount. This is read-only — nothing is recorded by viewing it.
     */
    public function downloadPdf(Expense $expense, MpdfRenderer $renderer)
    {
        $expense->loadMissing('category', 'bankAccount', 'employee', 'project');

        $pdf = $renderer->render('documents.print.expense-voucher-pdf', [
            'expense' => $expense,
            'company' => $expense->company,
            'template' => $expense->company->defaultTemplateFor('payment_voucher'),
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="EXP-'.str_pad((string) $expense->id, 5, '0', STR_PAD_LEFT).'.pdf"',
        ]);
    }

    /**
     * "we can not directly import or add those transaction directly to
     * our system if that transaction is not registered in our system" —
     * the one unmatched reconciliation line a bank statement shows up
     * with but no Expense/Income is behind yet. Coming from there,
     * bank_statement_line_id carries the line to auto-match once this
     * expense actually posts (see store()); amount/date/description
     * prefill the form with exactly what the bank statement already
     * says, rather than the user retyping it.
     */
    public function create(Request $request, ReceiptOcrService $ocr)
    {
        $fromReconciliation = $request->filled('bank_statement_line_id');
        $source = $request->filled('duplicate') ? Expense::find($request->query('duplicate')) : null;

        return view('user.expenses.form', [
            'expense' => $source ? new Expense([
                'expense_category_id' => $source->expense_category_id, 'project_id' => $source->project_id, 'cost_center_id' => $source->cost_center_id,
                'machinery_asset_id' => $source->machinery_asset_id, 'bank_account_id' => $source->bank_account_id,
                'employee_id' => $source->employee_id, 'paid_by_owner' => $source->paid_by_owner, 'account_id' => $source->account_id,
                'vendor_name' => $source->vendor_name, 'description' => $source->description,
                'gross_amount' => $source->gross_amount, 'tax_category' => $source->tax_category,
            ]) : new Expense([
                'project_id' => $request->integer('project_id') ?: null,
                'machinery_hire_in_contract_id' => $request->integer('machinery_hire_in_contract_id') ?: null,
                'bank_account_id' => $request->integer('bank_account_id') ?: null,
                'expense_date' => $fromReconciliation ? $request->query('date') : null,
                'gross_amount' => $fromReconciliation ? abs((float) $request->query('amount')) : null,
                'description' => $fromReconciliation ? $request->query('description') : null,
                'vendor_name' => $fromReconciliation ? $request->query('description') : null,
            ]),
            'bankStatementLineId' => $fromReconciliation ? $request->integer('bank_statement_line_id') : null,
            'bankReconciliationId' => $fromReconciliation ? $request->integer('reconciliation_id') : null,
            'categories' => ExpenseCategory::orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'machinery' => MachineryAsset::orderBy('name')->get(),
            'hireInContracts' => MachineryHireInContract::where('status', 'active')->orderBy('contract_number')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'employees' => Employee::where('status', 'active')->orderBy('full_name')->get(),
            'glAccounts' => Account::where('is_active', true)->orderBy('code')->get(),
            'ocrConfigured' => $ocr->isConfigured(),
        ]);
    }

    /**
     * "Scan a receipt" on the expense form — an optional assist, called
     * via fetch() before the real form submission, never required. Scoped
     * to image files only (a photographed/scanned receipt); a PDF receipt
     * isn't handled here — BankStatementPdfParser is a different, text-
     * layout-based reader built for bank statements, not a vision model.
     */
    public function scanReceipt(Request $request, ReceiptOcrService $ocr)
    {
        $request->validate(['file' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240']]);

        return response()->json($ocr->scan($request->file('file')));
    }

    public function store(Request $request, LedgerPostingService $ledger)
    {
        $data = $this->validated($request);
        $data = $this->withComputedAmounts($data);
        $data['created_by'] = Auth::id();

        $company = Auth::user()->company;
        $chain = app(ApprovalChainService::class);
        $amount = (float) $data['gross_amount'];

        // A configured chain fully replaces the flat threshold for this
        // document type (see ApprovalChainService); with no chain
        // configured at all, expenseRequiresApproval() behaves exactly
        // as before.
        $chainSteps = $chain->isConfigured('expense') ? $chain->applicableSteps('expense', $amount) : null;
        $requiresApproval = $chainSteps !== null ? $chainSteps->isNotEmpty() : $company->expenseRequiresApproval($amount);
        $data['status'] = $requiresApproval ? 'pending_approval' : 'approved';

        $splitRows = $data['_splits'] ?? [];
        unset($data['_splits']);

        $expense = DB::transaction(function () use ($data, $splitRows, $requiresApproval, $ledger, $chain, $chainSteps) {
            $expense = Expense::create($data);
            $this->syncSplits($expense, $splitRows);

            if ($chainSteps !== null && $chainSteps->isNotEmpty()) {
                $chain->start($expense, $chainSteps);
            }

            if (! $requiresApproval) {
                $ledger->postExpense($expense);
            }

            return $expense;
        });

        if ($warning = $expense->category?->monthlyLimitWarning($expense->expense_date)) {
            session()->flash('warning', $warning);
        }

        $bankStatementLineId = $request->integer('bank_statement_line_id') ?: null;
        $reconciliationLine = $bankStatementLineId ? BankStatementLine::find($bankStatementLineId) : null;

        if ($requiresApproval) {
            if ($chainSteps !== null && $chainSteps->isNotEmpty()) {
                $chain->notifyStepApprovers($chain->currentStep($expense), fn (User $user) => $user->notify(new GenericNotification(
                    category: 'approvals',
                    title: __('Expense awaiting your approval'),
                    body: __(':amount :currency from :vendor', ['amount' => number_format($expense->gross_amount, 2), 'currency' => $expense->company->currency, 'vendor' => $expense->vendor_name ?: __('Unknown vendor')]),
                    url: route('app.expenses.index'),
                    icon: 'purchases',
                )));
            } else {
                $this->notifyApprovers($expense);
            }

            if ($reconciliationLine) {
                return redirect()->route('app.bank-reconciliations.show', $reconciliationLine->bank_reconciliation_id)
                    ->with('status', __('Expense submitted for approval — it will be matchable here once approved and posted.'));
            }

            return redirect()->route('app.expenses.index')->with('status', __('Expense submitted for approval.'));
        }

        if ($reconciliationLine && ! $reconciliationLine->isMatched() && $reconciliationLine->reconciliation->status === 'in_progress') {
            $reconciliationLine->update(['matched_type' => 'expense', 'matched_id' => $expense->id]);

            return redirect()->route('app.bank-reconciliations.show', $reconciliationLine->bank_reconciliation_id)
                ->with('status', __('Expense recorded and matched to the statement line.'));
        }

        return redirect()->route('app.expenses.index')->with('status', __('Expense recorded.'));
    }

    public function edit(Expense $expense)
    {
        $employees = Employee::where('status', 'active')->orderBy('full_name')->get();

        // This expense's own employee may have since left — keep them
        // selectable on the edit form even though they're excluded above,
        // mirroring the same treatment ReceiptVoucherController::edit()
        // already gives a voucher's own inactive employee.
        if ($expense->employee_id && ! $employees->contains('id', $expense->employee_id)) {
            $employees = $employees->push($expense->employee)->sortBy('full_name')->values();
        }

        return view('user.expenses.form', [
            'expense' => $expense,
            'categories' => ExpenseCategory::orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'machinery' => MachineryAsset::orderBy('name')->get(),
            'hireInContracts' => MachineryHireInContract::where('status', 'active')->orderBy('contract_number')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'employees' => $employees,
            'glAccounts' => Account::where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    public function update(Request $request, Expense $expense, LedgerPostingService $ledger)
    {
        $data = $this->validated($request);
        $data = $this->withComputedAmounts($data);

        if (\App\Support\ReconciledGuard::changed($expense, $data, ['gross_amount', 'expense_date', 'bank_account_id']) && ($reconciled = \App\Support\ReconciledGuard::error('expense', $expense->id))) {
            return back()->withErrors(['expense' => $reconciled])->withInput();
        }

        // A backfilled expense (see ManualJournalEntryExpenseBackfillSeeder)
        // has no posting of its own under source_type 'expense' at all —
        // its real entry is the manual journal entry it mirrors, keyed
        // under 'manual' instead. Reposting it here would silently create
        // a brand-new, duplicate GL entry alongside that original one.
        $wasPosted = $expense->status === 'approved' && ! $expense->linked_journal_entry_id;
        $old = ['gross_amount' => $expense->gross_amount, 'tax_category' => $expense->tax_category, 'expense_date' => $expense->expense_date?->toDateString()];

        $splitRows = $data['_splits'] ?? [];
        unset($data['_splits']);

        DB::transaction(function () use ($expense, $data, $splitRows, $ledger, $wasPosted) {
            $expense->update($data);
            $this->syncSplits($expense, $splitRows);

            // Still awaiting approval — nothing was ever posted, so there's
            // nothing to repost either; the approve action does that once.
            // The ledger keys a posting by (source_type, source_id), so an
            // in-place correction has to clear the old entry before the
            // corrected one can be posted under the same key — unlike a
            // void/cancel, there is no way to keep the original entry
            // alongside a reversal here. AuditLog is the durable record of
            // what changed.
            if ($wasPosted) {
                $ledger->deletePosting($expense->company, 'expense', $expense->id);
                $ledger->postExpense($expense);
            }
        });

        if ($warning = $expense->fresh()->category?->monthlyLimitWarning($expense->fresh()->expense_date)) {
            session()->flash('warning', $warning);
        }

        AuditLog::record(
            'expense.update',
            $expense,
            __('Updated expense of :amount :currency:reposted', [
                'amount' => number_format($expense->gross_amount, 2),
                'currency' => $expense->company->currency,
                'reposted' => $wasPosted ? __(' (ledger entry reversed and reposted)') : '',
            ]),
            old: $old,
            new: ['gross_amount' => $expense->gross_amount, 'tax_category' => $expense->tax_category, 'expense_date' => $expense->expense_date?->toDateString()],
        );

        return redirect()->route('app.expenses.index')->with('status', __('Expense updated.'));
    }

    /**
     * "add features that enhance or helps user to record entries in a
     * better way" (Accounting Module Audit, bulk recoding) — change the
     * expense account and/or category on several expenses at once
     * instead of opening and resaving each one. Reuses update()'s own
     * delete-posting-then-repost pattern for an already-approved
     * (posted) expense, looped per row inside its own transaction; a
     * still-pending expense is simply updated since nothing was ever
     * posted for it. Rejected and backfilled expenses (see update()'s
     * own comment on $wasPosted) are excluded up front — recoding either
     * would do nothing useful or risk a duplicate GL entry. A row whose
     * date falls inside a locked period is skipped rather than aborting
     * the whole batch, same as bulkVoid() on Bills.
     */
    public function bulkRecode(Request $request, LedgerPostingService $ledger)
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'expense_category_id' => ['nullable', Rule::exists('expense_categories', 'id')->where('company_id', $companyId)],
        ]);

        $fields = array_filter([
            'account_id' => $data['account_id'] ?? null,
            'expense_category_id' => $data['expense_category_id'] ?? null,
        ], fn ($value) => $value !== null);

        if (empty($fields)) {
            return back()->withErrors(['recode' => __('Choose a new expense account or category first.')]);
        }

        $expenses = Expense::whereIn('id', $data['ids'])
            ->whereIn('status', ['pending_approval', 'approved'])
            ->whereNull('linked_journal_entry_id')
            ->whereDoesntHave('splits')
            ->get();

        $recoded = 0;
        $locked = 0;

        foreach ($expenses as $expense) {
            $wasPosted = $expense->status === 'approved';
            $old = ['account_id' => $expense->account_id, 'expense_category_id' => $expense->expense_category_id];

            try {
                DB::transaction(function () use ($expense, $fields, $ledger, $wasPosted) {
                    $expense->update($fields);

                    if ($wasPosted) {
                        $ledger->deletePosting($expense->company, 'expense', $expense->id);
                        $ledger->postExpense($expense->fresh());
                    }
                });
            } catch (PeriodLockedException) {
                $locked++;

                continue;
            }

            AuditLog::record('expense.bulk_recode', $expense, __('Recoded via bulk action'), old: $old, new: $fields);
            $recoded++;
        }

        $notEligible = count($data['ids']) - $expenses->count();

        $message = __(':count expense(s) recoded.', ['count' => $recoded]);
        if ($locked > 0) {
            $message .= ' '.__(':count skipped — inside a locked period.', ['count' => $locked]);
        }
        if ($notEligible > 0) {
            $message .= ' '.__(':count skipped — rejected or not eligible for recoding.', ['count' => $notEligible]);
        }

        return back()->with('status', $message);
    }

    public function destroy(Expense $expense, LedgerPostingService $ledger)
    {
        $wasPosted = $expense->status === 'approved';

        // Compliance gap found while auditing ZATCA record-keeping: a
        // posted expense (real ledger impact, part of the books) had no
        // age check at all — only drafts/pending ones (never posted,
        // never really "in the books") stay freely deletable, matching
        // Expense::$wasPosted's own distinction above.
        if ($wasPosted && RecordRetentionPolicy::isWithinRetentionWindow($expense->expense_date)) {
            return back()->withErrors(['expense' => __('This expense is within the :years-year record retention period required by Saudi VAT law and cannot be deleted.', ['years' => RecordRetentionPolicy::RETENTION_YEARS])]);
        }

        $amount = $expense->gross_amount;
        $currency = $expense->company->currency;

        if ($reconciled = \App\Support\ReconciledGuard::error('expense', $expense->id)) {
            return back()->withErrors(['expense' => $reconciled]);
        }

        \App\Support\ReconciledGuard::release('expense', $expense->id);

        DB::transaction(function () use ($expense, $ledger, $wasPosted) {
            if ($wasPosted) {
                $ledger->reverse($expense->company, 'expense', $expense->id, __('Expense deleted'));
            }

            $expense->delete();
        });

        AuditLog::record(
            'expense.delete',
            null,
            __('Deleted expense #:id of :amount :currency:reversed', [
                'id' => $expense->id,
                'amount' => number_format($amount, 2),
                'currency' => $currency,
                'reversed' => $wasPosted ? __(' (ledger entry reversed)') : '',
            ]),
        );

        return redirect()->route('app.expenses.index')->with('status', __('Expense deleted.'));
    }

    public function storeAttachment(Request $request, Expense $expense)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($expense->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');
        $expense->attachments()->create([
            'company_id' => $expense->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('expense-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(Expense $expense, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === Expense::class && $attachment->attachable_id === $expense->id, 404);

        // Same audit-retention protection as deleting the expense itself
        // (see destroy() above) — a posted expense's supporting document
        // shouldn't be removable during the retention window it exists
        // to satisfy just because the expense record itself stays put.
        if ($expense->status === 'approved' && RecordRetentionPolicy::isWithinRetentionWindow($expense->expense_date)) {
            return back()->withErrors(['attachment' => __('This expense is within the :years-year record retention period required by Saudi VAT law — its attachments cannot be removed.', ['years' => RecordRetentionPolicy::RETENTION_YEARS])]);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }

    public function approve(Expense $expense, LedgerPostingService $ledger)
    {
        $chain = app(ApprovalChainService::class);
        $currentStep = $expense->status === 'pending_approval' ? $chain->currentStep($expense) : null;

        if ($currentStep) {
            abort_unless($chain->canActOn($currentStep, Auth::user()), 403);
        } else {
            abort_unless(Auth::user()->hasPermission('approvals'), 403);
        }

        abort_unless($expense->status === 'pending_approval', 404);

        if ($currentStep && ! $chain->approveStep($currentStep, Auth::user())) {
            $chain->notifyStepApprovers($chain->currentStep($expense), fn (User $user) => $user->notify(new GenericNotification(
                category: 'approvals',
                title: __('Expense awaiting your approval'),
                body: __(':amount :currency from :vendor', ['amount' => number_format($expense->gross_amount, 2), 'currency' => $expense->company->currency, 'vendor' => $expense->vendor_name ?: __('Unknown vendor')]),
                url: route('app.expenses.index'),
                icon: 'purchases',
            )));

            return back()->with('status', __('Approved — waiting on the next approver.'));
        }

        DB::transaction(function () use ($expense, $ledger) {
            $expense->update(['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => now()]);
            $ledger->postExpense($expense);
        });

        AuditLog::record('expense.approve', $expense, __('Approved expense of :amount :currency', ['amount' => number_format($expense->gross_amount, 2), 'currency' => $expense->company->currency]));

        return back()->with('status', __('Expense approved and posted.'));
    }

    public function reject(Request $request, Expense $expense)
    {
        $chain = app(ApprovalChainService::class);
        $currentStep = $expense->status === 'pending_approval' ? $chain->currentStep($expense) : null;

        if ($currentStep) {
            abort_unless($chain->canActOn($currentStep, Auth::user()), 403);
        } else {
            abort_unless(Auth::user()->hasPermission('approvals'), 403);
        }

        abort_unless($expense->status === 'pending_approval', 404);

        $data = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:1000']]);

        if ($currentStep) {
            $chain->rejectCurrent($expense, Auth::user(), $data['rejection_reason'] ?? null);
        }

        $expense->update(['status' => 'rejected', 'approved_by' => Auth::id(), 'approved_at' => now(), 'rejection_reason' => $data['rejection_reason'] ?? null]);

        AuditLog::record('expense.reject', $expense, __('Rejected expense of :amount :currency', ['amount' => number_format($expense->gross_amount, 2), 'currency' => $expense->company->currency]));

        if ($expense->creator) {
            $expense->creator->notify(new GenericNotification(
                category: 'approvals',
                title: __('Expense rejected'),
                body: __(':amount :currency was rejected.', ['amount' => number_format($expense->gross_amount, 2), 'currency' => $expense->company->currency]),
                url: route('app.expenses.index'),
                icon: 'purchases',
            ));
        }

        return back()->with('status', __('Expense rejected.'));
    }

    private function notifyApprovers(Expense $expense): void
    {
        User::where('company_id', $expense->company_id)
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('approvals'))
            ->each(fn (User $user) => $user->notify(new GenericNotification(
                category: 'approvals',
                title: __('Expense awaiting approval'),
                body: __(':amount :currency from :vendor', ['amount' => number_format($expense->gross_amount, 2), 'currency' => $expense->company->currency, 'vendor' => $expense->vendor_name ?: __('Unknown vendor')]),
                url: route('app.expenses.index'),
                icon: 'purchases',
            )));
    }

    private function withComputedAmounts(array $data): array
    {
        $rate = Expense::taxRateFor($data['tax_category']);
        $gross = (float) $data['gross_amount'];
        $vat = round($gross * $rate / (100 + $rate), 2);

        $data['vat_amount'] = $vat;
        $data['amount'] = round($gross - $vat, 2);

        $rows = collect($data['splits'] ?? [])
            ->filter(fn ($row) => ! empty($row['gross_amount']))
            ->values();
        unset($data['splits']);

        // A single row is just a normal expense; two or more must add up
        // to the receipt total, and the net shares must add up to the
        // expense's net amount (the last row absorbs any rounding cent).
        if ($rows->count() >= 2) {
            if (abs($rows->sum(fn ($row) => (float) $row['gross_amount']) - $gross) > 0.005) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'splits' => __('The split amounts (:split) must add up to the total (:total).', [
                        'split' => number_format($rows->sum(fn ($row) => (float) $row['gross_amount']), 2),
                        'total' => number_format($gross, 2),
                    ]),
                ]);
            }

            $netLeft = $data['amount'];
            $built = [];
            foreach ($rows as $i => $row) {
                $g = (float) $row['gross_amount'];
                $net = $i === $rows->count() - 1 ? round($netLeft, 2) : round($g - round($g * $rate / (100 + $rate), 2), 2);
                $netLeft = round($netLeft - $net, 2);
                $built[] = ['expense_category_id' => $row['expense_category_id'] ?: null, 'gross_amount' => $g, 'amount' => $net];
            }
            $data['_splits'] = $built;
            // Reports and limits that look at one category follow the largest share.
            $data['expense_category_id'] = collect($built)->sortByDesc('gross_amount')->first()['expense_category_id'];
        } elseif ($rows->count() === 1 && empty($data['expense_category_id'])) {
            $data['expense_category_id'] = $rows->first()['expense_category_id'] ?: null;
        }

        return $data;
    }

    private function syncSplits(Expense $expense, array $splits): void
    {
        $expense->splits()->delete();
        foreach ($splits as $split) {
            $expense->splits()->create($split + ['company_id' => $expense->company_id]);
        }
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'expense_category_id' => ['nullable', Rule::exists('expense_categories', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'cost_center_id' => \App\Support\CostCentreChoice::rule($companyId),
            'machinery_asset_id' => ['nullable', Rule::exists('machinery_assets', 'id')->where('company_id', $companyId)],
            'machinery_hire_in_contract_id' => ['nullable', Rule::exists('machinery_hire_in_contracts', 'id')->where('company_id', $companyId)],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'employee_id' => ['nullable', Rule::exists('employees', 'id')->where('company_id', $companyId)],
            'paid_by_owner' => ['sometimes', 'boolean'],
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'vendor_name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'gross_amount' => ['required', 'numeric', 'min:0.01'],
            'tax_category' => ['required', Rule::in(Expense::TAX_CATEGORIES)],
            'reference' => ['nullable', 'string', 'max:255'],
            'expense_date' => ['required', 'date'],
            'splits' => ['nullable', 'array', 'max:10'],
            'splits.*.expense_category_id' => ['nullable', Rule::exists('expense_categories', 'id')->where('company_id', $companyId)],
            'splits.*.gross_amount' => ['nullable', 'numeric', 'min:0.01'],
        ]);

        // The company-wide "cost centre required on expenses" switch used to
        // gate bills only. It now covers direct expenses too, but only when
        // the form actually offers a cost centre (feature on, one defined) —
        // otherwise nobody could save an expense at all.
        $company = Auth::user()->company;
        if ($company->cost_center_required_on_expenses
            && empty($data['cost_center_id'])
            && \App\Support\CostCentreChoice::available($company)->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'cost_center_id' => __('Choose a cost centre for this expense.'),
            ]);
        }

        // "Paid personally by the owner" always means no company account
        // funded it (yet) — it's booked as an accrued payable to be
        // settled later, exactly like any other unpaid expense, just
        // tagged so it's reportable as owed to the owner specifically
        // rather than a generic supplier payable. Force this server-side
        // rather than trust a hidden field the client could get wrong.
        $data['paid_by_owner'] = $request->boolean('paid_by_owner');
        if ($data['paid_by_owner']) {
            $data['bank_account_id'] = null;
        }

        // "paid to khalid 10000 then i have record expenses for that
        // 10000 cash of khalid account" — an expense actually paid out
        // of an employee's own cash advance (petty cash already handed
        // to them via a Payment Voucher) didn't come out of a real
        // company bank/cash account at the moment it was spent — that
        // cash already left the company when the advance itself was
        // paid out. Picking an employee here is mutually exclusive with
        // both a financial account and the owner's own money.
        if (! empty($data['employee_id'])) {
            $data['bank_account_id'] = null;
            $data['paid_by_owner'] = false;
        }

        return $data;
    }
}
