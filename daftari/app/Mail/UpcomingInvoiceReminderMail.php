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

/** A friendly heads-up sent a few days before an invoice falls due. */
class UpcomingInvoiceReminderMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly Invoice $invoice) {}

    public function envelope(): Envelope
    {
        $company = $this->invoice->company;
        $this->applyTenantMailConfig($company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: $this->customTemplate()['subject'] ?? __('Reminder: invoice :number from :company is due on :date', [
                'number' => $this->invoice->invoice_number,
                'company' => $company->name,
                'date' => $this->invoice->due_date->format('Y-m-d'),
            ]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.upcoming-invoice-reminder',
            with: [
                'invoice' => $this->invoice,
                'company' => $this->invoice->company,
                'client' => $this->invoice->client,
                'daysUntilDue' => $this->daysUntilDue(),
                'customBody' => $this->customTemplate()['body'] ?? null,
            ],
        );
    }

    private function daysUntilDue(): int
    {
        return max(0, (int) now()->startOfDay()->diffInDays($this->invoice->due_date->copy()->startOfDay(), false));
    }

    private function customTemplate(): ?array
    {
        $invoice = $this->invoice;

        return app(EmailTemplateService::class)->render($invoice->company, 'reminder_due', [
            'client_name' => $invoice->client?->name,
            'company_name' => $invoice->company->name,
            'invoice_number' => $invoice->invoice_number,
            'issue_date' => $invoice->issue_date?->format('Y-m-d'),
            'due_date' => $invoice->due_date?->format('Y-m-d'),
            'total' => Money::format($invoice->total),
            'balance_due' => Money::format(abs($invoice->balanceDue())),
            'days_until_due' => $this->daysUntilDue(),
        ]);
    }
}
