<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\Invoice;
use App\Services\EmailTemplateService;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OverdueInvoiceReminderMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    /**
     * Ladder tier this reminder belongs to: 1 = friendly (7+ days overdue),
     * 2 = firm (14+ days), 3 = final notice (30+ days). Drives both the
     * subject line urgency and the wording of the body view.
     */
    public function __construct(
        public readonly Invoice $invoice,
        public readonly int $tier = 1,
    ) {}

    public function envelope(): Envelope
    {
        $company = $this->invoice->company;
        $this->applyTenantMailConfig($company);

        $subjects = [
            1 => __('Payment reminder: invoice :number from :company', ['number' => $this->invoice->invoice_number, 'company' => $company->name]),
            2 => __('Overdue notice: invoice :number from :company', ['number' => $this->invoice->invoice_number, 'company' => $company->name]),
            3 => __('Final notice: invoice :number from :company is seriously overdue', ['number' => $this->invoice->invoice_number, 'company' => $company->name]),
        ];

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: $this->customTemplate()['subject'] ?? ($subjects[$this->tier] ?? $subjects[1]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.overdue-invoice-reminder',
            with: [
                'invoice' => $this->invoice,
                'company' => $this->invoice->company,
                'client' => $this->invoice->client,
                'tier' => $this->tier,
                'daysOverdue' => $this->invoice->daysOverdue(),
                'customBody' => $this->customTemplate()['body'] ?? null,
            ],
        );
    }

    private function customTemplate(): ?array
    {
        $invoice = $this->invoice;
        $key = 'reminder_'.min(3, max(1, $this->tier));

        return app(EmailTemplateService::class)->render($invoice->company, $key, [
            'client_name' => $invoice->client?->name,
            'company_name' => $invoice->company->name,
            'invoice_number' => $invoice->invoice_number,
            'issue_date' => $invoice->issue_date?->format('Y-m-d'),
            'due_date' => $invoice->due_date?->format('Y-m-d'),
            'total' => Money::format($invoice->total),
            'balance_due' => Money::format(abs($invoice->balanceDue())),
            'days_overdue' => $invoice->daysOverdue(),
        ]);
    }
}
