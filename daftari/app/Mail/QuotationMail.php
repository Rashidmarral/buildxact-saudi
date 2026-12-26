<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\Quotation;
use App\Services\EmailTemplateService;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class QuotationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    /** @see InvoiceMail::$pdfBase64 */
    private readonly string $pdfBase64;

    public function __construct(
        public readonly Quotation $quotation,
        string $pdfBinary,
        public readonly ?string $personalNote = null,
    ) {
        $this->pdfBase64 = base64_encode($pdfBinary);
    }

    public function envelope(): Envelope
    {
        $company = $this->quotation->company;
        $this->applyTenantMailConfig($company);
        $typeLabel = $this->quotation->type === 'proforma' ? __('Proforma Invoice') : __('Quotation');

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: $this->customTemplate()['subject'] ?? __(':type :number from :company', ['type' => $typeLabel, 'number' => $this->quotation->quotation_number, 'company' => $company->name]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.quotation',
            with: [
                'quotation' => $this->quotation,
                'company' => $this->quotation->company,
                'client' => $this->quotation->client,
                'typeLabel' => $this->quotation->type === 'proforma' ? __('Proforma Invoice') : __('Quotation'),
                'personalNote' => $this->personalNote,
                'customBody' => $this->customTemplate()['body'] ?? null,
            ],
        );
    }

    private function customTemplate(): ?array
    {
        $q = $this->quotation;

        return app(EmailTemplateService::class)->render($q->company, 'quotation', [
            'client_name' => $q->client?->name,
            'company_name' => $q->company->name,
            'document_type' => $q->type === 'proforma' ? __('Proforma Invoice') : __('Quotation'),
            'quotation_number' => $q->quotation_number,
            'issue_date' => $q->issue_date?->format('Y-m-d'),
            'expiry_date' => $q->expiry_date?->format('Y-m-d'),
            'total' => Money::format($q->total),
        ]);
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => base64_decode($this->pdfBase64), $this->quotation->quotation_number.'.pdf')
                ->withMime('application/pdf'),
        ];
    }
}
