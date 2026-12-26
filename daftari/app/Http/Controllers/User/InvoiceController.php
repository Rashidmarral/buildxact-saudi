<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Jobs\SyncInvoiceToZatca;
use App\Mail\InvoiceMail;
use App\Models\AdvanceCreditPortion;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\CostCenterLink;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PrepaymentInvoice;
use App\Models\Project;
use App\Models\Salesperson;
use App\Models\SmsConfig;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Webhook;
use App\Models\WhatsappConfig;
use App\Notifications\GenericNotification;
use App\Rules\VatRateMatchesLinkedTaxRate;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Sales\ClientBalanceService;
use App\Services\ApprovalChainService;
use App\Services\CompanyMailService;
use App\Services\MpdfRenderer;
use App\Services\SmsService;
use App\Services\WhatsAppService;
use App\Support\Currencies;
use App\Support\Money;
use App\Support\RecordRetentionPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    use EnforcesStorageQuota, ExportsCsv, ResolvesPerPage;

    /**
     * "2 main users like Ashiq and Rizwan, same company, 2 different
     * business, each generate invoice for their own use — how can i
     * tackle at the end who have what invoices" — a Salesperson tag was
     * already a working field on every invoice (see the form), just with
     * no way to filter by it afterward. Adds that filter plus a
     * count/total/VAT subtotal over exactly what's filtered (issued
     * invoices only — draft/cancelled never counted as real revenue,
     * matching ReportController::vat()'s own exclusion), so each of them
     * can see their own invoices and VAT collected without the other's
     * mixed in.
     */
    public function index(Request $request)
    {
        // QA follow-up finding: balanceDue() sums 3-4 relations per
        // invoice (creditNotes, advanceCreditApplications,
        // prepaymentInvoiceApplications, appliesPrepaymentInvoice) —
        // every call used to query fresh, so both this page (25 rows)
        // and the CSV export (every matching row, via ->lazy() below)
        // issued several extra queries per row. Eager-loading them here
        // lets Invoice's own total methods sum the already-loaded
        // collections instead.
        $query = Invoice::with('client', 'salesperson', 'creditNotes', 'debitNotes', 'advanceCreditApplications', 'prepaymentInvoiceApplications', 'appliesPrepaymentInvoice')
            // "Unpaid" isn't its own stored status (see
            // invoices.partials.status-badge) — it's a sent invoice with
            // nothing paid against it yet, so filtering by it means the
            // same thing the badge itself now shows.
            ->when($request->status, fn ($q, $status) => $status === 'unpaid'
                ? $q->where('status', 'sent')->where('amount_paid', '<=', 0)
                : $q->where('status', $status))
            ->when($request->filled('salesperson_id'), fn ($q) => $q->where('salesperson_id', $request->integer('salesperson_id')))
            // "Global Billing: cross-project filtered view of project
            // invoices" — lets the project Billing tab link out to "every
            // invoice for this project" without a second invoice list page.
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->integer('project_id')))
            ->orderByDesc('issue_date')
            ->orderByDesc('id');

        \App\Support\ListSearch::apply($query, $request->query('search'), ['invoice_number','notes'], ['client' => ['name', 'name_ar']]);
        \App\Models\Tag::filter($query, $request->query('tag'), 'invoice');

        if ($request->query('export') === 'csv') {
            // QA audit finding: ->get() materialized every matching
            // invoice into memory at once before mapping to CSV rows —
            // fine at normal scale, but a real memory-exhaustion crash
            // once a company's invoice count reaches the tens of
            // thousands. ->lazy() fetches in bounded chunks (eager
            // loading included) and streams each chunk straight into
            // csvResponse()'s own streamed download, so memory stays
            // flat regardless of how many invoices match.
            return $this->csvResponse('invoices.csv', $this->csvHeader(), $query->lazy()->map(fn ($invoice) => $this->csvRow($invoice)));
        }

        $salespersonTotals = null;
        if ($request->filled('salesperson_id')) {
            $counted = (clone $query)->issued()->get();
            $base = Auth::user()->company->currency;
            // In the base currency throughout: a foreign-currency invoice
            // converts at its own booking rate instead of adding USD to SAR.
            $salespersonTotals = [
                'count' => $counted->count(),
                'total' => round((float) $counted->sum(fn (Invoice $i) => $i->totalInBase($base)), 2),
                'vat' => round((float) $counted->sum(fn (Invoice $i) => (float) $i->vat_total * $i->rateToBase($base)), 2),
                'foreignCount' => $counted->filter(fn (Invoice $i) => $i->rateToBase($base) !== 1.0)->count(),
            ];
        }

        $invoices = $query->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.invoices.index', [
            'invoices' => $invoices,
            'salespersons' => Salesperson::where('is_active', true)->orderBy('name')->get(),
            'salespersonTotals' => $salespersonTotals,
        ]);
    }

    /**
     * Audit finding MEDIUM-15: list pages had no way to act on more than
     * one record at a time. Exports exactly the checked rows (independent
     * of whatever filter is applied), distinct from the existing
     * ?export=csv above which exports everything matching the filter.
     */
    public function bulkExport(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $invoices = Invoice::with('client', 'creditNotes', 'debitNotes', 'advanceCreditApplications', 'prepaymentInvoiceApplications', 'appliesPrepaymentInvoice')->whereIn('id', $ids)->orderByDesc('issue_date')->orderByDesc('id')->lazy();

        return $this->csvResponse('invoices-selected.csv', $this->csvHeader(), $invoices->map(fn ($invoice) => $this->csvRow($invoice)));
    }

    /**
     * The selected invoices as one ZIP of PDFs (up to 50 at a time), each one
     * rendered exactly like its own "Download PDF".
     */
    public function bulkPdf(Request $request, MpdfRenderer $renderer)
    {
        $ids = $this->validatedBulkIds($request);

        if (count($ids) > \App\Support\PdfZip::MAX_FILES) {
            return back()->withErrors(['bulk' => __('Select at most :max documents at a time for a PDF download.', ['max' => \App\Support\PdfZip::MAX_FILES])]);
        }

        $files = [];

        foreach (Invoice::whereIn('id', $ids)->orderBy('id')->get() as $doc) {
            $files[$doc->invoice_number.'.pdf'] = $this->downloadPdf($doc, $renderer)->getContent();
        }

        return \App\Support\PdfZip::download('invoices-pdfs.zip', $files);
    }

    public function bulkDestroy(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $invoices = Invoice::whereIn('id', $ids)->get();

        $deleted = 0;

        foreach ($invoices as $invoice) {
            if ($invoice->isZatcaLocked() || $invoice->status !== 'draft') {
                continue;
            }

            $number = $invoice->invoice_number;
            $invoice->delete();
            AuditLog::record('invoice.delete', null, __('Deleted draft invoice :number', ['number' => $number]), companyId: $invoice->company_id);
            $deleted++;
        }

        $skipped = $invoices->count() - $deleted;

        return back()->with('status', $skipped > 0
            ? __(':deleted deleted, :skipped skipped — only draft, non-ZATCA-locked invoices can be bulk deleted.', ['deleted' => $deleted, 'skipped' => $skipped])
            : __(':deleted invoice(s) deleted.', ['deleted' => $deleted]));
    }

    /** Most invoices one bulk send will render and mail in a single request. */
    private const BULK_MAIL_LIMIT = 25;

    /** Emails the PDF of each selected issued invoice to its client. */
    public function bulkEmail(Request $request, MpdfRenderer $renderer, CompanyMailService $mailService)
    {
        $invoices = Invoice::with('client', 'company')->whereIn('id', $this->validatedBulkIds($request))->get();

        if ($invoices->count() > self::BULK_MAIL_LIMIT) {
            return back()->withErrors(['invoice' => __('Select at most :n invoices at a time to email.', ['n' => self::BULK_MAIL_LIMIT])]);
        }

        $sent = 0;
        $skipped = [];

        foreach ($invoices as $invoice) {
            $why = match (true) {
                in_array($invoice->status, ['draft', 'cancelled', 'pending_approval'], true) => __('not issued'),
                ! $invoice->client?->email => __('client has no email'),
                $invoice->requiresZatcaClearanceBeforeDelivery() => __('not yet cleared by ZATCA'),
                default => null,
            };

            if ($why) {
                $skipped[] = $invoice->invoice_number.' ('.$why.')';

                continue;
            }

            $mailService->applyFor($invoice->company);
            Mail::to($invoice->client->email)->send(new InvoiceMail($invoice, $renderer->render('documents.print.pdf', $invoice->pdfData())));
            $sent++;
        }

        AuditLog::record('invoice.bulk_email', null, __('Emailed :n invoice(s) in bulk', ['n' => $sent]));

        return back()->with('status', __(':n invoice(s) emailed.', ['n' => $sent]).($skipped ? ' '.__('Skipped: :list.', ['list' => implode(', ', $skipped)]) : ''));
    }

    /** Sends a payment reminder for each selected overdue invoice, whatever its place on the automatic ladder. */
    public function bulkRemind(Request $request, CompanyMailService $mailService)
    {
        $invoices = Invoice::with('client', 'company')->whereIn('id', $this->validatedBulkIds($request))->get();
        $ladder = app(\App\Console\Commands\SendOverdueInvoiceReminders::class);

        $sent = 0;
        $skipped = [];

        foreach ($invoices as $invoice) {
            $why = match (true) {
                $invoice->disputed_at !== null => __('disputed'),
                ! $invoice->isOverdue() => __('not overdue'),
                ! $invoice->client?->email => __('client has no email'),
                default => null,
            };

            if ($why) {
                $skipped[] = $invoice->invoice_number.' ('.$why.')';

                continue;
            }

            $tier = $ladder->tierFor($invoice->daysOverdue()) ?? 1;
            $mailService->applyFor($invoice->company);
            Mail::to($invoice->client->email)->send(new \App\Mail\OverdueInvoiceReminderMail($invoice, $tier));
            $invoice->update(['last_reminder_sent_at' => now(), 'last_reminder_tier' => max($tier, (int) $invoice->last_reminder_tier)]);
            $sent++;
        }

        AuditLog::record('invoice.bulk_remind', null, __('Sent :n payment reminder(s) in bulk', ['n' => $sent]));

        return back()->with('status', __(':n reminder(s) sent.', ['n' => $sent]).($skipped ? ' '.__('Skipped: :list.', ['list' => implode(', ', $skipped)]) : ''));
    }

    private function validatedBulkIds(Request $request): array
    {
        return $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'];
    }

    private function csvHeader(): array
    {
        return [__('Invoice'), __('Client'), __('Date'), __('Total'), __('Balance due'), __('Status')];
    }

    private function csvRow(Invoice $invoice): array
    {
        return [
            $invoice->invoice_number,
            $invoice->displayClientName(),
            $invoice->issue_date->format('Y-m-d'),
            number_format($invoice->total, 2),
            number_format($invoice->balanceDue(), 2),
            $invoice->status,
        ];
    }

    public function create()
    {
        $company = Auth::user()->company;

        return view('user.invoices.form', [
            'invoice' => new Invoice(['issue_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'currency' => $company->currency, 'exchange_rate' => 1]),
            'clients' => Client::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'salespersons' => Salesperson::where('is_active', true)->orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->where('is_personal', false)->orderBy('name')->get(),
            'warehouses' => Warehouse::orderBy('name')->get(),
            'currencies' => Currencies::catalog(),
            'availablePrepaymentInvoices' => PrepaymentInvoice::with('client')
                ->where('status', 'issued')
                ->whereDoesntHave('appliedToInvoice')
                ->orderByDesc('issue_date')
                ->get(),
            'nextNumberPreview' => $this->nextNumberPreview($company),
            'defaultPaymentTermsDays' => $company->default_payment_terms_days ?? 30,
        ]);
    }

    public function store(Request $request, LedgerPostingService $ledger)
    {
        if (Auth::user()->company->hasReachedPlanLimit('invoices')) {
            return back()->withErrors(['plan_limit' => __('You have reached your plan\'s monthly invoice limit. Upgrade your plan to create more invoices this billing period.')])->withInput();
        }

        $data = $this->validated($request);
        $sendImmediately = $request->boolean('send_immediately');
        $paymentStatus = $data['payment_status'] ?? 'unpaid';
        // A cash-sale-style invoice ("this was already paid when I wrote
        // it") needs a real InvoicePayment recorded, not just a label.
        $wantsPayment = in_array($paymentStatus, ['paid', 'partially_paid'], true);

        $invoice = DB::transaction(function () use ($data, $paymentStatus) {
            $company = Auth::user()->company;
            $subtotal = collect($data['items'])->sum(fn ($row) => $row['quantity'] * $row['unit_price']);
            $retentionAmount = round($subtotal * (($data['retention_rate'] ?? 0) / 100), 2);

            $invoice = Invoice::create([
                'client_id' => $data['client_id'],
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'branch_id' => Auth::user()->documentBranchId(),
                'salesperson_id' => $data['salesperson_id'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'applies_prepayment_invoice_id' => $data['applies_prepayment_invoice_id'] ?? null,
                'created_by' => Auth::id(),
                'invoice_number' => $company->nextInvoiceNumber(),
                'type' => $data['type'],
                'status' => 'draft',
                'issue_date' => $data['issue_date'],
                'due_date' => $data['due_date'] ?? null,
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'retention_rate' => $data['retention_rate'] ?? 0,
                'retention_amount' => $retentionAmount,
                'currency' => $data['currency'] ?? $company->currency,
                'exchange_rate' => ($data['currency'] ?? $company->currency) === $company->currency ? 1 : ($data['exchange_rate'] ?? 1),
                'notes' => $data['notes'] ?? null,
                'customer_po' => $data['customer_po'] ?? null,
                'early_discount_percent' => $company->early_payment_discount_enabled ? ($data['early_discount_percent'] ?? null) : null,
                'early_discount_days' => $company->early_payment_discount_enabled ? ($data['early_discount_days'] ?? null) : null,
            ]);

            $this->syncItems($invoice, $data['items']);
            $invoice->recalculateTotals();

            if (array_key_exists('cost_center_id', $data)) {
                \App\Support\CostCentreChoice::sync($company->id, 'invoice', $invoice->id, $data['cost_center_id'] ? (int) $data['cost_center_id'] : null);
            }

            // The real total (vat_amount per line, discount, retention)
            // only exists once items are synced and totaled above, so a
            // "partially paid" amount can only be bounds-checked against
            // it here — throwing rolls back the whole invoice+items
            // insert (DB::transaction rethrows after rollback) and lands
            // the user back on the form with this error, same as any
            // other validation failure.
            if ($paymentStatus === 'partially_paid') {
                $amountPaid = (float) ($data['amount_paid'] ?? 0);
                if ($amountPaid <= 0 || $amountPaid >= (float) $invoice->total) {
                    throw ValidationException::withMessages([
                        'amount_paid' => __('Amount paid must be greater than zero and less than the invoice total of :total.', ['total' => Money::format($invoice->total)]),
                    ]);
                }
            }

            return $invoice;
        });

        AuditLog::record('invoice.create', $invoice, __('Created invoice :number', ['number' => $invoice->invoice_number]));

        Webhook::trigger($invoice->company_id, 'invoice.created', $this->webhookPayload($invoice));

        if (($sendImmediately || $wantsPayment) && ($creditBlock = $invoice->client->creditBlockReason($invoice))) {
            return redirect()->route('app.invoices.show', $invoice)->withErrors(['invoice' => $creditBlock.' '.__('The invoice was saved as a draft.')]);
        }

        // Recording a payment requires the invoice to actually be sent
        // first — same reasoning as storePayment()'s own doSend() call:
        // a payment against a still-draft invoice would jump straight to
        // paid/partially_paid with its revenue never posted to the GL.
        // requestSend() (not doSend() directly) still routes through an
        // approval chain when the company has one configured, so a
        // large invoice isn't silently marked paid ahead of its own
        // approval.
        if ($sendImmediately || $wantsPayment) {
            $this->requestSend($invoice, $ledger);
            $invoice = $invoice->fresh();
        }

        if ($wantsPayment && $invoice->status === 'sent') {
            $amount = $paymentStatus === 'paid' ? (float) $invoice->total : (float) $data['amount_paid'];

            DB::transaction(function () use ($invoice, $amount, $data, $ledger) {
                $payment = $invoice->invoicePayments()->create([
                    'amount' => $amount,
                    'paid_at' => $invoice->issue_date,
                    'method' => $data['payment_mode'] ?? null,
                    // Only attach the invoice's own "Bank details" account
                    // when the money actually moved through a bank — a
                    // cash/card/other payment didn't land in that account,
                    // and wrongly crediting it would misstate that
                    // account's own statement and Project Cash Flow.
                    'bank_account_id' => ($data['payment_mode'] ?? null) === 'bank_transfer' ? $invoice->bank_account_id : null,
                ]);
                $invoice->amount_paid = $invoice->invoicePayments()->sum('amount');
                $invoice->status = $invoice->isFullyPaid() ? 'paid' : 'partially_paid';
                $invoice->save();
                $ledger->postInvoicePayment($payment);
            });

            AuditLog::record('invoice.payment_record', $invoice, __('Recorded a payment of :amount :currency on invoice :number', [
                'amount' => number_format($amount, 2), 'currency' => $invoice->currency, 'number' => $invoice->invoice_number,
            ]));

            if ($invoice->status === 'paid') {
                Webhook::trigger($invoice->company_id, 'invoice.paid', $this->webhookPayload($invoice));
            }
        }

        $status = match (true) {
            $wantsPayment && $invoice->status === 'paid' => __('Invoice created, sent, and marked paid.'),
            $wantsPayment && $invoice->status === 'partially_paid' => __('Invoice created, sent, with a partial payment recorded.'),
            $wantsPayment && $invoice->status === 'pending_approval' => __('Invoice created and submitted for approval — record the payment once it\'s approved and sent.'),
            $sendImmediately && $invoice->status === 'pending_approval' => __('Invoice created and submitted for approval.'),
            $sendImmediately => __('Invoice created and sent.'),
            default => __('Invoice created.'),
        };

        return redirect()->route('app.invoices.show', $invoice)->with('status', $status);
    }

    public function show(Invoice $invoice)
    {
        $invoice->load('items.item', 'items.taxRate', 'client', 'invoicePayments.bankAccount', 'bankAccount', 'warehouse', 'attachments', 'installments', 'advanceCreditApplications.portion.advanceCredit.sourceInvoice', 'appliesPrepaymentInvoice', 'prepaymentInvoiceApplications.prepaymentInvoice');
        $template = $invoice->company->templateFor('invoice', $invoice->client);
        $whatsappEnabled = (bool) WhatsappConfig::where('is_enabled', true)->exists();
        $smsEnabled = (bool) SmsConfig::where('is_enabled', true)->exists();
        $paymentBankAccounts = BankAccount::where('is_active', true)->orderBy('name')->get();
        $availableAdvancePortions = AdvanceCreditPortion::with('advanceCredit.sourceInvoice')
            ->whereHas('advanceCredit', fn ($q) => $q->where('client_id', $invoice->client_id))
            ->get()
            ->filter(fn (AdvanceCreditPortion $portion) => $portion->remainingTotal() > 0.009)
            ->values();
        $availablePrepaymentInvoices = PrepaymentInvoice::where('client_id', $invoice->client_id)
            ->where('status', 'issued')
            ->whereDoesntHave('appliedToInvoice')
            ->get()
            ->filter(fn (PrepaymentInvoice $prepayment) => $prepayment->remainingTotal() > 0.009)
            ->values();

        // Credits already on this customer's own ledger account from manual journal entries (a prepayment
        // booked before the invoice was issued) — settled here without a second ledger entry.
        $customerCredits = $invoice->currency === $invoice->company->currency
            && in_array($invoice->status, ['sent', 'partially_paid', 'overdue'], true) && $invoice->balanceDue() > 0.004
            ? app(ClientBalanceService::class)->candidates($invoice->client)
            : collect();

        return view('user.invoices.show', compact('invoice', 'template', 'whatsappEnabled', 'smsEnabled', 'paymentBankAccounts', 'availableAdvancePortions', 'availablePrepaymentInvoices', 'customerCredits'));
    }

    public function downloadPdf(Invoice $invoice, MpdfRenderer $renderer)
    {
        $data = $invoice->pdfData();

        // Opt-in: the first download from the app is the original; every later
        // one is stamped COPY so a reprint can't pass for it.
        if ($invoice->company->mark_reprints_as_copy) {
            if ($invoice->first_downloaded_at === null) {
                $invoice->forceFill(['first_downloaded_at' => now()])->saveQuietly();
            } else {
                $data['copyMark'] = true;
            }
        }

        $pdf = $renderer->render('documents.print.pdf', $data);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoice->invoice_number.'.pdf"',
        ]);
    }

    public function emailInvoice(Invoice $invoice, Request $request, MpdfRenderer $renderer, CompanyMailService $mailService)
    {
        if (! $invoice->client) {
            return back()->withErrors(['invoice' => __('This client record no longer exists.')]);
        }

        $recipient = $invoice->client->email;

        if (! $recipient) {
            return back()->withErrors(['invoice' => __('This client has no email address on file. Add one on the client record first.')]);
        }

        if ($blocked = $this->blockedByMissingClearance($invoice)) {
            return $blocked;
        }

        $pdfBinary = $renderer->render('documents.print.pdf', $invoice->pdfData());

        $mailService->applyFor($invoice->company);
        $send = \App\Support\EmailRecipients::fromRequest($request, $invoice->client->loadMissing('contacts'));
        Mail::to($send['to'])->cc($send['cc'])->send(new InvoiceMail($invoice, $pdfBinary, $send['note']));

        return back()->with('status', __('Invoice emailed to :email.', ['email' => implode(', ', array_merge($send['to'], $send['cc']))]));
    }

    /**
     * Sends the client a WhatsApp notification with the invoice number,
     * total, and its public pay link — the same public_token link used by
     * emailInvoice's "view online" URL. This is a business-initiated
     * message, so it can only go out as a template message using whatever
     * template the company has already had approved in their own Meta
     * Business account (see WhatsappSettingsController) — Daftari expects
     * that template's body to take 4 positional parameters in this order:
     * client name, invoice number, total (with currency), pay link.
     */
    public function sendWhatsapp(Invoice $invoice, WhatsAppService $whatsapp)
    {
        $config = WhatsappConfig::first();
        abort_unless($config && $config->is_enabled, 404);

        if (! $invoice->client) {
            return back()->withErrors(['invoice' => __('This client record no longer exists.')]);
        }

        $phone = $invoice->client->mobile ?: $invoice->client->phone;

        if (! $phone) {
            return back()->withErrors(['invoice' => __('This client has no phone number on file. Add one on the client record first.')]);
        }

        $payUrl = route('public.invoices.show', [$invoice->id, $invoice->public_token]);

        $result = $whatsapp->sendTemplateMessage($config, $phone, [
            $invoice->client->name,
            $invoice->invoice_number,
            number_format($invoice->total, 2).' '.$invoice->currency,
            $payUrl,
        ]);

        if (! $result['success']) {
            return back()->withErrors(['invoice' => __('WhatsApp send failed: :error', ['error' => $result['error']])]);
        }

        AuditLog::record('invoice.whatsapp_sent', $invoice, __('Sent invoice #:number via WhatsApp', ['number' => $invoice->invoice_number]));

        return back()->with('status', __('Invoice sent via WhatsApp.'));
    }

    /**
     * Sends the client a plain-text SMS with the invoice number, total, and
     * its public pay link. Unlike WhatsApp, SMS has no template-approval
     * requirement, so the message is composed here directly.
     */
    public function sendSms(Invoice $invoice, SmsService $sms)
    {
        $config = SmsConfig::first();
        abort_unless($config && $config->is_enabled, 404);

        if (! $invoice->client) {
            return back()->withErrors(['invoice' => __('This client record no longer exists.')]);
        }

        $phone = $invoice->client->mobile ?: $invoice->client->phone;

        if (! $phone) {
            return back()->withErrors(['invoice' => __('This client has no phone number on file. Add one on the client record first.')]);
        }

        $payUrl = route('public.invoices.show', [$invoice->id, $invoice->public_token]);

        $message = __(':company: Invoice :number for :total is ready. Pay online: :link', [
            'company' => $invoice->company->name,
            'number' => $invoice->invoice_number,
            'total' => number_format($invoice->total, 2).' '.$invoice->currency,
            'link' => $payUrl,
        ]);

        $result = $sms->send($config, $phone, $message);

        if (! $result['success']) {
            return back()->withErrors(['invoice' => __('SMS send failed: :error', ['error' => $result['error']])]);
        }

        AuditLog::record('invoice.sms_sent', $invoice, __('Sent invoice #:number via SMS', ['number' => $invoice->invoice_number]));

        return back()->with('status', __('Invoice sent via SMS.'));
    }

    public function downloadXml(Invoice $invoice)
    {
        $log = $invoice->zatcaInvoiceLogs()->whereIn('status', ['cleared', 'reported'])->latest('id')->first();

        if (! $log || ! $log->xml_payload) {
            return back()->withErrors(['invoice' => __('This invoice has not been cleared or reported to ZATCA yet — there is no signed XML to download.')]);
        }

        return response($log->xml_payload, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => 'attachment; filename="'.$invoice->invoice_number.'.xml"',
        ]);
    }

    public function edit(Invoice $invoice)
    {
        if ($invoice->isZatcaLocked()) {
            return redirect()->route('app.invoices.show', $invoice)
                ->withErrors(['invoice' => __('This invoice has been cleared/reported to ZATCA and is now part of an immutable tax record — it can no longer be edited. Issue a credit note to correct it instead.')]);
        }

        // Audit finding CRITICAL-1: update() rebuilt the document from
        // scratch (items, totals) but never touched the ledger entry or
        // deducted stock that send() had already posted — editing a sent/
        // paid invoice silently desynced its journal entry and inventory
        // from what the invoice itself now showed. Rather than build a
        // full delete-and-repost (which also has to re-derive stock deltas
        // across a warehouse/quantity change), editing is restricted to
        // drafts — exactly how destroy() already treats non-draft invoices,
        // and how Bills/Credit Notes/Debit Notes/Purchase Returns in this
        // codebase have no edit action at all once posted.
        if ($invoice->status !== 'draft') {
            return redirect()->route('app.invoices.show', $invoice)
                ->withErrors(['invoice' => __('Only draft invoices can be edited — this invoice has already been sent and posted to the ledger. Cancel it to correct it, or issue a credit note if it has been paid.')]);
        }

        $invoice->load('items');

        return view('user.invoices.form', [
            'invoice' => $invoice,
            'clients' => Client::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'salespersons' => Salesperson::where('is_active', true)->orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->where('is_personal', false)->orderBy('name')->get(),
            'warehouses' => Warehouse::orderBy('name')->get(),
            'currencies' => Currencies::catalog(),
            'defaultPaymentTermsDays' => $invoice->company->default_payment_terms_days ?? 30,
        ]);
    }

    public function update(Request $request, Invoice $invoice)
    {
        if ($invoice->isZatcaLocked()) {
            return redirect()->route('app.invoices.show', $invoice)
                ->withErrors(['invoice' => __('This invoice has been cleared/reported to ZATCA and is now part of an immutable tax record — it can no longer be edited. Issue a credit note to correct it instead.')]);
        }

        // See edit() — must also be enforced here, not just when loading the
        // form, since this action can be reached directly.
        if ($invoice->status !== 'draft') {
            return redirect()->route('app.invoices.show', $invoice)
                ->withErrors(['invoice' => __('Only draft invoices can be edited — this invoice has already been sent and posted to the ledger. Cancel it to correct it, or issue a credit note if it has been paid.')]);
        }

        $data = $this->validated($request, $invoice);

        $matched = $this->matchOldLines($invoice, $data['items']);
        if ($overrun = $this->salesOrderOverrun($invoice, $data['items'], $matched)) {
            return back()->withErrors(['items' => $overrun])->withInput();
        }

        DB::transaction(function () use ($invoice, $data, $matched) {
            $company = $invoice->company;
            $subtotal = collect($data['items'])->sum(fn ($row) => $row['quantity'] * $row['unit_price']);
            $retentionAmount = round($subtotal * (($data['retention_rate'] ?? 0) / 100), 2);
            $currency = $data['currency'] ?? $company->currency;

            $invoice->update([
                'client_id' => $data['client_id'],
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'salesperson_id' => $data['salesperson_id'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'type' => $data['type'],
                'issue_date' => $data['issue_date'],
                'due_date' => $data['due_date'] ?? null,
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'retention_rate' => $data['retention_rate'] ?? 0,
                'retention_amount' => $retentionAmount,
                'currency' => $currency,
                'exchange_rate' => $currency === $company->currency ? 1 : ($data['exchange_rate'] ?? 1),
                'notes' => $data['notes'] ?? null,
                'customer_po' => array_key_exists('customer_po', $data) ? $data['customer_po'] : $invoice->customer_po,
                'early_discount_percent' => $invoice->company->early_payment_discount_enabled ? ($data['early_discount_percent'] ?? null) : $invoice->early_discount_percent,
                'early_discount_days' => $invoice->company->early_payment_discount_enabled ? ($data['early_discount_days'] ?? null) : $invoice->early_discount_days,
            ]);

            $oldIds = $invoice->items()->pluck('id')->all();
            $saved = $this->syncItems($invoice, $data['items']);
            foreach ($saved as $i => $line) {
                $old = $matched[$i] ?? null;
                if (! $old) {
                    continue;
                }
                if ($old->sales_order_item_id) {
                    $line->update(['sales_order_item_id' => $old->sales_order_item_id]);
                }
                \App\Models\DeliveryNoteItem::where('invoice_item_id', $old->id)->update(['invoice_item_id' => $line->id]);
            }
            $invoice->items()->whereIn('id', $oldIds)->delete();
            $invoice->recalculateTotals();

            if (array_key_exists('cost_center_id', $data)) {
                \App\Support\CostCentreChoice::sync($company->id, 'invoice', $invoice->id, $data['cost_center_id'] ? (int) $data['cost_center_id'] : null);
            }
        });

        // Security audit finding M-16: draft invoice edits went completely
        // unlogged (every status-change action already is).
        AuditLog::record('invoice.update', $invoice, __('Updated draft invoice :number', ['number' => $invoice->invoice_number]));

        return redirect()->route('app.invoices.show', $invoice)->with('status', __('Invoice updated.'));
    }

    public function destroy(Invoice $invoice)
    {
        if ($invoice->isZatcaLocked()) {
            return back()->withErrors(['invoice' => __('This invoice has been cleared/reported to ZATCA and cannot be deleted. Issue a credit note to correct it instead.')]);
        }

        if ($invoice->status !== 'draft') {
            return back()->withErrors(['invoice' => __('Only draft invoices can be deleted. Cancel this invoice instead to keep an audit trail.')]);
        }

        $number = $invoice->invoice_number;
        $invoice->delete();

        // Security audit finding M-16: also unlogged before — the
        // company's own Activity page had no record of a draft invoice
        // being permanently removed.
        AuditLog::record('invoice.delete', null, __('Deleted draft invoice :number', ['number' => $number]), companyId: $invoice->company_id);

        return redirect()->route('app.invoices.index')->with('status', __('Invoice deleted.'));
    }

    /**
     * "there is no option to duplicate or copy invoice... that helps
     * users do their work more fast" — same client, same lines, same
     * terms, but a fresh number, today's date, and a clean 'draft'
     * status with no ZATCA/payment history carried over, since none of
     * that belongs to a document that hasn't actually been issued yet.
     * Opens the new draft in edit mode so dates/amounts can be reviewed
     * before it's sent, matching how QuickBooks/Xero/Zoho's own "Copy"
     * works.
     */
    public function duplicate(Invoice $invoice)
    {
        $company = Auth::user()->company;

        if ($company->hasReachedPlanLimit('invoices')) {
            return back()->withErrors(['plan_limit' => __('You have reached your plan\'s monthly invoice limit. Upgrade your plan to create more invoices this billing period.')]);
        }

        $new = DB::transaction(function () use ($invoice, $company) {
            $itemRows = $invoice->items->map(fn (InvoiceItem $item) => [
                'item_id' => $item->item_id,
                'unit_id' => $item->unit_id,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'list_price' => $item->list_price,
                'discount_type' => $item->discount_type,
                'discount_value' => $item->discount_value,
                'vat_rate' => $item->vat_rate,
                'tax_rate_id' => $item->tax_rate_id,
            ])->all();

            $subtotal = collect($itemRows)->sum(fn ($row) => $row['quantity'] * $row['unit_price']);
            $retentionAmount = round($subtotal * ((float) $invoice->retention_rate / 100), 2);

            $new = Invoice::create([
                'client_id' => $invoice->client_id,
                'bank_account_id' => $invoice->bank_account_id,
                'warehouse_id' => $invoice->warehouse_id,
                'branch_id' => $invoice->branch_id,
                'salesperson_id' => $invoice->salesperson_id,
                'project_id' => $invoice->project_id,
                'machinery_asset_id' => $invoice->machinery_asset_id,
                'created_by' => Auth::id(),
                'invoice_number' => $company->nextInvoiceNumber(),
                'type' => $invoice->type,
                'status' => 'draft',
                'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays($company->default_payment_terms_days ?? 30)->toDateString(),
                'discount_type' => $invoice->discount_type,
                'discount_value' => $invoice->discount_value,
                'retention_rate' => $invoice->retention_rate,
                'retention_amount' => $retentionAmount,
                'currency' => $invoice->currency,
                'exchange_rate' => $invoice->exchange_rate,
                'notes' => $invoice->notes,
                'customer_po' => $invoice->customer_po,
            ]);

            $this->syncItems($new, $itemRows);
            $new->recalculateTotals();

            return $new;
        });

        AuditLog::record('invoice.duplicate', $new, __('Duplicated invoice :source as :number', ['source' => $invoice->invoice_number, 'number' => $new->invoice_number]));

        return redirect()->route('app.invoices.edit', $new)->with('status', __('Duplicated as new draft invoice :number — review it before sending.', ['number' => $new->invoice_number]));
    }

    public function send(Invoice $invoice, LedgerPostingService $ledger)
    {
        if ($blocked = $this->blockedByCreditHold($invoice)) {
            return $blocked;
        }

        if ($blocked = $this->blockedByMissingCostCentre($invoice)) {
            return $blocked;
        }

        $this->requestSend($invoice, $ledger);

        return back()->with('status', $invoice->fresh()->status === 'pending_approval'
            ? __('Invoice submitted for approval.')
            : __('Invoice marked as sent.'));
    }

    /**
     * "nothing stops you from issuing a new invoice to someone who's
     * badly overdue" — a client flagged credit_hold (see
     * CollectionNoteController::toggleHold()) can still have a draft
     * invoice drafted for later review, but it can't actually be sent
     * until the hold is released on the client record. Returns a
     * response to short-circuit the caller, or null when unblocked.
     */
    private function blockedByCreditHold(Invoice $invoice): ?RedirectResponse
    {
        $reason = $invoice->client?->creditBlockReason($invoice);

        return $reason ? back()->withErrors(['invoice' => $reason]) : null;
    }

    /**
     * "add more... required-on-sales toggle" — a company can require
     * every sent invoice to carry a cost centre tag (set from the Cost
     * Centers page's own "Cost Center Links" section, since that's the
     * one place a tag is ever recorded today). Off by default, so a
     * company that never visits Cost Center settings is unaffected.
     */
    private function blockedByMissingCostCentre(Invoice $invoice): ?RedirectResponse
    {
        if (! $invoice->company->cost_center_required_on_sales) {
            return null;
        }

        if (CostCenterLink::where('company_id', $invoice->company_id)->where('entity_type', 'invoice')->where('entity_id', $invoice->id)->exists()) {
            return null;
        }

        return back()->withErrors(['invoice' => __('This company requires a cost center on every invoice before it can be sent — tag it from the Cost Centers page first.')]);
    }

    /**
     * Audit finding ZATCA-01: a standard (B2B) tax invoice is regulated
     * under ZATCA's Clearance Model — the government must cryptographically
     * clear it BEFORE it reaches the buyer, unlike a simplified (B2C) one,
     * which is reported only after the fact. Marking an invoice "sent" in
     * this app (doSend()) only ever queues the actual ZATCA submission
     * (instant sync is an async job; anything else waits for a batched
     * sync run) — nothing stopped the literal document handoff to the
     * customer (this email) from happening well before that submission
     * ever completes, or even ran at all. Only blocks once the company has
     * actually turned on B2B sync and finished onboarding; a company that
     * hasn't reached that point yet isn't under this obligation in the
     * first place, so it isn't newly blocked from emailing invoices.
     */
    private function blockedByMissingClearance(Invoice $invoice): ?RedirectResponse
    {
        if (! $invoice->requiresZatcaClearanceBeforeDelivery()) {
            return null;
        }

        return back()->withErrors(['invoice' => __('This standard tax invoice has not yet been cleared by ZATCA — it must be cleared before it can be delivered to the customer. Sync it from the ZATCA dashboard, or wait for the next scheduled sync, then try again.')]);
    }

    /**
     * Cancelling an already-sent invoice (or voiding the credit note that
     * corrects one — see CreditNoteController::void()) isn't itself a
     * sequential multi-person approval the way submitting one for review
     * is, so this doesn't create ApprovalProgress rows — it's a one-shot
     * "the most senior configured role must sign off" gate, only once a
     * company has actually configured an invoice chain (Settings →
     * Approvals). A company with no chain configured keeps today's
     * behavior unchanged (any user with the "invoices" permission can
     * cancel). Returns a response to short-circuit the caller, or null
     * when unblocked.
     */
    private function blockedByMissingSeniorApproval(): ?RedirectResponse
    {
        $chain = app(ApprovalChainService::class);
        $seniorStep = $chain->highestConfiguredStep('invoice');

        if (! $seniorStep) {
            return null;
        }

        if ($chain->userHoldsStepRole($seniorStep, Auth::user())) {
            return null;
        }

        return back()->withErrors(['invoice' => __('Cancelling an invoice requires :role sign-off.', ['role' => $seniorStep->role?->name])]);
    }

    public function approve(Invoice $invoice, LedgerPostingService $ledger)
    {
        abort_unless($invoice->status === 'pending_approval', 404);

        $chain = app(ApprovalChainService::class);
        $currentStep = $chain->currentStep($invoice);

        if ($currentStep) {
            // A company with a configured invoice chain: the current
            // step's role (or the owner) must sign off, and a non-final
            // step just advances the chain — mirrors
            // PurchaseOrderController::approve().
            abort_unless($chain->canActOn($currentStep, Auth::user()), 403);

            if (! $chain->approveStep($currentStep, Auth::user())) {
                $chain->notifyStepApprovers($chain->currentStep($invoice), fn (User $user) => $user->notify(new GenericNotification(
                    category: 'approvals',
                    title: __('Invoice awaiting your approval'),
                    body: __(':amount :currency for :client', ['amount' => number_format((float) $invoice->total, 2), 'currency' => $invoice->currency, 'client' => $invoice->displayClientName()]),
                    url: route('app.invoices.show', $invoice),
                    icon: 'invoices',
                )));

                return back()->with('status', __('Approved — waiting on the next approver.'));
            }
        } else {
            // No chain configured for this company — the older flat
            // "approvals" permission gate, unchanged.
            abort_unless(Auth::user()->hasPermission('approvals'), 403);
        }

        $invoice->update(['status' => 'draft', 'approved_by' => Auth::id(), 'approved_at' => now()]);
        $this->doSend($invoice, $ledger);

        AuditLog::record('invoice.approve', $invoice, __('Approved invoice :number', ['number' => $invoice->invoice_number]));

        return back()->with('status', __('Invoice approved and sent.'));
    }

    public function reject(Request $request, Invoice $invoice)
    {
        abort_unless($invoice->status === 'pending_approval', 404);

        $chain = app(ApprovalChainService::class);
        $currentStep = $chain->currentStep($invoice);

        if ($currentStep) {
            abort_unless($chain->canActOn($currentStep, Auth::user()), 403);
        } else {
            abort_unless(Auth::user()->hasPermission('approvals'), 403);
        }

        $data = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:1000']]);

        if ($currentStep) {
            $chain->rejectCurrent($invoice, Auth::user(), $data['rejection_reason'] ?? null);
        }

        $invoice->update([
            'status' => 'draft',
            'approved_by' => Auth::id(),
            'approved_at' => now(),
            'rejection_reason' => $data['rejection_reason'] ?? null,
        ]);

        AuditLog::record('invoice.reject', $invoice, __('Rejected invoice :number', ['number' => $invoice->invoice_number]));

        if ($invoice->created_by) {
            User::find($invoice->created_by)?->notify(new GenericNotification(
                category: 'approvals',
                title: __('Invoice rejected'),
                body: __('Invoice :number was returned to draft for revision.', ['number' => $invoice->invoice_number]),
                url: route('app.invoices.show', $invoice),
                icon: 'invoices',
            ));
        }

        return back()->with('status', __('Invoice rejected — returned to draft.'));
    }

    public function dispute(Request $request, Invoice $invoice)
    {
        if (! in_array($invoice->status, ['sent', 'partially_paid', 'overdue'], true) || $invoice->balanceDue() <= 0.01) {
            return back()->withErrors(['invoice' => __('Only an issued invoice with a balance due can be marked as disputed.')]);
        }

        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $invoice->update(['disputed_at' => now(), 'dispute_reason' => $data['reason'], 'disputed_by' => Auth::id()]);
        AuditLog::record('invoice.dispute', $invoice, __('Marked invoice :number as disputed: :reason', ['number' => $invoice->invoice_number, 'reason' => $data['reason']]));

        return back()->with('status', __('Invoice marked as disputed. Reminders and late fees are paused for it.'));
    }

    public function resolveDispute(Invoice $invoice)
    {
        if ($invoice->disputed_at === null) {
            return back();
        }

        $invoice->update(['disputed_at' => null, 'dispute_reason' => null, 'disputed_by' => null]);
        AuditLog::record('invoice.dispute_resolved', $invoice, __('Resolved the dispute on invoice :number', ['number' => $invoice->invoice_number]));

        return back()->with('status', __('Dispute resolved. Reminders and late fees apply again.'));
    }

    public function cancel(Invoice $invoice, LedgerPostingService $ledger, Request $request)
    {
        $reason = \App\Support\VoidReason::resolve($request, $invoice->company);

        if (in_array($invoice->status, ['draft', 'cancelled'], true)) {
            return back()->withErrors(['invoice' => __('This invoice cannot be cancelled.')]);
        }

        if ($invoice->isZatcaLocked()) {
            return back()->withErrors(['invoice' => __('This invoice has been cleared/reported to ZATCA and cannot be cancelled directly — issue a credit note instead, which correctly notifies ZATCA of the adjustment.')]);
        }

        // A simplified (B2C) invoice is handed to the buyer the moment it is
        // issued and only reported to ZATCA afterwards (within 24 hours), so
        // cancelling one that has not been reported yet would leave a
        // delivered tax invoice that ZATCA never hears about. Once it is
        // reported the lock above applies instead; either way the correction
        // is a credit note.
        if ($invoice->company->isZatcaOnboarded()
            && $invoice->company->zatca_sync_b2c
            && $invoice->type === 'simplified'
            && $invoice->status !== 'pending_approval') {
            return back()->withErrors(['invoice' => __('A simplified tax invoice has already been handed to the customer and must be reported to ZATCA — it cannot be cancelled directly. Issue a credit note instead.')]);
        }

        // Phase 1 issuance (QR on a tax invoice) has no ZATCA log to lock
        // on, but an issued tax invoice still can't just vanish — the
        // lawful correction is a credit note.
        if ($invoice->company->zatca_integration_mode === \App\Models\Company::ZATCA_MODE_PHASE1
            && $invoice->status !== 'pending_approval') {
            return back()->withErrors(['invoice' => __('An issued tax invoice cannot be cancelled directly — issue a credit note instead.')]);
        }

        // An issued credit note has already reversed its share of the sale (and,
        // when goods came back, restocked them). Cancelling the whole invoice on
        // top would reverse that share a second time: stock above what is on the
        // shelf and a credit balance on the customer for money never paid.
        if ($invoice->creditNotes()->where('status', 'issued')->exists()) {
            return back()->withErrors(['invoice' => __('This invoice has issued credit notes. Void them first, then cancel the invoice.')]);
        }

        // Cancelling reverses the sale but not the money received for it, which
        // would be left in the books with no invoice to belong to — a credit on
        // the customer that no report points at. Take the payments off first.
        if ((float) $invoice->amount_paid > 0.004 || $invoice->invoicePayments()->exists()) {
            return back()->withErrors(['invoice' => __('This invoice has payments recorded against it. Remove or void them first, then cancel the invoice.')]);
        }

        // The same for money that settled this invoice without being a "payment": a customer deposit,
        // an advance credit or a prepayment invoice applied to it. Cancelling reverses the sale and
        // hands the customer their credit back on the ledger, but the application stays attached to
        // a cancelled invoice — so the deposit/advance/prepayment still reads as used (and cannot be
        // applied again) while the customer's ledger shows the full credit. Remove it first and the
        // amount returns to where it came from.
        if ($invoice->depositApplications()->exists()
            || $invoice->advanceCreditApplications()->exists()
            || $invoice->prepaymentInvoiceApplications()->exists()) {
            return back()->withErrors(['invoice' => __('A customer deposit, advance credit or prepayment invoice has been applied to this invoice. Remove that application first (it returns to the customer), then cancel the invoice.')]);
        }

        if ($blocked = $this->blockedByMissingSeniorApproval()) {
            return $blocked;
        }

        DB::transaction(function () use ($invoice, $ledger) {
            if ($invoice->stock_deducted) {
                $this->applyStock($invoice, 1);
                app(\App\Services\Inventory\FifoCosting::class)->restore($invoice);
                $invoice->stock_deducted = false;
            }

            $invoice->status = 'cancelled';
            $invoice->save();

            $ledger->reverse($invoice->company, 'invoice', $invoice->id, __('Invoice :number cancelled', ['number' => $invoice->invoice_number]));
        });

        AuditLog::record('invoice.cancel', $invoice, \App\Support\VoidReason::describe(__('Cancelled invoice :number', ['number' => $invoice->invoice_number]), $reason), null, null, $reason ? ['reason' => $reason] : null);

        return back()->with('status', __('Invoice cancelled.'));
    }

    public function storePayment(Request $request, Invoice $invoice, LedgerPostingService $ledger)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:'.max($invoice->balanceDue(), 0.01)],
            'paid_at' => ['required', 'date'],
            'method' => ['nullable', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:255'],
            // Which real account the money landed in — without this, a
            // genuinely received payment was invisible on that account's
            // own statement and on the Project Cash Flow page (see
            // ProjectCashFlowController::buildLedger(), which never
            // queried InvoicePayment at all). Optional for backward
            // compatibility with payments recorded before this existed.
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $invoice->company_id)],
            // Only meaningful when the invoice's currency differs from the
            // company's — the rate actually in effect on the day the money
            // was banked, which can differ from the invoice's own booked
            // rate. Left blank (or on a same-currency invoice) it falls
            // back to the invoice's rate in postInvoicePayment(), so no FX
            // gain/loss is recognized unless a real rate was given.
            'exchange_rate' => ['nullable', 'numeric', 'min:0.000001'],
            // Bank / card charge withheld from this payment (optional).
            'fee_amount' => ['nullable', 'numeric', 'min:0'],
        ]);
        $data['fee_amount'] = round((float) ($data['fee_amount'] ?? 0), 2);
        if ($data['fee_amount'] >= (float) $data['amount']) {
            return back()->withInput()->withErrors(['fee_amount' => __('The fee must be less than the payment amount.')]);
        }

        // "1 document(s) are marked posted but have no matching ledger
        // entry" (Company Audit's ledger-integrity check) — a draft
        // invoice could have a payment recorded against it straight from
        // this form, jumping its status to paid/partially_paid with its
        // revenue never recognized in the GL at all: real cash coming in
        // debited nothing against an AR balance that was never credited.
        // Sending it first (a no-op if it's already past draft, per
        // requestSend()'s own guard) keeps the books consistent with the
        // fact that money changing hands means the invoice really was
        // issued — and, unlike the doSend() this used to call directly,
        // requestSend() actually enforces the company's approval
        // threshold/chain instead of unconditionally marking it sent.
        $this->requestSend($invoice, $ledger);

        // QA audit finding: a draft above the approval threshold parked
        // itself in pending_approval here, but the code below ran anyway
        // and overwrote that back to partially_paid/paid — silently
        // bypassing the approval gate on the one path that actually moves
        // real money. A cancelled invoice has the same problem: doSend()'s
        // own "only from draft" guard left it untouched, but nothing then
        // stopped a payment from flipping a cancelled invoice straight to
        // partially_paid. Both are simply "not in a state a payment can be
        // recorded against" — block here rather than trying to special-
        // case each one further down.
        if (in_array($invoice->status, ['cancelled', 'pending_approval'], true)) {
            return back()->withErrors(['invoice' => __('A payment cannot be recorded while this invoice is :status.', ['status' => __(ucfirst(str_replace('_', ' ', $invoice->status)))])]);
        }

        $wasPaid = $invoice->status === 'paid';
        $overdrawn = false;

        DB::transaction(function () use ($invoice, $data, $ledger, &$overdrawn) {
            // QA follow-up finding: the amount field above was only ever
            // validated against balanceDue() as it stood when this
            // request started building its validation rules — an
            // unlocked read taken before this transaction even opens.
            // Two payment submissions racing each other on the same
            // invoice could both pass that check against the same stale
            // balance and both insert, overdrawing it; nothing before
            // this line re-checked anything once a transaction (and a
            // real row lock) was actually in effect. Locking the row
            // here and re-reading its balance is what actually closes
            // the race — the request-time validation above stays as a
            // fast first pass for the overwhelmingly common
            // non-concurrent case, but this is the check that counts.
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->first();

            if ((float) $data['amount'] > max($locked->balanceDue(), 0.0) + 0.01) {
                $overdrawn = true;

                return;
            }

            $payment = $locked->invoicePayments()->create($data);
            $locked->amount_paid = $locked->invoicePayments()->sum('amount');
            $locked->status = $locked->isFullyPaid() ? 'paid' : 'partially_paid';
            $locked->save();
            $ledger->postInvoicePayment($payment);

            $invoice->setRawAttributes($locked->getAttributes());
        });

        if ($overdrawn) {
            return back()->withErrors(['amount' => __('This amount is more than the invoice\'s current balance due — another payment may have just been recorded against it. Refresh the page and try again.')]);
        }

        // Security audit finding M-16: payment recording went completely
        // unlogged — real money moving against an invoice had no trace on
        // the company's own Activity page.
        AuditLog::record('invoice.payment_record', $invoice, __('Recorded a payment of :amount :currency on invoice :number', [
            'amount' => number_format((float) $data['amount'], 2), 'currency' => $invoice->currency, 'number' => $invoice->invoice_number,
        ]));

        if ($invoice->status === 'paid' && ! $wasPaid) {
            Webhook::trigger($invoice->company_id, 'invoice.paid', $this->webhookPayload($invoice));
        }

        return back()->with('status', __('Payment recorded.'));
    }

    /**
     * Corrects a previously-recorded payment — most commonly to attach
     * the real bank_account_id to one recorded before that field existed
     * (see storePayment()'s docblock), but any field can be fixed here.
     * Rebuilds its journal entry from scratch (deletePosting + repost,
     * same pattern as FixedAssetLifecycleService::amend()) rather than
     * reverse()'s audit-trail-preserving approach, since this is an
     * in-place correction, not a cancellation — and recomputes the
     * invoice's own amount_paid/status in case the amount changed.
     */
    public function updatePayment(Request $request, Invoice $invoice, InvoicePayment $payment, LedgerPostingService $ledger)
    {
        abort_unless($payment->invoice_id === $invoice->id, 404);

        // A payment that came from a customer balance has no entry of its own to rebuild — editing it
        // would post a bank entry for money that never moved. Remove it and apply again instead.
        if (in_array($payment->method, ['customer_balance', 'contra'], true)) {
            return back()->withErrors(['payment' => __('This payment is an offset against an existing balance, so it cannot be edited — delete it and apply the balance again.')]);
        }

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:'.max($invoice->balanceDue() + (float) $payment->amount, 0.01)],
            'paid_at' => ['required', 'date'],
            'method' => ['nullable', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:255'],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $invoice->company_id)],
            'exchange_rate' => ['nullable', 'numeric', 'min:0.000001'],
            'fee_amount' => ['nullable', 'numeric', 'min:0'],
        ]);
        $data['fee_amount'] = round((float) ($data['fee_amount'] ?? 0), 2);
        if ($data['fee_amount'] >= (float) $data['amount']) {
            return back()->withInput()->withErrors(['fee_amount' => __('The fee must be less than the payment amount.')]);
        }

        if (\App\Support\ReconciledGuard::changed($payment, $data, ['amount', 'paid_at', 'bank_account_id']) && ($reconciled = \App\Support\ReconciledGuard::error('invoice_payment', $payment->id))) {
            return back()->withErrors(['payment' => $reconciled])->withInput();
        }

        DB::transaction(function () use ($invoice, $payment, $data, $ledger) {
            $ledger->deletePosting($invoice->company, 'invoice_payment', $payment->id);
            $payment->update($data);
            $invoice->amount_paid = $invoice->invoicePayments()->sum('amount');
            $invoice->status = $invoice->isFullyPaid() ? 'paid' : ($invoice->amount_paid > 0 ? 'partially_paid' : 'sent');
            $invoice->save();
            $ledger->postInvoicePayment($payment->fresh());
        });

        AuditLog::record('invoice.payment_update', $invoice, __('Updated a payment of :amount :currency on invoice :number', [
            'amount' => number_format((float) $data['amount'], 2), 'currency' => $invoice->currency, 'number' => $invoice->invoice_number,
        ]));

        return back()->with('status', __('Payment updated.'));
    }

    /**
     * "Apply customer balance": settles this invoice against a credit that is already on the
     * customer's own ledger account — a prepayment recorded as a manual journal entry before the
     * invoice was issued. Posts nothing: that credit and this invoice's debit are on the same
     * account, so they already net in the ledger. It records a payment on the invoice that points
     * back at the journal line, so the invoice stops showing as unpaid and the same credit cannot
     * be used twice.
     *
     * Each row of $request->journal_lines is keyed by journal line id, e.g.
     * journal_lines[123][amount]; presence in the array is the selection signal.
     */
    public function applyCustomerBalance(Request $request, Invoice $invoice, ClientBalanceService $service)
    {
        $request->validate([
            'journal_lines' => ['required', 'array', 'min:1'],
            'journal_lines.*.amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
        ], [
            'journal_lines.required' => __('Select at least one journal credit to apply.'),
        ]);

        $amounts = collect($request->input('journal_lines'))->map(fn ($row) => $row['amount'] ?? 0)->all();

        try {
            $result = $service->apply($invoice, $amounts, $request->user()->id);
        } catch (\DomainException $e) {
            return back()->withErrors(['journal_lines' => $e->getMessage()]);
        }

        AuditLog::record('invoice.apply_customer_balance', $invoice, __('Applied :amount of the customer balance to invoice :number', [
            'amount' => number_format($result['total'], 2), 'number' => $invoice->invoice_number,
        ]));

        return back()->with('status', __('Applied :amount of :client\'s balance to this invoice — no ledger entry was posted, because the credit is already on the customer\'s account.', [
            'amount' => \App\Support\Money::format($result['total']), 'client' => $invoice->client->name,
        ]));
    }

    /**
     * Removes a payment recorded in error — e.g. the real cash arrived as
     * several separate bank transfers but was first entered as one lump
     * sum, or a row that was duplicated by mistake. updatePayment() alone
     * can correct a row's own date/amount/reference, but can't reduce the
     * invoice back to fewer rows than were actually recorded; this is the
     * other half of that correction. Blocked for a payment carrying a
     * real payment_transaction_id (an online-gateway payment confirmed by
     * a provider webhook) — that trail belongs to the gateway's own
     * record of what happened and isn't something a manual correction
     * here should silently erase; reversing one of those goes through the
     * gateway/refund flow instead.
     */
    public function destroyPayment(Invoice $invoice, InvoicePayment $payment, LedgerPostingService $ledger)
    {
        abort_unless($payment->invoice_id === $invoice->id, 404);

        if ($payment->payment_transaction_id) {
            return back()->withErrors(['payment' => __('This payment was confirmed by an online payment gateway and cannot be deleted here — it reflects a real, provider-confirmed transaction.')]);
        }

        if ($reconciled = \App\Support\ReconciledGuard::error('invoice_payment', $payment->id)) {
            return back()->withErrors(['payment' => $reconciled]);
        }

        \App\Support\ReconciledGuard::release('invoice_payment', $payment->id);

        DB::transaction(function () use ($invoice, $payment, $ledger) {
            $ledger->deletePosting($invoice->company, 'invoice_payment', $payment->id);
            $payment->delete();
            $invoice->amount_paid = $invoice->invoicePayments()->sum('amount');
            $invoice->status = $invoice->isFullyPaid() ? 'paid' : ($invoice->amount_paid > 0 ? 'partially_paid' : 'sent');
            $invoice->save();
        });

        AuditLog::record('invoice.payment_delete', $invoice, __('Deleted a payment of :amount :currency on invoice :number', [
            'amount' => number_format((float) $payment->amount, 2), 'currency' => $invoice->currency, 'number' => $invoice->invoice_number,
        ]));

        return back()->with('status', __('Payment deleted.'));
    }

    /**
     * Audit finding MEDIUM-16: lets a company split an invoice's total
     * into a scheduled payment plan (e.g. deposit + balance, or monthly
     * installments) shown to the client on both the internal show page and
     * the public pay link. Deliberately informational only — payments
     * still land as one running total against amount_paid the same as
     * before (see Invoice::installmentSchedule(), which derives paid/
     * pending per line from that total); this doesn't touch how a payment
     * is recorded or which gateway checkout amount is charged.
     */
    public function storeInstallments(Request $request, Invoice $invoice)
    {
        $data = $request->validate([
            'installments' => ['required', 'array', 'min:2'],
            'installments.*.description' => ['nullable', 'string', 'max:255'],
            'installments.*.due_date' => ['required', 'date'],
            'installments.*.amount' => ['required', 'numeric', 'min:0.01'],
        ]);

        $sum = round(collect($data['installments'])->sum('amount'), 2);

        if (abs($sum - round((float) $invoice->total, 2)) > 0.01) {
            return back()->withErrors(['installments' => __('The installment amounts must add up to the invoice total (:total).', ['total' => Money::format($invoice->total)])])->withInput();
        }

        DB::transaction(function () use ($invoice, $data) {
            $invoice->installments()->delete();

            foreach ($data['installments'] as $sort => $row) {
                $invoice->installments()->create([
                    'description' => $row['description'] ?? null,
                    'due_date' => $row['due_date'],
                    'amount' => $row['amount'],
                    'sort_order' => $sort,
                ]);
            }
        });

        AuditLog::record('invoice.installments_set', $invoice, __('Set a :count-installment payment schedule on invoice :number', ['count' => count($data['installments']), 'number' => $invoice->invoice_number]));

        return back()->with('status', __('Payment schedule saved.'));
    }

    public function destroyInstallments(Invoice $invoice)
    {
        $invoice->installments()->delete();

        AuditLog::record('invoice.installments_cleared', $invoice, __('Removed the payment schedule from invoice :number', ['number' => $invoice->invoice_number]));

        return back()->with('status', __('Payment schedule removed.'));
    }

    public function storeAttachment(Request $request, Invoice $invoice)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($invoice->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');

        $invoice->attachments()->create([
            'company_id' => $invoice->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('invoice-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(Invoice $invoice, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === Invoice::class && $attachment->attachable_id === $invoice->id, 404);

        if (! in_array($invoice->status, ['draft', 'cancelled'], true) && RecordRetentionPolicy::isWithinRetentionWindow($invoice->issue_date)) {
            return back()->withErrors(['attachment' => __('This invoice is within the :years-year record retention period required by Saudi VAT law — its attachments cannot be removed.', ['years' => RecordRetentionPolicy::RETENTION_YEARS])]);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }

    /**
     * The gate every "send this invoice" path funnels through: above the
     * company's invoice approval threshold, this parks it in
     * pending_approval and notifies approvers instead of actually sending
     * it — doSend() only ever runs once that's cleared (or was never
     * required).
     */
    private function requestSend(Invoice $invoice, LedgerPostingService $ledger): void
    {
        if ($invoice->status !== 'draft') {
            return;
        }

        $chain = app(ApprovalChainService::class);

        if ($chain->isConfigured('invoice')) {
            $steps = $chain->applicableSteps('invoice', (float) $invoice->total);

            if ($steps->isEmpty()) {
                $this->doSend($invoice, $ledger);

                return;
            }

            $invoice->update(['status' => 'pending_approval']);
            $chain->start($invoice, $steps);
            $chain->notifyStepApprovers($chain->currentStep($invoice), fn (User $user) => $user->notify(new GenericNotification(
                category: 'approvals',
                title: __('Invoice awaiting your approval'),
                body: __(':amount :currency for :client', ['amount' => number_format((float) $invoice->total, 2), 'currency' => $invoice->currency, 'client' => $invoice->displayClientName()]),
                url: route('app.invoices.show', $invoice),
                icon: 'invoices',
            )));
            AuditLog::record('invoice.submit_for_approval', $invoice, __('Submitted invoice :number for approval', ['number' => $invoice->invoice_number]));

            return;
        }

        if ($invoice->company->invoiceRequiresApproval((float) $invoice->total)) {
            $invoice->update(['status' => 'pending_approval']);
            $this->notifyApprovers($invoice);
            AuditLog::record('invoice.submit_for_approval', $invoice, __('Submitted invoice :number for approval', ['number' => $invoice->invoice_number]));

            return;
        }

        $this->doSend($invoice, $ledger);
    }

    private function notifyApprovers(Invoice $invoice): void
    {
        User::where('company_id', $invoice->company_id)
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('approvals'))
            ->each(fn (User $user) => $user->notify(new GenericNotification(
                category: 'approvals',
                title: __('Invoice awaiting approval'),
                body: __(':amount :currency for :client', ['amount' => number_format($invoice->total, 2), 'currency' => $invoice->currency, 'client' => $invoice->displayClientName()]),
                url: route('app.invoices.show', $invoice),
                icon: 'invoices',
            )));
    }

    private function doSend(Invoice $invoice, LedgerPostingService $ledger): void
    {
        if ($invoice->status !== 'draft') {
            return;
        }

        if ($invoice->warehouse_id && ! $invoice->stock_deducted) {
            app(\App\Services\StockAvailability::class)->guardInvoice($invoice);
        }

        DB::transaction(function () use ($invoice, $ledger) {
            $invoice->update(['status' => 'sent']);
            $invoice->capturePartySnapshot();

            if ($invoice->warehouse_id && ! $invoice->stock_deducted) {
                $this->applyStock($invoice, -1);
                $invoice->stock_deducted = true;
                $invoice->save();
            }

            $ledger->postInvoiceIssued($invoice);
        });

        AuditLog::record('invoice.send', $invoice, __('Sent invoice :number', ['number' => $invoice->invoice_number]));

        Webhook::trigger($invoice->company_id, 'invoice.sent', $this->webhookPayload($invoice));

        if ($invoice->company->zatca_sync_frequency === 'instant') {
            SyncInvoiceToZatca::dispatch($invoice->id);
        }
    }

    private function webhookPayload(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'status' => $invoice->status,
            'client_id' => $invoice->client_id,
            'total' => $invoice->total,
            'currency' => $invoice->currency,
            'issue_date' => $invoice->issue_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
        ];
    }

    private function applyStock(Invoice $invoice, int $direction): void
    {
        $invoice->loadMissing('items.item.kitComponents.componentItem');

        foreach ($invoice->items as $line) {
            if (! $line->item) {
                continue;
            }

            $baseQuantity = $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);

            // A kit never carries its own ItemStock row — selling one
            // deducts each of its components instead, scaled by how many
            // of that component one unit of the kit contains.
            if ($line->item->is_kit) {
                foreach ($line->item->kitComponents as $component) {
                    if (! $component->componentItem?->track_inventory) {
                        continue;
                    }

                    $this->adjustStock($component->component_item_id, $invoice->warehouse_id, (float) $component->quantity * $baseQuantity * $direction);
                }

                continue;
            }

            if (! $line->item->track_inventory) {
                continue;
            }

            $this->adjustStock($line->item_id, $invoice->warehouse_id, $baseQuantity * $direction);
        }
    }

    private function adjustStock(int $itemId, ?int $warehouseId, float $delta): void
    {
        $stock = ItemStock::firstOrCreate(
            ['item_id' => $itemId, 'warehouse_id' => $warehouseId],
            ['quantity' => 0]
        );

        $stock->increment('quantity', $delta);
    }

    /** @return array<int, InvoiceItem> the saved lines, in the order the rows were submitted */
    private function syncItems(Invoice $invoice, array $items): array
    {
        $saved = [];

        // array_values() re-ranks by submission order rather than the
        // original items[N] index — the line-item table supports drag
        // reordering, which moves a row's DOM position without renaming
        // its input names, so sort_order must come from where the row
        // landed, not the index it was first created with.
        foreach (array_values($items) as $sort => $row) {
            // Snapshot the item's Arabic name/description at the moment
            // this line is created — the print templates read these frozen
            // columns rather than the live Item, so editing the product
            // later doesn't retroactively rewrite an already-issued invoice.
            $item = ! empty($row['item_id']) ? Item::find($row['item_id']) : null;

            $line = new InvoiceItem([
                'invoice_id' => $invoice->id,
                'item_id' => $row['item_id'] ?? null,
                'unit_id' => $row['unit_id'] ?? null,
                'description' => $row['description'],
                'name_ar' => $item?->name_ar,
                'item_description' => $item?->description,
                'quantity' => $row['quantity'],
                'unit_price' => $row['unit_price'],
                'list_price' => $row['list_price'] ?? null,
                'discount_type' => $row['discount_type'] ?? null,
                'discount_value' => $row['discount_value'] ?? null,
                // Audit finding INV-04: freeze this item's cost as of right
                // now, the same way name_ar/item_description above are
                // frozen — so a profitability report for this sale later
                // reads back what it actually cost at the time, not
                // whatever the item's cost has since changed to.
                'unit_cost' => $item?->purchasePriceForUnit($row['unit_id'] ?? null),
                'vat_rate' => $row['vat_rate'] ?? TaxRate::defaultRate($invoice->company_id),
                'tax_rate_id' => $row['tax_rate_id'] ?? null,
                'sort_order' => $sort,
            ]);
            $line->recalculate();
            $line->save();
            $saved[] = $line;
        }

        return $saved;
    }

    /**
     * An edited draft is rewritten line by line (every old line is deleted and
     * recreated), and the form never carries the hidden sales-order link, so
     * the link — and any delivery note lines hung on the old line — must be
     * carried over by hand or the order forgets it was ever invoiced.
     * Each submitted row takes over the first unused old line for the same
     * item (or, for a free-text line, the same description).
     *
     * @return array<int, InvoiceItem|null> old line per submitted row, same order
     */
    private function matchOldLines(Invoice $invoice, array $rows): array
    {
        $key = fn ($itemId, $description) => $itemId ? 'i'.$itemId : 'd'.mb_strtolower(trim((string) $description));
        $pool = $invoice->items()->orderBy('sort_order')->orderBy('id')->get()->groupBy(fn ($l) => $key($l->item_id, $l->description));

        $matched = [];
        foreach (array_values($rows) as $row) {
            $bucket = $pool->get($key($row['item_id'] ?? null, $row['description'] ?? ''));
            $matched[] = $bucket && $bucket->isNotEmpty() ? $bucket->shift() : null;
        }

        return $matched;
    }

    /** Refuses an edit that would raise a linked line above what its sales order still allows. */
    private function salesOrderOverrun(Invoice $invoice, array $rows, array $matched): ?string
    {
        $newQty = [];
        $oldQty = [];
        foreach (array_values($rows) as $i => $row) {
            $old = $matched[$i] ?? null;
            if ($old?->sales_order_item_id) {
                $newQty[$old->sales_order_item_id] = ($newQty[$old->sales_order_item_id] ?? 0) + (float) $row['quantity'];
            }
        }
        foreach ($invoice->items()->whereNotNull('sales_order_item_id')->get() as $line) {
            $oldQty[$line->sales_order_item_id] = ($oldQty[$line->sales_order_item_id] ?? 0) + (float) $line->quantity;
        }

        foreach ($newQty as $orderItemId => $qty) {
            $orderItem = \App\Models\SalesOrderItem::find($orderItemId);
            if (! $orderItem) {
                continue;
            }
            $others = $orderItem->invoicedQuantity() - ($oldQty[$orderItemId] ?? 0);
            $allowed = round((float) $orderItem->quantity - $others, 3);
            if ($qty > $allowed + 0.0005) {
                return __('":item": only :left left to invoice on its sales order.', ['item' => $orderItem->description, 'left' => rtrim(rtrim(number_format(max($allowed, 0), 3, '.', ''), '0'), '.')]);
            }
        }

        return null;
    }

    private function validated(Request $request, ?Invoice $existing = null): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'client_id' => ['required', Rule::exists('clients', 'id')->where('company_id', $companyId)],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'salesperson_id' => ['nullable', Rule::exists('salespersons', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'cost_center_id' => \App\Support\CostCentreChoice::rule($companyId),
            // Settles an earlier advance (ZATCA type-386 prepayment
            // invoice) — see ZatcaXmlGenerator::generate()'s
            // $appliedPrepayment handling. Must belong to this company,
            // this same client, be issued (not draft/cancelled), and not
            // already applied to a different invoice — all three are
            // business rules a bare Rule::exists() can't express, so
            // they're checked together in one closure for one clear
            // error message.
            'applies_prepayment_invoice_id' => ['nullable', Rule::exists('prepayment_invoices', 'id')->where('company_id', $companyId), function ($attribute, $value, $fail) use ($request, $companyId) {
                if (! $value) {
                    return;
                }
                $prepayment = PrepaymentInvoice::where('company_id', $companyId)->find($value);
                if (! $prepayment || $prepayment->status !== 'issued') {
                    $fail(__('This prepayment invoice is not available to apply — it must be issued (not draft/cancelled).'));
                } elseif ((string) $prepayment->client_id !== (string) $request->input('client_id')) {
                    $fail(__('This prepayment invoice belongs to a different customer than the one selected for this invoice.'));
                } elseif ($prepayment->isApplied()) {
                    $fail(__('This prepayment invoice has already been applied to another invoice.'));
                }
            }],
            'type' => ['required', 'in:standard,simplified'],
            'issue_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:issue_date'],
            'currency' => ['nullable', 'string', Rule::in(Currencies::codes())],
            'exchange_rate' => ['nullable', 'numeric', 'min:0.000001'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'retention_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // Only meaningful at creation (the create form is the only
            // place these are submitted from — see store()); 'paid'/
            // 'partially_paid' record a real InvoicePayment, not just a
            // cosmetic label, so the upper-bound check against the
            // invoice's real total (only known once items are totaled)
            // happens inside store() itself, not here.
            'payment_mode' => ['nullable', 'in:cash,bank_transfer,card,other'],
            'payment_status' => ['nullable', 'in:unpaid,paid,partially_paid'],
            'amount_paid' => ['nullable', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'customer_po' => ['nullable', 'string', 'max:100'],
            'early_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'early_discount_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.unit_id' => ['nullable', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['nullable', 'in:fixed,percent'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            // Security audit finding M-02: when a tax_rate_id is present,
            // the numeric vat_rate submitted alongside it must actually
            // match that tax rate's real percentage.
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100', new VatRateMatchesLinkedTaxRate],
            'items.*.tax_rate_id' => ['nullable', Rule::exists('tax_rates', 'id')->where('company_id', $companyId)],
        ]);

        $data['items'] = \App\Support\LineDiscount::normalizeRows($data['items'] ?? [], Auth::user()->company->allowsLineDiscounts($existing));
        \App\Support\DiscountLimit::enforce(Auth::user(), $data['items'], $data['discount_type'] ?? null, $data['discount_value'] ?? null);
        \App\Support\BelowCostWarning::flash(Auth::user(), $data['items'], $data['discount_type'] ?? null, $data['discount_value'] ?? null);

        return $data;
    }

    private function nextNumberPreview($company): string
    {
        if ($company->branch_document_numbering) {
            $branch = \App\Models\Branch::find($company->default_branch_id);
            if ($branch && $branch->invoice_prefix) {
                return $company->invoice_prefix.'-'.$branch->invoice_prefix.'-'.str_pad((string) $branch->next_invoice_number, 5, '0', STR_PAD_LEFT);
            }
        }

        return $company->invoice_prefix.'-'.str_pad((string) $company->next_invoice_number, 5, '0', STR_PAD_LEFT);
    }
}
