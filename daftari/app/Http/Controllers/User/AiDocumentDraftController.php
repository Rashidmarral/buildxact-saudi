<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesApprovalSeparation;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Jobs\ExtractAiDocumentDraft;
use App\Models\AiDocumentDraft;
use App\Models\AuditLog;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Ai\AiDocumentDraftingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * "give AI the document, he will fix all the issues" — a human uploads
 * an accounting source document; Claude reads it and drafts a balanced
 * journal entry; a human reviews, edits if needed, and explicitly
 * approves before anything posts to the real ledger. approve()/reject()
 * mirror ManualJournalEntryController::approvePending()/rejectPending()
 * line for line, including the same self-approval block and
 * lock-then-recheck race protection — the AI never posts directly.
 */
class AiDocumentDraftController extends Controller
{
    use EnforcesApprovalSeparation, EnforcesStorageQuota;

    public function index()
    {
        $drafts = AiDocumentDraft::with('creator')->orderByDesc('id')->get();

        return view('user.ai-documents.index', compact('drafts'));
    }

    public function create()
    {
        return view('user.ai-documents.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $company = Auth::user()->company;

        if ($quotaError = $this->rejectIfStorageQuotaReached($company)) {
            return $quotaError;
        }

        // Tighter than the generic attachment mimes list — Claude's
        // vision/document input only actually supports images and PDFs,
        // so a .docx/.csv upload here could never be extracted anyway.
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp', 'max:10240'],
        ]);

        $file = $data['file'];
        $path = $file->store('ai-document-drafts', 'public');

        $draft = AiDocumentDraft::create([
            'company_id' => $company->id,
            'file_path' => $path,
            'file_original_name' => $file->getClientOriginalName(),
            'file_mime_type' => $file->getMimeType(),
            'file_size' => $file->getSize(),
            'status' => 'processing',
            'created_by' => Auth::id(),
        ]);

        ExtractAiDocumentDraft::dispatch($draft->id);

        AuditLog::record('ai_document_draft.upload', $draft, __('Uploaded document :name for AI drafting', ['name' => $draft->file_original_name]));

