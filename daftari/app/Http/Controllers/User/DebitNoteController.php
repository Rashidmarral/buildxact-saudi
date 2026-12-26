<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Jobs\SyncDebitNoteToZatca;
use App\Models\AuditLog;
use App\Models\DebitNote;
use App\Models\DebitNoteItem;
use App\Models\Invoice;
use App\Services\ApprovalChainService;
use App\Services\Accounting\LedgerPostingService;
use App\Services\MpdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Sales-side Debit Note — the mirror of Credit Note: raises what a
 * customer owes on top of an already-issued invoice (an under-billed
 * charge, a price correction) instead of reducing it. A real
 * ZATCA-regulated document (InvoiceTypeCode 383), unlike Purchase Return
 * which is a buyer-side adjustment ZATCA never regulates.
 */
class DebitNoteController extends Controller
{
    use ResolvesPerPage;
    use \App\Http\Controllers\User\Concerns\EmailsClientDocuments;

    private const ELIGIBLE_STATUSES = ['sent', 'partially_paid', 'paid', 'overdue'];

    public function index(Request $request)
    {
        $debitNotes = DebitNote::with('client', 'invoice')
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        return view('user.debit-notes.index', compact('debitNotes'));
    }

    public function eligibleInvoices(Request $request)
    {
        $search = trim((string) $request->query('q'));

        $invoices = Invoice::with('client')
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->when($search !== '', fn ($q) => $q->where(fn ($q2) => $q2
                ->where('invoice_number', 'like', "%{$search}%")
                ->orWhereHas('client', fn ($q3) => $q3->where('name', 'like', "%{$search}%"))))
            ->latest('issue_date')
            ->take(20)
            ->get()
            ->map(fn ($invoice) => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'client_name' => $invoice->displayClientName(),
                'issue_date' => $invoice->issue_date->format('Y-m-d'),
                'total' => number_format($invoice->total, 2),
            ])
            ->values();

