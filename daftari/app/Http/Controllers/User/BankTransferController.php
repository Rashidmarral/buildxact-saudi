<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\Project;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Accounting\LedgerPostingService;
use App\Services\ApprovalChainService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class BankTransferController extends Controller
{
    use EnforcesStorageQuota, ResolvesPerPage;

    public function index(Request $request)
    {
        $transfers = BankTransfer::with('fromAccount', 'toAccount')->latest('date')->latest('id')->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.bank-transfers.index', compact('transfers'));
    }

    public function show(BankTransfer $bankTransfer)
    {
        $bankTransfer->load('fromAccount', 'toAccount', 'project', 'attachments', 'receipts.receiptVoucher');

        return view('user.bank-transfers.show', ['transfer' => $bankTransfer]);
    }

    public function create(Request $request)
    {
        return view('user.bank-transfers.form', [
            'accounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            // Prefilled from the Cash Custody page's "Give advance" /
            // "Return cash" quick-action links, so the right custodian
            // account is already picked instead of the user hunting for
            // it in a long dropdown.
            'prefillFrom' => $request->integer('from_bank_account_id') ?: null,
            'prefillTo' => $request->integer('to_bank_account_id') ?: null,
        ]);
    }

    public function store(Request $request, LedgerPostingService $ledger)
    {
        $data = $this->validated($request);

        // A configured approval chain for bank transfers parks the transfer
        // unposted until every applicable step has signed off.
        $chain = app(ApprovalChainService::class);
        $steps = $chain->isConfigured('bank_transfer') ? $chain->applicableSteps('bank_transfer', (float) $data['amount']) : collect();
        $needsApproval = $steps->isNotEmpty();

        $transfer = DB::transaction(function () use ($data, $ledger, $needsApproval, $chain, $steps) {
            $transfer = BankTransfer::create($data + ['created_by' => Auth::id(), 'status' => $needsApproval ? 'pending_approval' : 'issued']);

            if ($needsApproval) {
                $chain->start($transfer, $steps);
            } else {
                $ledger->postBankTransfer($transfer);
            }

            return $transfer;
        });

        if ($needsApproval) {
            $this->notifyCurrentApprovers($transfer, $chain);
            AuditLog::record('bank_transfer.create_pending', $transfer, __('Submitted transfer of :amount for approval', ['amount' => $transfer->amount]));

            return redirect()->route('app.bank-transfers.show', $transfer)->with('status', __('This transfer needs approval — it has been submitted and will move the money only once approved.'));
        }

        AuditLog::record('bank_transfer.create', $transfer, __('Recorded transfer of :amount from :from to :to', [
            'amount' => $transfer->amount, 'from' => $transfer->fromAccount->name, 'to' => $transfer->toAccount->name,
        ]));

        return redirect()->route('app.bank-transfers.index')->with('status', __('Transfer recorded.'));
    }

    /**
     * Editing is only safe while the transfer is still live — once voided,
     * fixing it means recording a fresh, correct transfer instead (mirrors
     * the same rule already applied to Payment/Receipt Vouchers).
     */
    public function edit(BankTransfer $bankTransfer)
    {
        if (in_array($bankTransfer->status, ['pending_approval', 'rejected'], true)) {
            return redirect()->route('app.bank-transfers.show', $bankTransfer)->with('status', __('A transfer awaiting approval (or rejected) cannot be edited.'));
        }

        if ($bankTransfer->status === 'void') {
            return redirect()->route('app.bank-transfers.show', $bankTransfer)->with('status', __('A voided transfer cannot be edited — record a new one instead.'));
        }

        if ($bankTransfer->receipts()->exists()) {
            return redirect()->route('app.bank-transfers.show', $bankTransfer)->with('status', __('This transfer is a deposit slip for specific receipts, so it cannot be edited. Void it and make a new deposit.'));
        }

        return view('user.bank-transfers.form', [
            'transfer' => $bankTransfer,
            'accounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, BankTransfer $bankTransfer, LedgerPostingService $ledger)
    {
        if (in_array($bankTransfer->status, ['pending_approval', 'rejected'], true)) {
            return back()->with('status', __('A transfer awaiting approval (or rejected) cannot be edited.'));
        }

        if ($bankTransfer->status === 'void') {
            return back()->with('status', __('A voided transfer cannot be edited — record a new one instead.'));
        }

        if ($bankTransfer->receipts()->exists()) {
            return back()->with('status', __('This transfer is a deposit slip for specific receipts, so it cannot be edited. Void it and make a new deposit.'));
        }

        $data = $this->validated($request);

        if (\App\Support\ReconciledGuard::changed($bankTransfer, $data, ['amount', 'date', 'from_bank_account_id', 'to_bank_account_id']) && ($reconciled = \App\Support\ReconciledGuard::error('bank_transfer', $bankTransfer->id))) {
            return back()->withErrors(['transfer' => $reconciled])->withInput();
        }
        $old = $bankTransfer->only(['from_bank_account_id', 'to_bank_account_id', 'amount', 'date']);

        DB::transaction(function () use ($data, $bankTransfer, $ledger) {
            // Rebuild the ledger posting from scratch rather than adjusting
            // it in place — postBankTransfer() derives both lines from the
            // transfer's current state (and may legitimately post nothing
            // at all for a same-type transfer), so deleting the old entry
            // first is the only way to avoid a stale or doubled posting.
            $ledger->deletePosting($bankTransfer->company, 'bank_transfer', $bankTransfer->id);

            $bankTransfer->update($data);

            $ledger->postBankTransfer($bankTransfer->fresh(['fromAccount', 'toAccount']));
        });

        AuditLog::record('bank_transfer.update', $bankTransfer, __('Updated transfer'), old: $old, new: $data);

        return redirect()->route('app.bank-transfers.show', $bankTransfer)->with('status', __('Transfer updated.'));
    }

    /**
     * Reverses the transfer's ledger entry (if any) and excludes it from
     * every balance/report query from this point on, but keeps the row
     * itself as a visible, audit-logged record of the correction — the
     * same void-before-delete pattern used for Payment/Receipt Vouchers.
     */
    public function void(BankTransfer $bankTransfer, LedgerPostingService $ledger)
    {
        if ($bankTransfer->status === 'void') {
            return back();
        }

        if ($bankTransfer->status !== 'issued') {
            return back()->with('status', __('Only an issued transfer can be voided — reject a transfer that is awaiting approval instead.'));
        }

        if ($reconciled = \App\Support\ReconciledGuard::error('bank_transfer', $bankTransfer->id)) {
            return back()->withErrors(['transfer' => $reconciled]);
        }

        \App\Support\ReconciledGuard::release('bank_transfer', $bankTransfer->id);

        DB::transaction(function () use ($bankTransfer, $ledger) {
            $bankTransfer->update(['status' => 'void']);
            // Frees the receipts so they can be banked again on a corrected deposit.
            $bankTransfer->receipts()->delete();
            $ledger->reverse($bankTransfer->company, 'bank_transfer', $bankTransfer->id, __('Transfer :from -> :to voided', [
                'from' => $bankTransfer->fromAccount->name, 'to' => $bankTransfer->toAccount->name,
            ]));
        });

        AuditLog::record('bank_transfer.void', $bankTransfer, __('Voided transfer of :amount from :from to :to', [
            'amount' => $bankTransfer->amount, 'from' => $bankTransfer->fromAccount->name, 'to' => $bankTransfer->toAccount->name,
        ]));

        return back()->with('status', __('Transfer voided.'));
    }

    public function approve(BankTransfer $bankTransfer, LedgerPostingService $ledger)
    {
        abort_unless($bankTransfer->status === 'pending_approval', 404);

        $chain = app(ApprovalChainService::class);
        $step = $chain->currentStep($bankTransfer);
        abort_unless($step && $chain->canActOn($step, Auth::user()), 403);

        // The person who entered a transfer cannot also release the money.
        if ($bankTransfer->created_by === Auth::id() && ! Auth::user()->isOwner()) {
            return back()->withErrors(['approve' => __('You entered this transfer — it must be approved by a different user.')]);
        }

        if (! $chain->approveStep($step, Auth::user())) {
            $this->notifyCurrentApprovers($bankTransfer, $chain);
            AuditLog::record('bank_transfer.approve_step', $bankTransfer, __('Approved step :n of transfer of :amount', ['n' => $step->step_number, 'amount' => $bankTransfer->amount]));

            return back()->with('status', __('Approved — waiting on the next approver.'));
        }

        DB::transaction(function () use ($bankTransfer, $ledger) {
            $bankTransfer->update(['status' => 'issued']);
            $ledger->postBankTransfer($bankTransfer->fresh(['fromAccount', 'toAccount']));
        });

        AuditLog::record('bank_transfer.approve', $bankTransfer, __('Approved transfer of :amount from :from to :to', [
            'amount' => $bankTransfer->amount, 'from' => $bankTransfer->fromAccount->name, 'to' => $bankTransfer->toAccount->name,
        ]));

        return back()->with('status', __('Transfer approved and recorded.'));
    }

    public function reject(Request $request, BankTransfer $bankTransfer)
    {
        abort_unless($bankTransfer->status === 'pending_approval', 404);

        $chain = app(ApprovalChainService::class);
        $step = $chain->currentStep($bankTransfer);
        abort_unless($step && $chain->canActOn($step, Auth::user()), 403);

        $data = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:1000']]);

        $chain->rejectCurrent($bankTransfer, Auth::user(), $data['rejection_reason'] ?? null);
        $bankTransfer->update(['status' => 'rejected']);

        AuditLog::record('bank_transfer.reject', $bankTransfer, __('Rejected transfer of :amount', ['amount' => $bankTransfer->amount]).($data['rejection_reason'] ?? null ? ' — '.$data['rejection_reason'] : ''));

        if ($bankTransfer->created_by) {
            User::find($bankTransfer->created_by)?->notify(new GenericNotification(
                category: 'approvals',
                title: __('Bank transfer rejected'),
                body: __('Your transfer of :amount was rejected.', ['amount' => number_format((float) $bankTransfer->amount, 2)]),
                url: route('app.bank-transfers.show', $bankTransfer),
                icon: 'banks',
            ));
        }

        return back()->with('status', __('Transfer rejected.'));
    }

    private function notifyCurrentApprovers(BankTransfer $transfer, ApprovalChainService $chain): void
    {
        $step = $chain->currentStep($transfer);

        if (! $step) {
            return;
        }

        $chain->notifyStepApprovers($step, fn (User $user) => $user->notify(new GenericNotification(
            category: 'approvals',
            title: __('Bank transfer awaiting your approval'),
            body: __(':amount :currency — :from to :to', [
                'amount' => number_format((float) $transfer->amount, 2), 'currency' => $transfer->company->currency,
                'from' => $transfer->fromAccount->name, 'to' => $transfer->toAccount->name,
            ]),
            url: route('app.bank-transfers.show', $transfer),
            icon: 'banks',
        )));
    }

    public function destroy(BankTransfer $bankTransfer)
    {
        if (! in_array($bankTransfer->status, ['void', 'rejected'], true)) {
            return back()->with('status', __('Void this transfer first so its ledger entry is safely reversed, then delete it.'));
        }

        AuditLog::record('bank_transfer.delete', $bankTransfer, __('Deleted voided transfer of :amount from :from to :to', [
            'amount' => $bankTransfer->amount, 'from' => $bankTransfer->fromAccount->name, 'to' => $bankTransfer->toAccount->name,
        ]));

        $bankTransfer->delete();

        return redirect()->route('app.bank-transfers.index')->with('status', __('Transfer deleted.'));
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'from_bank_account_id' => ['required', 'different:to_bank_account_id', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'to_bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'fee_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    public function storeAttachment(Request $request, BankTransfer $bankTransfer)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($bankTransfer->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');

        $bankTransfer->attachments()->create([
            'company_id' => $bankTransfer->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('bank-transfer-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(BankTransfer $bankTransfer, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === BankTransfer::class && $attachment->attachable_id === $bankTransfer->id, 404);

        if ($bankTransfer->status === 'issued' && \App\Support\RecordRetentionPolicy::isWithinRetentionWindow($bankTransfer->date)) {
            return back()->withErrors(['attachment' => __('This transfer is within the :years-year record retention period required by Saudi VAT law — its attachments cannot be removed.', ['years' => \App\Support\RecordRetentionPolicy::RETENTION_YEARS])]);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }
}