        return redirect()->route('app.ai-documents.show', $draft)->with('status', __('Document uploaded — the AI is reading it now.'));
    }

    public function show(AiDocumentDraft $aiDocumentDraft)
    {
        abort_if($aiDocumentDraft->company_id !== Auth::user()->company_id, 404);

        $accounts = Auth::user()->company->accounts()->where('is_active', true)->orderBy('code')->get();

        return view('user.ai-documents.show', [
            'draft' => $aiDocumentDraft,
            'accounts' => $accounts,
        ]);
    }

    public function file(AiDocumentDraft $aiDocumentDraft)
    {
        abort_if($aiDocumentDraft->company_id !== Auth::user()->company_id, 404);
        abort_unless(Storage::disk('public')->exists($aiDocumentDraft->file_path), 404);

        return Storage::disk('public')->response($aiDocumentDraft->file_path, $aiDocumentDraft->file_original_name);
    }

    public function update(Request $request, AiDocumentDraft $aiDocumentDraft): RedirectResponse
    {
        abort_if($aiDocumentDraft->company_id !== Auth::user()->company_id, 404);
        abort_unless($aiDocumentDraft->status === 'needs_review', 422);

        $companyId = $aiDocumentDraft->company_id;

        $data = $request->validate([
            'vendor_name' => ['nullable', 'string', 'max:255'],
            'document_date' => ['nullable', 'date'],
            'document_number' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ]);

        $lines = collect($data['lines'])
            ->filter(fn (array $line) => (float) ($line['debit'] ?? 0) > 0 || (float) ($line['credit'] ?? 0) > 0)
            ->values()
            ->all();

        $aiDocumentDraft->update([
            'vendor_name' => $data['vendor_name'] ?? null,
            'document_date' => $data['document_date'] ?? null,
            'document_number' => $data['document_number'] ?? null,
            'lines' => $lines,
        ]);

        return redirect()->route('app.ai-documents.show', $aiDocumentDraft)->with('status', __('Draft updated.'));
    }

    public function approve(AiDocumentDraft $aiDocumentDraft, LedgerPostingService $ledger): RedirectResponse
    {
        abort_if($aiDocumentDraft->company_id !== Auth::user()->company_id, 404);
        abort_unless(Auth::user()->hasPermission('ai_document_drafting'), 403);

        if ($this->approvalBlockedBySelfApproval($aiDocumentDraft->created_by, $aiDocumentDraft->company_id)) {
            return back()->withErrors(['approve' => __('You uploaded this document — it must be approved by a different user.')]);
        }

        try {
            $entry = DB::transaction(function () use ($aiDocumentDraft, $ledger) {
                $locked = AiDocumentDraft::where('id', $aiDocumentDraft->id)->lockForUpdate()->firstOrFail();

                abort_unless($locked->status === 'needs_review', 404);

                $lines = $locked->lines ?? [];
                $totalDebit = round(array_sum(array_map(fn ($line) => (float) ($line['debit'] ?? 0), $lines)), 2);
                $totalCredit = round(array_sum(array_map(fn ($line) => (float) ($line['credit'] ?? 0), $lines)), 2);

                if (count($lines) < 2 || abs($totalDebit - $totalCredit) > 0.01) {
                    throw new InvalidArgumentException(__('Total debits (:debit) must equal total credits (:credit).', ['debit' => $totalDebit, 'credit' => $totalCredit]));
                }

                $description = $locked->vendor_name ? __('AI draft: :vendor', ['vendor' => $locked->vendor_name]) : __('AI-drafted entry from uploaded document');

                $entry = $ledger->postManual(
                    Auth::user()->company,
                    $description,
                    $locked->document_date ? Carbon::parse($locked->document_date) : now(),
                    $lines,
                );

                $locked->update([
                    'status' => 'approved', 'journal_entry_id' => $entry->id,
                    'approved_by' => Auth::id(), 'approved_at' => now(),
                ]);

                return $entry;
            });
        } catch (PeriodLockedException|InvalidArgumentException $e) {
            return back()->withErrors(['approve' => $e->getMessage()]);
        }

        AuditLog::record('ai_document_draft.approve', $entry, __('Approved AI-drafted entry from document :name', ['name' => $aiDocumentDraft->file_original_name]));

        return redirect()->route('app.journals.show', $entry)->with('status', __('Entry approved and posted.'));
    }

    public function reject(Request $request, AiDocumentDraft $aiDocumentDraft): RedirectResponse
    {
        abort_if($aiDocumentDraft->company_id !== Auth::user()->company_id, 404);
        abort_unless(Auth::user()->hasPermission('ai_document_drafting'), 403);

        $data = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:1000']]);

        DB::transaction(function () use ($aiDocumentDraft, $data) {
            $locked = AiDocumentDraft::where('id', $aiDocumentDraft->id)->lockForUpdate()->firstOrFail();

            abort_unless($locked->status === 'needs_review', 404);

            $locked->update([
                'status' => 'rejected', 'approved_by' => Auth::id(), 'approved_at' => now(),
                'rejection_reason' => $data['rejection_reason'] ?? null,
            ]);
        });

        AuditLog::record('ai_document_draft.reject', $aiDocumentDraft, __('Rejected AI-drafted entry from document :name', ['name' => $aiDocumentDraft->file_original_name]));

        return redirect()->route('app.ai-documents.index')->with('status', __('Draft rejected.'));
    }

    public function destroy(AiDocumentDraft $aiDocumentDraft): RedirectResponse
    {
        abort_if($aiDocumentDraft->company_id !== Auth::user()->company_id, 404);
        abort_unless(in_array($aiDocumentDraft->status, ['needs_review', 'failed'], true), 422);

        Storage::disk('public')->delete($aiDocumentDraft->file_path);
        $aiDocumentDraft->delete();

        return redirect()->route('app.ai-documents.index')->with('status', __('Draft deleted.'));
    }
}
