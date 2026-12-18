<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Jobs\SyncCreditNoteToZatca;
use App\Mail\QuotationMail;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Project;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\QuotationPaymentPlanStage;
use App\Models\Salesperson;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Accounting\LedgerPostingService;
use App\Services\CompanyMailService;
use App\Services\MpdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class QuotationController extends Controller
{
    use EnforcesStorageQuota, ExportsCsv, ResolvesPerPage;

    public function index(Request $request)
    {
        $query = Quotation::with('client')
            ->when($request->type, fn ($q, $type) => $q->where('type', $type))
            ->when($request->status, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('issue_date')
            ->orderByDesc('id');

        \App\Support\ListSearch::apply($query, $request->query('search'), ['quotation_number','notes'], ['client' => ['name', 'name_ar']]);

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('quotations.csv', $this->csvHeader(), $query->get()->map(fn ($quotation) => $this->csvRow($quotation)));
        }

        $quotations = $query->paginate($this->resolvePerPage($request))->withQueryString();

        $counts = [
            'all' => Quotation::count(),
            'draft' => Quotation::where('status', 'draft')->count(),
            'issued' => Quotation::where('status', 'issued')->count(),
            'accepted' => Quotation::where('status', 'accepted')->count(),
            'converted' => Quotation::where('status', 'converted')->count(),
            'expired' => Quotation::where('status', 'expired')->count(),
            'rejected' => Quotation::where('status', 'rejected')->count(),
        ];

        return view('user.quotations.index', compact('quotations', 'counts'));
    }

    public function create(Request $request)
    {
        $clients = Client::orderBy('name')->get();
        $items = Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get();
        $units = Unit::orderBy('name')->get();
        $salespersons = Salesperson::where('is_active', true)->orderBy('name')->get();
        $bankAccounts = BankAccount::where('is_active', true)->where('is_personal', false)->orderBy('name')->get();
        $projects = Project::orderBy('name')->get();
        $company = Auth::user()->company;
        $type = $request->get('type', 'quotation') === 'proforma' ? 'proforma' : 'quotation';

        return view('user.quotations.form', [
            'quotation' => new Quotation([
                'type' => $type,
                'issue_date' => now()->toDateString(),
                'expiry_date' => now()->addDays(30)->toDateString(),
            ]),
            'clients' => $clients,
            'items' => $items,
            'units' => $units,
            'salespersons' => $salespersons,
            'bankAccounts' => $bankAccounts,
            'projects' => $projects,
            'nextNumberPreview' => $type === 'proforma'
                ? $company->proforma_prefix.'-'.str_pad((string) $company->next_proforma_number, 5, '0', STR_PAD_LEFT)
                : $company->quotation_prefix.'-'.str_pad((string) $company->next_quotation_number, 5, '0', STR_PAD_LEFT),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $sendImmediately = $request->boolean('send_immediately');

        $quotation = DB::transaction(function () use ($data) {
            $company = Auth::user()->company;

            $quotation = Quotation::create([
                'client_id' => $data['client_id'],
                'project_id' => $data['project_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'branch_id' => Auth::user()->documentBranchId(),
                'salesperson_id' => $data['salesperson_id'] ?? null,
                'created_by' => Auth::id(),
                'quotation_number' => $company->nextQuotationNumber($data['type']),
                'type' => $data['type'],
                'status' => 'draft',
                'issue_date' => $data['issue_date'],
                'expiry_date' => $data['expiry_date'],
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'advance_received' => $data['type'] === 'proforma' ? ($data['advance_received'] ?? null) : null,
                'currency' => $company->currency,
                'notes' => $data['notes'] ?? null,
                'terms_sections' => $this->normalizeTermsSections($data['terms_sections'] ?? null),
            ]);

            $this->syncItems($quotation, $data['items']);
            $quotation->recalculateTotals();

            return $quotation;
        });

        $status = __('Quotation created.');

        if ($sendImmediately) {
            $this->requestIssue($quotation);
            $status = $quotation->fresh()->status === 'pending_approval'
                ? __('Quotation created and submitted for approval.')
                : __('Quotation created and issued.');
        }

        return redirect()->route('app.quotations.show', $quotation)->with('status', $status);
    }

    public function show(Quotation $quotation)
    {
        $quotation->load('items', 'client', 'project', 'convertedInvoice', 'bankAccount', 'attachments');
        $template = $quotation->company->templateFor($quotation->type, $quotation->client);

        return view('user.quotations.show', compact('quotation', 'template'));
    }

    public function downloadPdf(Quotation $quotation, MpdfRenderer $renderer)
    {
        $pdf = $renderer->render('documents.print.pdf', $quotation->pdfData());

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$quotation->quotation_number.'.pdf"',
        ]);
    }

    public function emailQuotation(Quotation $quotation, \Illuminate\Http\Request $request, MpdfRenderer $renderer, CompanyMailService $mailService)
    {
        if (! $quotation->client) {
            return back()->withErrors(['quotation' => __('This client record no longer exists.')]);
        }

        $recipient = $quotation->client->email;

        if (! $recipient) {
            return back()->withErrors(['quotation' => __('This client has no email address on file. Add one on the client record first.')]);
        }

        $pdfBinary = $renderer->render('documents.print.pdf', $quotation->pdfData());

        $mailService->applyFor($quotation->company);
        $send = \App\Support\EmailRecipients::fromRequest($request, $quotation->client->loadMissing('contacts'));
        Mail::to($send['to'])->cc($send['cc'])->send(new QuotationMail($quotation, $pdfBinary, $send['note']));

        return back()->with('status', __('Quotation emailed to :email.', ['email' => implode(', ', array_merge($send['to'], $send['cc']))]));
    }

    public function edit(Quotation $quotation)
    {
        // Security audit finding D-2: unlike every other document type
        // (Invoice/Bill/CreditNote/DebitNote/PurchaseOrder all block
        // edits once sent/posted), this had no status check at all — a
        // quotation could be edited even after a client digitally
        // accepted it (Quotation carries accepted_at/accepted_signature/
        // accepted_ip) or after it was converted to a real invoice.
        if ($quotation->status !== 'draft') {
            return redirect()->route('app.quotations.show', $quotation)
                ->withErrors(['quotation' => __('Only draft quotations can be edited — this one has already been issued to the client. Create a new quotation instead.')]);
        }

        $quotation->load('items');
        $clients = Client::orderBy('name')->get();
        $items = Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get();
        $units = Unit::orderBy('name')->get();
        $salespersons = Salesperson::where('is_active', true)->orderBy('name')->get();
        $bankAccounts = BankAccount::where('is_active', true)->where('is_personal', false)->orderBy('name')->get();
        $projects = Project::orderBy('name')->get();

        return view('user.quotations.form', compact('quotation', 'clients', 'items', 'units', 'salespersons', 'bankAccounts', 'projects'));
    }

    public function update(Request $request, Quotation $quotation)
    {
        // See edit() — must also be enforced here, not just when loading
        // the form, since this action can be reached directly.
        if ($quotation->status !== 'draft') {
            return redirect()->route('app.quotations.show', $quotation)
                ->withErrors(['quotation' => __('Only draft quotations can be edited — this one has already been issued to the client. Create a new quotation instead.')]);
        }

        $data = $this->validated($request, $quotation);

        DB::transaction(function () use ($quotation, $data) {
            $quotation->update([
                'client_id' => $data['client_id'],
                'project_id' => $data['project_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'salesperson_id' => $data['salesperson_id'] ?? null,
                'issue_date' => $data['issue_date'],
                'expiry_date' => $data['expiry_date'],
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'advance_received' => $quotation->type === 'proforma' ? ($data['advance_received'] ?? null) : null,
                'notes' => $data['notes'] ?? null,
                'terms_sections' => $this->normalizeTermsSections($data['terms_sections'] ?? null),
            ]);

            $quotation->items()->delete();
            $this->syncItems($quotation, $data['items']);
            $quotation->recalculateTotals();
        });

        return redirect()->route('app.quotations.show', $quotation)->with('status', __('Quotation updated.'));
    }

    public function storeAttachment(Request $request, Quotation $quotation)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($quotation->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');

        $quotation->attachments()->create([
            'company_id' => $quotation->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('quotation-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(Quotation $quotation, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === Quotation::class && $attachment->attachable_id === $quotation->id, 404);

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }

    public function destroy(Quotation $quotation)
    {
        if ($quotation->status !== 'draft') {
            return back()->withErrors(['quotation' => __('Only draft quotations can be deleted — this one has already been issued to the client.')]);
        }

        $quotation->delete();

        return redirect()->route('app.quotations.index')->with('status', __('Quotation deleted.'));
    }

    /**
     * Audit finding MEDIUM-15: no list page could act on more than one
     * record at a time. Exports exactly the checked rows, independent of
     * the current filter.
     */
    public function bulkExport(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $quotations = Quotation::with('client')->whereIn('id', $ids)->orderByDesc('issue_date')->orderByDesc('id')->get();

        return $this->csvResponse('quotations-selected.csv', $this->csvHeader(), $quotations->map(fn ($quotation) => $this->csvRow($quotation)));
    }

    /**
     * Mirrors the single-row destroy() above (security audit finding
     * D-2): only a draft quotation can be bulk-deleted. Previously this
     * only skipped 'converted' quotations, which meant a client-accepted
     * or already-issued/rejected quotation could still be bulk-deleted
     * even though the single-row action (once fixed) refuses it —
     * tightened here for consistency, not just converted ones.
     */
    /**
     * The selected quotations as one ZIP of PDFs (up to 50 at a time), each one
     * rendered exactly like its own "Download PDF".
     */
    public function bulkPdf(Request $request, MpdfRenderer $renderer)
    {
        $ids = $this->validatedBulkIds($request);

        if (count($ids) > \App\Support\PdfZip::MAX_FILES) {
            return back()->withErrors(['bulk' => __('Select at most :max documents at a time for a PDF download.', ['max' => \App\Support\PdfZip::MAX_FILES])]);
        }

        $files = [];

        foreach (Quotation::whereIn('id', $ids)->orderBy('id')->get() as $doc) {
            $files[$doc->quotation_number.'.pdf'] = $this->downloadPdf($doc, $renderer)->getContent();
        }

        return \App\Support\PdfZip::download('quotations-pdfs.zip', $files);
    }

    public function bulkDestroy(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $quotations = Quotation::whereIn('id', $ids)->get();

        $deleted = 0;

        foreach ($quotations as $quotation) {
            if ($quotation->status !== 'draft') {
                continue;
            }

            $quotation->delete();
            $deleted++;
        }

        $skipped = $quotations->count() - $deleted;

        return back()->with('status', $skipped > 0
            ? __(':deleted deleted, :skipped skipped — only draft quotations can be bulk deleted.', ['deleted' => $deleted, 'skipped' => $skipped])
            : __(':deleted quotation(s) deleted.', ['deleted' => $deleted]));
    }

    private function validatedBulkIds(Request $request): array
    {
        return $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'];
    }

    private function csvHeader(): array
    {
        return [__('Number'), __('Client'), __('Type'), __('Issue date'), __('Total'), __('Status')];
    }

    private function csvRow(Quotation $quotation): array
    {
        return [
            $quotation->quotation_number,
            $quotation->displayClientName(),
            $quotation->type === 'proforma' ? __('Proforma Invoice') : __('Quotation'),
            $quotation->issue_date->format('Y-m-d'),
            number_format($quotation->total, 2),
            $quotation->status,
        ];
    }

    /**
     * "there is no option to duplicate or copy... quotation" — same
     * client, lines and terms, but a fresh number, today's issue date, a
     * recalculated expiry, and a clean 'draft' status with no
     * acceptance/approval history carried over, matching Invoice's own
     * duplicate().
     */
    public function duplicate(Quotation $quotation)
    {
        $new = $this->cloneAsDraft($quotation, [], null);

        AuditLog::record('quotation.duplicate', $new, __('Duplicated :source as :number', ['source' => $quotation->quotation_number, 'number' => $new->quotation_number]));

        return redirect()->route('app.quotations.edit', $new)->with('status', __('Duplicated as new draft :number — review it before sending.', ['number' => $new->quotation_number]));
    }

    /**
     * A new version of a quotation the client has already seen. The old one
     * is kept, marked "superseded", so the chain (QT-0007, QT-0007-R2, …)
     * stays readable; the new draft is what gets edited and re-issued.
     * Accepted and converted quotations are final, and a superseded one has
     * already been replaced — none of those can be revised.
     */
    public function revise(Quotation $quotation)
    {
        if (! in_array($quotation->status, ['issued', 'rejected', 'expired'], true)) {
            return back()->withErrors(['quotation' => __('Only an issued, rejected or expired quotation can be revised.')]);
        }

        $new = DB::transaction(function () use ($quotation) {
            $rootId = $quotation->revisionRootId();
            $root = $rootId === $quotation->id ? $quotation : Quotation::findOrFail($rootId);
            $next = (int) Quotation::where(fn ($q) => $q->where('id', $rootId)->orWhere('revision_of_id', $rootId))->max('revision_number') + 1;

            $new = $this->cloneAsDraft($quotation, [
                'quotation_number' => $root->quotation_number.'-R'.$next,
                'revision_of_id' => $rootId,
                'revision_number' => $next,
            ], $quotation->type);

            $quotation->update(['status' => 'superseded']);

            return $new;
        });

        AuditLog::record('quotation.revise', $new, __('Revised :source as :number', ['source' => $quotation->quotation_number, 'number' => $new->quotation_number]));

        return redirect()->route('app.quotations.edit', $new)->with('status', __('Revision :number created as a draft — edit it, then issue it. The previous version is kept as superseded.', ['number' => $new->quotation_number]));
    }

    /** Copy of $quotation as a fresh draft; $overrides replace the generated attributes. */
    private function cloneAsDraft(Quotation $quotation, array $overrides, ?string $unused): Quotation
    {
        $company = Auth::user()->company;

        return DB::transaction(function () use ($quotation, $company, $overrides) {
            $itemRows = $quotation->items->map(fn (QuotationItem $item) => [
                'item_id' => $item->item_id,
                'unit_id' => $item->unit_id,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'list_price' => $item->list_price,
                'discount_type' => $item->discount_type,
                'discount_value' => $item->discount_value,
                'cost_price' => $item->cost_price,
                'vat_rate' => $item->vat_rate,
                'is_optional' => $item->is_optional,
            ])->all();

            $validityDays = $quotation->issue_date && $quotation->expiry_date
                ? max(1, $quotation->issue_date->diffInDays($quotation->expiry_date))
                : 30;

            $new = Quotation::create($overrides + [
                'client_id' => $quotation->client_id,
                'project_id' => $quotation->project_id,
                'bank_account_id' => $quotation->bank_account_id,
                'branch_id' => $quotation->branch_id,
                'salesperson_id' => $quotation->salesperson_id,
                'created_by' => Auth::id(),
                'quotation_number' => $company->nextQuotationNumber($quotation->type),
                'type' => $quotation->type,
                'status' => 'draft',
                'issue_date' => now()->toDateString(),
                'expiry_date' => now()->addDays($validityDays)->toDateString(),
                'discount_type' => $quotation->discount_type,
                'discount_value' => $quotation->discount_value,
                'advance_received' => $quotation->advance_received,
                'currency' => $quotation->currency,
                'notes' => $quotation->notes,
                'terms_sections' => $quotation->terms_sections,
            ]);

            $this->syncItems($new, $itemRows);
            $new->recalculateTotals();

            return $new;
        });
    }

    public function send(Quotation $quotation)
    {
        $this->requestIssue($quotation);

        return back()->with('status', $quotation->fresh()->status === 'pending_approval'
            ? __('Quotation submitted for approval.')
            : __('Quotation marked as issued.'));
    }

    public function approveIssuance(Quotation $quotation)
    {
        abort_unless(Auth::user()->hasPermission('approvals'), 403);
        abort_unless($quotation->status === 'pending_approval', 404);

        $quotation->update(['status' => 'issued', 'approved_by' => Auth::id(), 'approved_at' => now()]);

        AuditLog::record('quotation.approve', $quotation, __('Approved quotation :number', ['number' => $quotation->quotation_number]));

        return back()->with('status', __('Quotation approved and issued.'));
    }

    public function rejectIssuance(Request $request, Quotation $quotation)
    {
        abort_unless(Auth::user()->hasPermission('approvals'), 403);
        abort_unless($quotation->status === 'pending_approval', 404);

        $data = $request->validate(['approval_rejection_reason' => ['nullable', 'string', 'max:1000']]);

        $quotation->update([
            'status' => 'draft',
            'approved_by' => Auth::id(),
            'approved_at' => now(),
            'approval_rejection_reason' => $data['approval_rejection_reason'] ?? null,
        ]);

        AuditLog::record('quotation.reject', $quotation, __('Rejected quotation :number', ['number' => $quotation->quotation_number]));

        if ($quotation->created_by) {
            User::find($quotation->created_by)?->notify(new GenericNotification(
                category: 'approvals',
                title: __('Quotation rejected'),
                body: __('Quotation :number was returned to draft for revision.', ['number' => $quotation->quotation_number]),
                url: route('app.quotations.show', $quotation),
                icon: 'quotations',
            ));
        }

        return back()->with('status', __('Quotation rejected — returned to draft.'));
    }

    public function accept(Quotation $quotation)
    {
        if (in_array($quotation->status, ['issued', 'draft'])) {
            $quotation->update(['status' => 'accepted', 'accepted_at' => now(), 'accepted_by_name' => Auth::user()->name]);

            AuditLog::record('quotation.mark_accepted', $quotation, __('Marked quotation :number as accepted', ['number' => $quotation->quotation_number]));
        }

        return back()->with('status', __('Quotation marked as accepted.'));
    }

    /** Staff include or leave out one optional extra (for example after the client says yes by phone). */
    public function toggleOptionalLine(Request $request, Quotation $quotation, int $line)
    {
        if (in_array($quotation->status, ['converted'])) {
            return back()->withErrors(['quotation' => __('A converted quotation can no longer be changed.')]);
        }

        $row = $quotation->items()->where('id', $line)->where('is_optional', true)->firstOrFail();
        $row->update(['optional_accepted' => ! $row->optional_accepted]);

        $quotation->load('items');
        $quotation->recalculateTotals();

        AuditLog::record('quotation.optional_line', $quotation, __(':action optional line ":line" on quotation :number', [
            'action' => $row->optional_accepted ? __('Included') : __('Left out'),
            'line' => $row->description,
            'number' => $quotation->quotation_number,
        ]));

        return back()->with('status', $row->optional_accepted ? __('Optional line included in the total.') : __('Optional line left out of the total.'));
    }

    public function reject(Quotation $quotation)
    {
        if (! in_array($quotation->status, ['converted'])) {
            $quotation->update(['status' => 'rejected']);

            AuditLog::record('quotation.mark_rejected', $quotation, __('Marked quotation :number as rejected', ['number' => $quotation->quotation_number]));
        }

        return back()->with('status', __('Quotation marked as rejected.'));
    }

    public function convertToInvoice(Quotation $quotation)
    {
        if ($quotation->status === 'converted') {
            return back()->withErrors(['quotation' => __('This quotation has already been converted.')]);
        }

        $invoice = DB::transaction(function () use ($quotation) {
            $company = Auth::user()->company;

            $invoice = Invoice::create([
                'client_id' => $quotation->client_id,
                'project_id' => $quotation->project_id,
                'branch_id' => $quotation->branch_id ?? $company->default_branch_id,
                'created_by' => Auth::id(),
                'invoice_number' => $company->nextInvoiceNumber(),
                'type' => 'standard',
                'status' => 'draft',
                'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays(30)->toDateString(),
                'discount_total' => $quotation->discount_total,
                'discount_percent' => $quotation->discount_type === 'percentage' ? $quotation->discount_value : null,
                'currency' => $quotation->currency,
                'notes' => $quotation->notes,
            ]);

            foreach ($quotation->items->filter(fn ($i) => $i->counts())->values() as $sort => $qItem) {
                $invoice->items()->create([
                    'item_id' => $qItem->item_id,
                    'unit_id' => $qItem->unit_id,
                    'description' => $qItem->description,
                    'name_ar' => $qItem->name_ar,
                    'item_description' => $qItem->item_description,
                    'quantity' => $qItem->quantity,
                    'unit_price' => $qItem->unit_price,
                    'list_price' => $qItem->list_price,
                    'discount_type' => $qItem->discount_type,
                    'discount_value' => $qItem->discount_value,
                    'vat_rate' => $qItem->vat_rate,
                    'vat_amount' => $qItem->vat_amount,
                    'line_total' => $qItem->line_total,
                    'sort_order' => $sort,
                ]);
            }

            $invoice->recalculateTotals();

            $quotation->update(['status' => 'converted', 'converted_invoice_id' => $invoice->id]);

            return $invoice;
        });

        return redirect()->route('app.invoices.show', $invoice)->with('status', __('Quotation converted to invoice.'));
    }

    /**
     * Defines (or, before any stage has been invoiced, redefines) this
     * quotation's payment-plan stages — an alternative to convertToInvoice()
     * for a quotation billed in installments (advance + progress payments)
     * rather than one invoice for the full amount. Each stage is invoiced
     * independently later via generateStageInvoice(), so nothing here
     * creates an Invoice yet — EXCEPT the retroactive case below.
     *
     * A quotation already converted via the plain convertToInvoice() path
     * (status='converted', not staged) can still opt into staging after
     * the fact. That single existing invoice already bills 100% of the
     * job, so it can't just sit alongside new stage invoices — it's
     * credited down to stage one's own share via reduceInvoiceToStageOne()
     * and linked as that stage, before any further stages can be raised.
     */
    public function storePaymentPlan(Request $request, Quotation $quotation)
    {
        $isRetroactive = $quotation->status === 'converted' && ! $quotation->is_staged && $quotation->converted_invoice_id;

        abort_unless($quotation->status === 'accepted' || $isRetroactive, 404);

        if ($quotation->paymentPlanIsLocked()) {
            return back()->withErrors(['stages' => __('This payment plan can no longer be edited — one of its stages has already been invoiced.')]);
        }

        $data = $request->validate([
            'stages' => ['required', 'array', 'min:1'],
            'stages.*.description' => ['required', 'string', 'max:255'],
            'stages.*.percentage' => ['required', 'numeric', 'min:0.01', 'max:100'],
        ]);

        $sum = round(collect($data['stages'])->sum(fn ($s) => (float) $s['percentage']), 2);
        if (abs($sum - 100) > 0.01) {
            return back()->withErrors(['stages' => __('Stage percentages must add up to 100% (currently :sum%).', ['sum' => rtrim(rtrim(number_format($sum, 2), '0'), '.')])])->withInput();
        }

        DB::transaction(function () use ($quotation, $data, $isRetroactive) {
            $quotation->paymentPlanStages()->delete();

            $stages = [];
            foreach ($data['stages'] as $i => $stage) {
                $stages[] = $quotation->paymentPlanStages()->create([
                    'company_id' => $quotation->company_id,
                    'sort_order' => $i,
                    'description' => $stage['description'],
                    'percentage' => $stage['percentage'],
                    'created_by' => Auth::id(),
                ]);
            }

            // Normally still 'accepted' here — at least one un-invoiced
            // stage remains, and generateStageInvoice() flips it to
            // 'converted' once every stage is done, matching the
            // fresh-staging path. The one exception is a retroactive
            // single 100% stage: reduceInvoiceToStageOne() immediately
            // links it to the already-existing invoice, so the quotation
            // is already fully stage-invoiced by the time this returns.
            $quotation->update(['is_staged' => true, 'status' => 'accepted']);

            if ($isRetroactive) {
                $this->reduceInvoiceToStageOne($quotation, $stages[0]);
            }

            if ($quotation->fresh()->isFullyStageInvoiced()) {
                $quotation->update(['status' => 'converted']);
            }
        });

        AuditLog::record('quotation.payment_plan_set', $quotation, __('Set up a :count-stage payment plan for :number', ['count' => count($data['stages']), 'number' => $quotation->quotation_number]));

        return back()->with('status', __('Payment plan saved.'));
    }

    /**
     * The retroactive-staging case: the quotation's one existing invoice
     * (from a plain convertToInvoice()) bills 100% of the job. Credits it
     * down to just stage one's share via a Credit Note — the ZATCA-
     * compliant way to reduce an already-issued invoice, rather than
     * editing its total directly — then links it as that stage.
     */
    private function reduceInvoiceToStageOne(Quotation $quotation, QuotationPaymentPlanStage $stage): void
    {
        $invoice = $quotation->convertedInvoice()->firstOrFail();
        $creditAmount = round((float) $invoice->total - $stage->amount(), 2);

        if ($creditAmount > 0.01) {
            $company = $invoice->company;
            $vatRate = $invoice->subtotal > 0
                ? round(((float) $invoice->vat_total / (float) $invoice->subtotal) * 100, 2)
                : 15.0;
            $creditSubtotal = round($creditAmount / (1 + $vatRate / 100), 2);

            $creditNote = CreditNote::create([
                'invoice_id' => $invoice->id,
                'client_id' => $invoice->client_id,
                'branch_id' => $invoice->branch_id,
                'created_by' => Auth::id(),
                'credit_note_number' => $company->nextCreditNoteNumber(),
                'issue_date' => now()->toDateString(),
                'reason' => __('Switched to staged billing — this invoice now covers only stage 1 (":description", :percentage% of :number). See the remaining stages on the quotation.', [
                    'description' => $stage->description,
                    'percentage' => rtrim(rtrim(number_format((float) $stage->percentage, 2), '0'), '.'),
                    'number' => $quotation->quotation_number,
                ]),
                'status' => 'issued',
                'currency' => $invoice->currency,
                'exchange_rate' => $invoice->exchange_rate,
            ]);

            $item = new CreditNoteItem([
                'credit_note_id' => $creditNote->id,
                'description' => __('Adjustment for staged billing — remaining stages of :number', ['number' => $quotation->quotation_number]),
                'quantity' => 1,
                'unit_price' => $creditSubtotal,
                'vat_rate' => $vatRate,
            ]);
            $item->recalculate();
            $item->save();

            $creditNote->recalculateTotals();

            app(LedgerPostingService::class)->postCreditNote($creditNote);

            AuditLog::record('credit_note.create', $creditNote, __('Issued credit note :number for :invoice (switched :quotation to staged billing)', [
                'number' => $creditNote->credit_note_number, 'invoice' => $invoice->invoice_number, 'quotation' => $quotation->quotation_number,
            ]));

            if ($company->zatca_sync_frequency === 'instant') {
                SyncCreditNoteToZatca::dispatch($creditNote->id);
            }
        }

        // creditedTotal() reads the credit note just created above fresh
        // from the database, so balanceDue()/isFullyPaid() already
        // reflect it without needing $invoice->fresh().
        $invoice->update(['status' => $invoice->isFullyPaid() ? 'paid' : 'partially_paid']);

        $stage->update(['invoice_id' => $invoice->id, 'invoiced_at' => now()]);
    }

    /**
     * Raises one draft Invoice for a single payment-plan stage — the
     * stage's percentage share of the quotation's VAT-inclusive total,
     * as one free-text line (a stage bills a portion of the whole job,
     * not particular quotation line items). Once every stage has been
     * invoiced, the quotation is marked converted, matching the
     * single-invoice path's terminal state.
     */
    public function generateStageInvoice(Quotation $quotation, QuotationPaymentPlanStage $stage)
    {
        abort_unless($stage->quotation_id === $quotation->id, 404);

        if ($stage->invoice_id) {
            return back()->withErrors(['stage' => __('This stage has already been invoiced.')]);
        }

        $invoice = DB::transaction(function () use ($quotation, $stage) {
            $company = Auth::user()->company;

            // The quotation's own blended VAT rate (vat_total / subtotal),
            // so a stage invoice's VAT split matches the quotation's own
            // rate even though the stage is one lump-sum line, not a copy
            // of individual quotation items.
            $vatRate = $quotation->subtotal > 0
                ? round(((float) $quotation->vat_total / (float) $quotation->subtotal) * 100, 2)
                : 15.0;

            $stageTotal = $stage->amount();
            $stageSubtotal = round($stageTotal / (1 + $vatRate / 100), 2);
            $stageVat = round($stageTotal - $stageSubtotal, 2);

            $invoice = Invoice::create([
                'client_id' => $quotation->client_id,
                'project_id' => $quotation->project_id,
                'quotation_id' => $quotation->id,
                'branch_id' => $quotation->branch_id ?? $company->default_branch_id,
                'created_by' => Auth::id(),
                'invoice_number' => $company->nextInvoiceNumber(),
                'type' => 'standard',
                'status' => 'draft',
                'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays(30)->toDateString(),
                'currency' => $quotation->currency,
                'notes' => __('Stage :order of :count — :description (:percentage% of :number).', [
                    'order' => $stage->sort_order + 1,
                    'count' => $quotation->paymentPlanStages()->count(),
                    'description' => $stage->description,
                    'percentage' => rtrim(rtrim(number_format((float) $stage->percentage, 2), '0'), '.'),
                    'number' => $quotation->quotation_number,
                ]),
            ]);

            $invoice->items()->create([
                'description' => $stage->description,
                'quantity' => 1,
                'unit_price' => $stageSubtotal,
                'vat_rate' => $vatRate,
                'vat_amount' => $stageVat,
                'line_total' => $stageSubtotal,
                'sort_order' => 0,
            ]);

            $invoice->recalculateTotals();

            $stage->update(['invoice_id' => $invoice->id, 'invoiced_at' => now()]);

            if ($quotation->fresh()->isFullyStageInvoiced()) {
                $quotation->update(['status' => 'converted']);
            }

            return $invoice;
        });

        AuditLog::record('quotation.stage_invoice_generated', $quotation, __('Generated invoice :invoice for stage ":description" of :number', [
            'invoice' => $invoice->invoice_number, 'description' => $stage->description, 'number' => $quotation->quotation_number,
        ]));

        return redirect()->route('app.invoices.show', $invoice)->with('status', __('Stage invoice generated.'));
    }

    /**
     * The gate every "issue this quotation" path funnels through: above
     * the company's quotation approval threshold, this parks it in
     * pending_approval and notifies approvers instead of issuing it.
     */
    private function requestIssue(Quotation $quotation): void
    {
        if ($quotation->status !== 'draft') {
            return;
        }

        if ($quotation->company->quotationRequiresApproval((float) $quotation->total)) {
            $quotation->update(['status' => 'pending_approval']);
            $this->notifyApprovers($quotation);

            return;
        }

        $quotation->update(['status' => 'issued']);
    }

    private function notifyApprovers(Quotation $quotation): void
    {
        User::where('company_id', $quotation->company_id)
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('approvals'))
            ->each(fn (User $user) => $user->notify(new GenericNotification(
                category: 'approvals',
                title: __('Quotation awaiting approval'),
                body: __(':amount :currency for :client', ['amount' => number_format($quotation->total, 2), 'currency' => $quotation->currency, 'client' => $quotation->displayClientName()]),
                url: route('app.quotations.show', $quotation),
                icon: 'quotations',
            )));
    }

    private function syncItems(Quotation $quotation, array $items): void
    {
        // See InvoiceController::syncItems — array_values() re-ranks by
        // submission order so drag-reordered rows persist in their new
        // position rather than the index they were first created with.
        foreach (array_values($items) as $sort => $row) {
            $itemId = $row['item_id'] ?? null;

            // "products will save in database that's quotation or
            // performa invoice created" — a freeform line (no item_id,
            // just typed text) previously vanished into this one
            // quotation/proforma only. Now it's also saved into the
            // Items catalog, so it's a pickable item next time instead
            // of being retyped — matched by name per company so quoting
            // the same product twice doesn't create a duplicate catalog
            // entry.
            if (! $itemId && trim((string) ($row['description'] ?? '')) !== '') {
                $itemId = $this->findOrCreateCatalogItem($quotation->company_id, $row)->id;
            }

            // See InvoiceController::syncItems — freezes the item's Arabic
            // name/description so later product edits don't rewrite this
            // quotation's historical display.
            $item = $itemId ? Item::find($itemId) : null;

            $line = new QuotationItem([
                'quotation_id' => $quotation->id,
                'item_id' => $itemId,
                'unit_id' => $row['unit_id'] ?? null,
                'description' => $row['description'],
                'name_ar' => $item?->name_ar,
                'item_description' => $item?->description,
                'quantity' => $row['quantity'],
                'unit_price' => $row['unit_price'],
                'list_price' => $row['list_price'] ?? null,
                'discount_type' => $row['discount_type'] ?? null,
                'discount_value' => $row['discount_value'] ?? null,
                'cost_price' => $row['cost_price'] ?? null,
                'vat_rate' => $row['vat_rate'] ?? TaxRate::defaultRate($quotation->company_id),
                'sort_order' => $sort,
                'is_optional' => ! empty($row['is_optional']),
                'optional_accepted' => ! empty($row['is_optional']) && ! empty($row['optional_accepted']),
            ]);
            $line->recalculate();
            $line->save();
        }
    }

    /**
     * Looked up by name (case-insensitive, scoped to the company) before
     * creating anything — quoting "Bulk, shaft seal HQQE" on two separate
     * proformas must land on the same catalog item, not spawn a second
     * one. Seeded as a non-stock-tracked service by default (matching
     * how this app's own real-operator catalogs — e.g.
     * ZubaidiProductsSeeder — model spare parts billed on a maintenance
     * job rather than warehouse inventory): a typed quotation line was
     * never going to carry stock-tracking details like a reorder point,
     * and the operator can convert it to a tracked physical item in
     * Settings afterward if that's what they actually want.
     *
     * base_unit_id is seeded from the row's own unit_id (already
     * validated as belonging to this company — see validated() below)
     * when the freeform line had one chosen. Leaving this out let
     * Item::booted()'s creating hook silently fall back to the
     * company's default Piece unit instead — so a freeform line typed
     * and quoted in, say, "Box" would auto-create an item whose only
     * configured unit is Pcs, and reopening the draft to edit it then
     * showed the line locked to Pcs with no way to pick Box back: the
     * unit the quotation itself still stores was simply absent from the
     * newly-created item's own unit list, which is all the edit form's
     * picker offers once a line has a catalog item_id.
     */
    private function findOrCreateCatalogItem(int $companyId, array $row): Item
    {
        $name = trim($row['description']);

        $existing = Item::where('company_id', $companyId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        if ($existing) {
            return $existing;
        }

        return Item::create([
            'company_id' => $companyId,
            'name' => $name,
            'item_type' => 'service',
            'unit_price' => $row['unit_price'] ?? 0,
            'vat_rate' => $row['vat_rate'] ?? TaxRate::defaultRate($companyId),
            'is_active' => true,
            'track_inventory' => false,
            'base_unit_id' => $row['unit_id'] ?? null,
        ]);
    }

    private function validated(Request $request, ?Quotation $existing = null): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'client_id' => ['required', Rule::exists('clients', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'salesperson_id' => ['nullable', Rule::exists('salespersons', 'id')->where('company_id', $companyId)],
            'type' => ['required', 'in:quotation,proforma'],
            'issue_date' => ['required', 'date'],
            'expiry_date' => ['required', 'date', 'after_or_equal:issue_date'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'advance_received' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.unit_id' => ['nullable', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['nullable', 'in:fixed,percent'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'items.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.is_optional' => ['nullable', 'boolean'],
            'items.*.optional_accepted' => ['nullable', 'boolean'],
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            // A dedicated bilingual Terms & Conditions page, separate
            // from the plain `notes` field above — "my terms have more
            // data" than notes' 2000-char cap, and have no language
            // split there at all. Each paragraph gets its own generous
            // but bounded cap (not unlimited) purely as an abuse guard;
            // terms_sections is a JSON column with no real storage
            // limit otherwise.
            'terms_sections' => ['nullable', 'array'],
            'terms_sections.*.title_en' => ['nullable', 'string', 'max:255'],
            'terms_sections.*.title_ar' => ['nullable', 'string', 'max:255'],
            'terms_sections.*.paragraphs' => ['nullable', 'array'],
            'terms_sections.*.paragraphs.*.heading_en' => ['nullable', 'string', 'max:255'],
            'terms_sections.*.paragraphs.*.heading_ar' => ['nullable', 'string', 'max:255'],
            'terms_sections.*.paragraphs.*.body_en' => ['nullable', 'string', 'max:10000'],
            'terms_sections.*.paragraphs.*.body_ar' => ['nullable', 'string', 'max:10000'],
        ]);

        $data['items'] = \App\Support\LineDiscount::normalizeRows($data['items'] ?? [], Auth::user()->company->allowsLineDiscounts($existing));
        \App\Support\DiscountLimit::enforce(Auth::user(), $data['items'], $data['discount_type'] ?? null, $data['discount_value'] ?? null);
        \App\Support\BelowCostWarning::flash(Auth::user(), $data['items'], $data['discount_type'] ?? null, $data['discount_value'] ?? null);

        return $data;
    }

    /**
     * Strips any section with no title and no real paragraph content
     * (and any paragraph with no heading and no body within a kept
     * section) — the form's own "Add section"/"Add paragraph" buttons
     * can leave empty rows behind if the user removes text they typed,
     * and pdfData()/the browser preview both treat "there's at least
     * one section" as "show the Terms and Conditions page", so a fully
     * blank section left in would render an empty numbered heading
     * with nothing under it.
     */
    private function normalizeTermsSections(?array $sections): array
    {
        if (! $sections) {
            return [];
        }

        return collect($sections)
            ->map(function (array $section) {
                $paragraphs = collect($section['paragraphs'] ?? [])
                    ->filter(fn ($p) => trim((string) ($p['heading_en'] ?? '')) !== ''
                        || trim((string) ($p['heading_ar'] ?? '')) !== ''
                        || trim((string) ($p['body_en'] ?? '')) !== ''
                        || trim((string) ($p['body_ar'] ?? '')) !== '')
                    ->map(fn ($p) => [
                        'heading_en' => trim((string) ($p['heading_en'] ?? '')) ?: null,
                        'heading_ar' => trim((string) ($p['heading_ar'] ?? '')) ?: null,
                        'body_en' => trim((string) ($p['body_en'] ?? '')),
                        'body_ar' => trim((string) ($p['body_ar'] ?? '')),
                    ])
                    ->values()
                    ->all();

                return [
                    'title_en' => trim((string) ($section['title_en'] ?? '')),
                    'title_ar' => trim((string) ($section['title_ar'] ?? '')),
                    'paragraphs' => $paragraphs,
                ];
            })
            ->filter(fn ($section) => $section['title_en'] !== '' || $section['title_ar'] !== '' || $section['paragraphs'] !== [])
            ->values()
            ->all();
    }
}