        return response()->json($invoices);
    }

    public function create(Request $request)
    {
        $invoiceId = $request->query('invoice_id');

        if (! $invoiceId) {
            return view('user.debit-notes.select-invoice');
        }

        $invoice = Invoice::with(['items.item', 'client', 'branch'])->findOrFail($invoiceId);

        if (! in_array($invoice->status, self::ELIGIBLE_STATUSES, true)) {
            return redirect()->route('app.debit-notes.create')->withErrors(['invoice' => __('This invoice is no longer eligible for a debit note.')]);
        }

        $company = Auth::user()->company;

        return view('user.debit-notes.form', [
            'invoice' => $invoice,
            'nextNumberPreview' => $company->debit_note_prefix.'-'.str_pad((string) $company->next_debit_note_number, 5, '0', STR_PAD_LEFT),
        ]);
    }

    public function store(Request $request)
    {
        // Security audit finding M-23: bare, unscoped exists rule — "safe"
        // today only because it's re-fetched through Invoice::findOrFail()
        // below (404s instead of failing validation cleanly).
        $data = $request->validate([
            'invoice_id' => ['required', Rule::exists('invoices', 'id')->where('company_id', Auth::user()->company_id)],
            'issue_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'reason_type' => ['nullable', Rule::in(DebitNote::REASON_TYPES)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $invoice = Invoice::findOrFail($data['invoice_id']);

        if (! in_array($invoice->status, self::ELIGIBLE_STATUSES, true)) {
            return back()->withErrors(['invoice' => __('This invoice is no longer eligible for a debit note.')])->withInput();
        }

        $debitNote = DB::transaction(function () use ($data, $invoice) {
            $company = Auth::user()->company;

            $debitNote = DebitNote::create([
                'invoice_id' => $invoice->id,
                'client_id' => $invoice->client_id,
                'branch_id' => $invoice->branch_id,
                'created_by' => Auth::id(),
                'debit_note_number' => $company->nextDebitNoteNumber(),
                'issue_date' => $data['issue_date'],
                'reason' => $data['reason'] ?? null,
                'reason_type' => $data['reason_type'] ?? null,
                'status' => 'issued',
                'currency' => $invoice->currency,
                'exchange_rate' => $invoice->exchange_rate,
            ]);

            foreach ($data['items'] as $row) {
                $item = new DebitNoteItem([
                    'debit_note_id' => $debitNote->id,
                    'description' => $row['description'],
                    'quantity' => $row['quantity'],
                    'unit_price' => $row['unit_price'],
                    'vat_rate' => $row['vat_rate'],
                ]);
                $item->recalculate();
                $item->save();
            }

            $debitNote->recalculateTotals();

            // Audit finding GL-03: posting used to commit outside this
            // transaction — a ledger-posting failure left a fully issued,
            // numbered debit note permanently on the books with no
            // corresponding journal entry. Posting inside the same
            // transaction means a failure here rolls back the note too.
            app(LedgerPostingService::class)->postDebitNote($debitNote);

            // The extra charge is owed on this invoice (Invoice::balanceDue()
            // includes it), so a settled invoice is open again — otherwise it
            // keeps saying "paid" and never ages into overdue or dunning.
            if ($invoice->status === 'paid') {
                $invoice->update(['status' => 'partially_paid']);
            }

            return $debitNote;
        });

        AuditLog::record('debit_note.create', $debitNote, __('Issued debit note :number', ['number' => $debitNote->debit_note_number]));

        if ($debitNote->company->zatca_sync_frequency === 'instant') {
            SyncDebitNoteToZatca::dispatch($debitNote->id);
        }

        return redirect()->route('app.debit-notes.show', $debitNote)->with('status', __('Debit note issued.'));
    }

    public function show(DebitNote $debitNote)
    {
        $debitNote->load('items', 'client', 'invoice');
        $template = $debitNote->company->templateFor('invoice', $debitNote->client);

        return view('user.debit-notes.show', compact('debitNote', 'template'));
    }

    public function pdfBinary(DebitNote $debitNote, MpdfRenderer $renderer): string
    {
        $debitNote->load('items', 'client', 'invoice');

        $doc = [
            'type_label' => __('Debit Note'),
            'type_label_ar' => 'إشعار مدين',
            'number' => $debitNote->debit_note_number,
            'date_label' => __('Issued'),
            'date' => $debitNote->issue_date,
            // Same instant ZatcaXmlGenerator uses for cbc:IssueTime.
            'issue_time' => $debitNote->created_at,
            'ref_no' => $debitNote->invoice->invoice_number,
            'party_label' => __('Debit to'),
            'party_label_ar' => 'العميل',
            'party' => $debitNote->client,
            'qr_code' => $debitNote->qr_code,
            'zatca_status' => $debitNote->zatcaDebitNoteLogs()->whereIn('status', ['cleared', 'reported'])->latest('id')->value('status'),
            'lines' => $debitNote->items,
            'subtotal' => $debitNote->subtotal,
            'vat_total' => $debitNote->vat_total,
            'total' => $debitNote->total,
            'notes' => $debitNote->reasonTypeLabel()
                ? $debitNote->reasonTypeLabel().($debitNote->reason ? ' — '.$debitNote->reason : '')
                : $debitNote->reason,
        ];

        $pdf = $renderer->render('documents.print.pdf', [
            'doc' => $doc,
            'company' => $debitNote->company,
            'template' => $debitNote->company->templateFor('invoice', $debitNote->client),
        ]);

        return $pdf;
    }

    public function downloadPdf(DebitNote $debitNote, MpdfRenderer $renderer)
    {
        $pdf = $this->pdfBinary($debitNote, $renderer);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$debitNote->debit_note_number.'.pdf"',
        ]);
    }

    public function email(DebitNote $debitNote, MpdfRenderer $renderer)
    {
        if ($debitNote->status === 'void') {
            return back()->withErrors(['email' => __('A voided debit note cannot be emailed.')]);
        }

        $debitNote->load('items', 'client', 'invoice');

        return $this->emailToClient($debitNote, __('Debit Note'), $debitNote->debit_note_number, $this->pdfBinary($debitNote, $renderer), [
            __('Issued') => $debitNote->issue_date->format('Y-m-d'),
            __('Against invoice') => $debitNote->invoice?->invoice_number ?? '—',
            __('Total') => \App\Support\Money::format($debitNote->total),
        ], 'debit_note.email');
    }

    public function downloadXml(DebitNote $debitNote)
    {
        $log = $debitNote->zatcaDebitNoteLogs()->whereIn('status', ['cleared', 'reported'])->latest('id')->first();

        if (! $log || ! $log->xml_payload) {
            return back()->withErrors(['debit_note' => __('This debit note has not been cleared or reported to ZATCA yet — there is no signed XML to download.')]);
        }

        return response($log->xml_payload, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => 'attachment; filename="'.$debitNote->debit_note_number.'.xml"',
        ]);
    }

    public function void(DebitNote $debitNote, LedgerPostingService $ledger, Request $request)
    {
        if ($debitNote->status === 'void') {
            return back();
        }

        $reason = \App\Support\VoidReason::resolve($request, $debitNote->company);

        if ($debitNote->isZatcaSynced()) {
            return back()->withErrors(['debit_note' => __('This debit note has been cleared/reported to ZATCA and is now part of an immutable tax record — it can no longer be voided.')]);
        }

        // Mirrors CreditNoteController::void()'s own guard — same reasoning:
        // reuses the 'invoice' chain type rather than a separate one, since
        // both document types are regulated under the same sales-side ZATCA
        // approval configuration, only active once a company has actually
        // configured one (Settings → Approvals); unchanged otherwise.
        $chain = app(ApprovalChainService::class);
        $seniorStep = $chain->highestConfiguredStep('invoice');

        if ($seniorStep && ! $chain->userHoldsStepRole($seniorStep, Auth::user())) {
            return back()->withErrors(['debit_note' => __('Voiding a debit note requires :role sign-off.', ['role' => $seniorStep->role?->name])]);
        }

        DB::transaction(function () use ($debitNote, $ledger) {
            $ledger->reverse($debitNote->company, 'debit_note', $debitNote->id, __('Debit note :number voided', ['number' => $debitNote->debit_note_number]));
            $debitNote->update(['status' => 'void']);

            // Voiding the extra charge may leave the invoice fully settled again.
            $invoice = Invoice::find($debitNote->invoice_id);
            if ($invoice && $invoice->status === 'partially_paid' && (float) $invoice->amount_paid > 0.004 && $invoice->balanceDue() <= 0.004) {
                $invoice->update(['status' => 'paid']);
            }
        });

        AuditLog::record('debit_note.void', $debitNote, \App\Support\VoidReason::describe(__('Voided debit note :number', ['number' => $debitNote->debit_note_number]), $reason), null, null, $reason ? ['reason' => $reason] : null);

        return back()->with('status', __('Debit note voided.'));
    }
}
