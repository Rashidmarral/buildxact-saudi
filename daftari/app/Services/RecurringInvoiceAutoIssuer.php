<?php

namespace App\Services;

use App\Exceptions\PeriodLockedException;
use App\Jobs\SyncInvoiceToZatca;
use App\Mail\InvoiceMail;
use App\Models\AuditLog;
use App\Models\CostCenterLink;
use App\Models\Invoice;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Models\Webhook;
use App\Notifications\GenericNotification;
use App\Services\Accounting\LedgerPostingService;
use App\Services\ApprovalChainService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Issues (and optionally emails) the draft a recurring schedule just
 * generated, for schedules that opted in. It is deliberately conservative:
 * anything that would normally need a person (credit hold, required cost
 * center, an approval threshold or chain, stock, a locked period) leaves the
 * invoice as a draft and tells the schedule's creator why, instead of
 * bypassing the control.
 */
class RecurringInvoiceAutoIssuer
{
    public function __construct(
        private readonly LedgerPostingService $ledger,
        private readonly CompanyMailService $mailService,
        private readonly MpdfRenderer $renderer,
    ) {}

    /** @return string 'issued', 'issued_and_emailed', or 'draft' (left for a person) */
    public function handle(RecurringInvoice $schedule, Invoice $invoice): string
    {
        $invoice->loadMissing('client', 'company');

        if ($reason = $this->blockReason($invoice)) {
            return $this->leaveAsDraft($schedule, $invoice, $reason);
        }

        try {
            DB::transaction(function () use ($invoice) {
                $invoice->update(['status' => 'sent']);
                $invoice->capturePartySnapshot();
                $this->ledger->postInvoiceIssued($invoice);
            });
        } catch (PeriodLockedException $e) {
            $invoice->refresh();

            return $this->leaveAsDraft($schedule, $invoice, __('the accounting period is locked'));
        }

        $invoice->refresh();

        AuditLog::record('invoice.send', $invoice, __('Sent invoice :number', ['number' => $invoice->invoice_number]).' ('.__('automatically, from recurring invoice ":title"', ['title' => $schedule->title]).')', $schedule->created_by);

        Webhook::trigger($invoice->company_id, 'invoice.sent', [
            'id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'status' => $invoice->status,
            'client_id' => $invoice->client_id, 'total' => $invoice->total, 'currency' => $invoice->currency,
            'issue_date' => $invoice->issue_date?->toDateString(), 'due_date' => $invoice->due_date?->toDateString(),
        ]);

        if ($invoice->company->zatca_sync_frequency === 'instant') {
            SyncInvoiceToZatca::dispatch($invoice->id);
        }

        $note = null;
        $emailed = false;

        if ($schedule->auto_email) {
            if (! $invoice->client?->email) {
                $note = __('issued, but not emailed: the client has no email');
            } elseif ($invoice->requiresZatcaClearanceBeforeDelivery()) {
                $note = __('issued, but not emailed: it must be cleared by ZATCA first');
            } else {
                $this->mailService->applyFor($invoice->company);
                Mail::to($invoice->client->email)->send(new InvoiceMail($invoice, $this->renderer->render('documents.print.pdf', $invoice->pdfData())));
                $emailed = true;
            }
        }

        $schedule->forceFill(['last_auto_issue_note' => $note])->save();

        if ($note) {
            $this->notifyCreator($schedule, $invoice, $note);
        }

        return $emailed ? 'issued_and_emailed' : 'issued';
    }

    private function blockReason(Invoice $invoice): ?string
    {
        $company = $invoice->company;

        if ($invoice->warehouse_id) {
            return __('it moves stock, which needs a person');
        }

        if ($reason = $invoice->client?->creditBlockReason($invoice)) {
            return $reason;
        }

        if ($company->cost_center_required_on_sales
            && ! CostCenterLink::where('company_id', $invoice->company_id)->where('entity_type', 'invoice')->where('entity_id', $invoice->id)->exists()) {
            return __('the company requires a cost center on every invoice');
        }

        $chain = app(ApprovalChainService::class);
        $needsApproval = $chain->isConfigured('invoice')
            ? $chain->applicableSteps('invoice', (float) $invoice->total)->isNotEmpty()
            : $company->invoiceRequiresApproval((float) $invoice->total);

        return $needsApproval ? __('its total needs approval') : null;
    }

    private function leaveAsDraft(RecurringInvoice $schedule, Invoice $invoice, string $reason): string
    {
        $note = __('left as a draft: :reason', ['reason' => $reason]);
        $schedule->forceFill(['last_auto_issue_note' => mb_substr($note, 0, 255)])->save();
        $this->notifyCreator($schedule, $invoice, $note);

        return 'draft';
    }

    private function notifyCreator(RecurringInvoice $schedule, Invoice $invoice, string $note): void
    {
        User::find($schedule->created_by)?->notify(new GenericNotification(
            category: 'sales',
            title: __('Recurring invoice needs your attention'),
            body: __('Invoice :number from ":title": :note.', ['number' => $invoice->invoice_number, 'title' => $schedule->title, 'note' => $note]),
            url: route('app.invoices.show', $invoice),
            icon: 'invoices',
        ));
    }
}
