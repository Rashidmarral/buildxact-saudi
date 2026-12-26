<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ExpenseClaimController extends Controller
{
    use EnforcesStorageQuota;

    public function index(Request $request)
    {
        $user = Auth::user();
        $claims = ExpenseClaim::with('submitter')
            // Approvers and owners see every claim; everyone else only their own.
            ->when(! $user->hasPermission('approvals'), fn ($q) => $q->where('submitted_by', $user->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->latest('id')->paginate(25)->withQueryString();

        return view('user.expense-claims.index', ['claims' => $claims, 'canApprove' => $user->hasPermission('approvals')]);
    }

    public function create()
    {
        return view('user.expense-claims.form', ['claim' => new ExpenseClaim(['status' => 'draft']), 'categories' => ExpenseCategory::orderBy('name')->get(), 'rates' => $this->rates()]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $claim = DB::transaction(function () use ($data) {
            $claim = ExpenseClaim::create([
                'submitted_by' => Auth::id(),
                'claim_number' => ExpenseClaim::nextNumber(Auth::user()->company_id),
                'title' => $data['title'],
                'cost_center_id' => $data['cost_center_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => 'draft',
                'total' => collect($data['items'])->sum('gross_amount'),
            ]);
            $claim->items()->createMany($data['items']);

            return $claim;
        });

        if ($request->input('action') === 'submit') {
            return $this->submitClaim($claim);
        }

        return redirect()->route('app.expense-claims.show', $claim)->with('status', __('Claim saved as a draft.'));
    }

    public function show(ExpenseClaim $expenseClaim)
    {
        $this->authorizeView($expenseClaim);
        $expenseClaim->load('items.category', 'items.expense.paymentVouchers', 'submitter', 'approver', 'attachments');

        return view('user.expense-claims.show', ['claim' => $expenseClaim, 'canApprove' => $this->canDecide($expenseClaim)]);
    }

    public function edit(ExpenseClaim $expenseClaim)
    {
        $this->authorizeOwn($expenseClaim);
        abort_unless($expenseClaim->isEditable(), 403);

        return view('user.expense-claims.form', ['claim' => $expenseClaim->load('items'), 'categories' => ExpenseCategory::orderBy('name')->get(), 'rates' => $this->rates()]);
    }

    public function update(Request $request, ExpenseClaim $expenseClaim)
    {
        $this->authorizeOwn($expenseClaim);
        abort_unless($expenseClaim->isEditable(), 403);
        $data = $this->validated($request);

        DB::transaction(function () use ($expenseClaim, $data) {
            $expenseClaim->update([
                'title' => $data['title'], 'cost_center_id' => $data['cost_center_id'] ?? null, 'notes' => $data['notes'] ?? null, 'status' => 'draft', 'rejection_reason' => null,
                'total' => collect($data['items'])->sum('gross_amount'),
            ]);
            $expenseClaim->items()->delete();
            $expenseClaim->items()->createMany($data['items']);
        });

        if ($request->input('action') === 'submit') {
            return $this->submitClaim($expenseClaim->fresh());
        }

        return redirect()->route('app.expense-claims.show', $expenseClaim)->with('status', __('Claim saved.'));
    }

    public function destroy(ExpenseClaim $expenseClaim)
    {
        $this->authorizeOwn($expenseClaim);
        abort_unless($expenseClaim->isEditable(), 403);
        $expenseClaim->delete();

        return redirect()->route('app.expense-claims.index')->with('status', __('Claim deleted.'));
    }

    public function submit(ExpenseClaim $expenseClaim)
    {
        $this->authorizeOwn($expenseClaim);

        return $this->submitClaim($expenseClaim);
    }

    public function approve(Request $request, ExpenseClaim $expenseClaim, LedgerPostingService $ledger)
    {
        if (! $this->canDecide($expenseClaim)) {
            return back()->withErrors(['claim' => __('You cannot approve this claim. It must be submitted, and you cannot approve your own claim.')]);
        }

        $request->validate(['advance_amount' => ['nullable', 'numeric', 'min:0']]);
        $advance = round((float) $request->input('advance_amount', 0), 2);
        if ($advance > (float) $expenseClaim->total + 0.004) {
            return back()->withErrors(['claim' => __('The advance can\'t be more than the claim total.')]);
        }

        $expenseClaim->load('items');

        DB::transaction(function () use ($expenseClaim, $ledger, $advance) {
            foreach ($expenseClaim->items as $item) {
                $rate = Expense::taxRateFor($item->tax_category);
                $gross = (float) $item->gross_amount;
                $vat = round($gross * $rate / (100 + $rate), 2);

                $expense = Expense::create([
                    'expense_category_id' => $item->expense_category_id,
                    'cost_center_id' => $expenseClaim->cost_center_id,
                    'created_by' => $expenseClaim->submitted_by,
                    'vendor_name' => $item->vendor_name,
                    'description' => $item->description,
                    'gross_amount' => $gross,
                    'vat_amount' => $vat,
                    'amount' => round($gross - $vat, 2),
                    'tax_category' => $item->tax_category,
                    'reference' => $expenseClaim->claim_number,
                    'expense_date' => $item->expense_date,
                    'paid_by_owner' => true,
                    'bank_account_id' => null,
                    'status' => 'approved',
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                ]);
                $ledger->postExpense($expense);
                $item->update(['expense_id' => $expense->id]);
            }

            $expenseClaim->update(['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => now(), 'rejection_reason' => null, 'advance_amount' => $advance]);

            if ($advance > 0) {
                $ledger->postExpenseClaimAdvance($expenseClaim);
            }
        });

        AuditLog::record('expense_claim.approve', $expenseClaim, __('Approved expense claim :n', ['n' => $expenseClaim->claim_number]));
        $expenseClaim->submitter?->notify(new GenericNotification(
            category: 'approvals',
            title: __('Expense claim approved'),
            body: __(':n for :amount was approved and will be paid back.', ['n' => $expenseClaim->claim_number, 'amount' => number_format((float) $expenseClaim->total, 2)]),
            url: route('app.expense-claims.show', $expenseClaim),
            icon: 'purchases',
        ));

        return back()->with('status', __('Claim approved. The expenses were booked and are waiting to be paid back.'));
    }

    public function reject(Request $request, ExpenseClaim $expenseClaim)
    {
        if (! $this->canDecide($expenseClaim)) {
            return back()->withErrors(['claim' => __('You cannot reject this claim.')]);
        }

        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:1000']]);
        $expenseClaim->update(['status' => 'rejected', 'rejection_reason' => $data['rejection_reason'], 'approved_by' => Auth::id(), 'approved_at' => now()]);

        AuditLog::record('expense_claim.reject', $expenseClaim, __('Rejected expense claim :n', ['n' => $expenseClaim->claim_number]));
        $expenseClaim->submitter?->notify(new GenericNotification(
            category: 'approvals',
            title: __('Expense claim rejected'),
            body: __(':n was rejected: :reason', ['n' => $expenseClaim->claim_number, 'reason' => $data['rejection_reason']]),
            url: route('app.expense-claims.show', $expenseClaim),
            icon: 'purchases',
        ));

        return back()->with('status', __('Claim rejected.'));
    }

    public function storeAttachment(Request $request, ExpenseClaim $expenseClaim)
    {
        $this->authorizeOwn($expenseClaim);
        abort_unless($expenseClaim->isEditable() || $expenseClaim->status === 'submitted', 403);

        if ($rejected = $this->rejectIfStorageQuotaReached($expenseClaim->company)) {
            return $rejected;
        }
        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp', 'max:10240']]);

        $file = $request->file('file');
        $expenseClaim->attachments()->create([
            'company_id' => $expenseClaim->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('expense-claim-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('Receipt attached.'));
    }

    public function destroyAttachment(ExpenseClaim $expenseClaim, Attachment $attachment)
    {
        $this->authorizeOwn($expenseClaim);
        abort_unless($expenseClaim->isEditable() || $expenseClaim->status === 'submitted', 403);
        abort_unless($attachment->attachable_type === ExpenseClaim::class && $attachment->attachable_id === $expenseClaim->id, 404);

        \Illuminate\Support\Facades\Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Receipt removed.'));
    }

    // ---------------------------------------------------------------------

    private function submitClaim(ExpenseClaim $claim)
    {
        if (! $claim->isEditable()) {
            return back()->withErrors(['claim' => __('This claim has already been submitted.')]);
        }
        if ($claim->items()->count() === 0) {
            return back()->withErrors(['claim' => __('Add at least one expense line before submitting.')]);
        }

        $claim->update(['status' => 'submitted', 'submitted_at' => now(), 'rejection_reason' => null]);
        AuditLog::record('expense_claim.submit', $claim, __('Submitted expense claim :n', ['n' => $claim->claim_number]));

        User::where('company_id', $claim->company_id)->where('id', '!=', $claim->submitted_by)->get()
            ->filter(fn (User $u) => $u->hasPermission('approvals'))
            ->each(fn (User $u) => $u->notify(new GenericNotification(
                category: 'approvals',
                title: __('Expense claim awaiting approval'),
                body: __(':n from :who for :amount', ['n' => $claim->claim_number, 'who' => $claim->submitter?->name, 'amount' => number_format((float) $claim->total, 2)]),
                url: route('app.expense-claims.show', $claim),
                icon: 'purchases',
            )));

        return redirect()->route('app.expense-claims.show', $claim)->with('status', __('Claim submitted for approval.'));
    }

    /** Approver or owner, claim submitted, and never the claimant themselves. */
    private function canDecide(ExpenseClaim $claim): bool
    {
        $user = Auth::user();

        return $claim->status === 'submitted' && $user->hasPermission('approvals') && $claim->submitted_by !== $user->id;
    }

    /** @return array{mileage: float, per_diem: float} */
    private function rates(): array
    {
        $company = Auth::user()->company;

        return ['mileage' => (float) $company->mileage_rate, 'per_diem' => (float) $company->per_diem_rate];
    }

    private function authorizeOwn(ExpenseClaim $claim): void
    {
        abort_unless($claim->submitted_by === Auth::id(), 403);
    }

    private function authorizeView(ExpenseClaim $claim): void
    {
        abort_unless($claim->submitted_by === Auth::id() || Auth::user()->hasPermission('approvals'), 403);
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'cost_center_id' => \App\Support\CostCentreChoice::rule($companyId),
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.expense_date' => ['required', 'date'],
            'items.*.expense_category_id' => ['nullable', Rule::exists('expense_categories', 'id')->where('company_id', $companyId)],
            'items.*.vendor_name' => ['nullable', 'string', 'max:255'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.kind' => ['nullable', Rule::in(\App\Models\ExpenseClaimItem::KINDS)],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.gross_amount' => ['nullable', 'numeric', 'min:0.01', 'max:100000000'],
            'items.*.tax_category' => ['nullable', Rule::in(Expense::TAX_CATEGORIES)],
        ]);

        // Mileage and per-diem lines are priced from the company's own rate, never from what the
        // browser sends, and carry no VAT (there is no VAT invoice behind an allowance).
        $company = Auth::user()->company;
        $errors = [];
        foreach ($data['items'] as $i => &$row) {
            $kind = $row['kind'] ?? 'expense';
            $row['kind'] = $kind;

            if ($kind === 'expense') {
                if (empty($row['gross_amount']) || empty($row['tax_category'])) {
                    $errors["items.$i.gross_amount"] = __('Enter the amount and VAT for each expense line.');
                }
                $row['quantity'] = null;
                $row['unit_rate'] = null;

                continue;
            }

            $rate = (float) ($kind === 'mileage' ? $company->mileage_rate : $company->per_diem_rate);
            if ($rate <= 0) {
                $errors["items.$i.kind"] = $kind === 'mileage' ? __('Mileage claims are not switched on for this company.') : __('Per-diem claims are not switched on for this company.');

                continue;
            }
            if (empty($row['quantity'])) {
                $errors["items.$i.quantity"] = $kind === 'mileage' ? __('Enter the distance in kilometres.') : __('Enter the number of days.');

                continue;
            }

            $row['unit_rate'] = $rate;
            $row['gross_amount'] = round((float) $row['quantity'] * $rate, 2);
            $row['tax_category'] = 'exempt';
        }
        unset($row);

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }

        return $data;
    }
}
