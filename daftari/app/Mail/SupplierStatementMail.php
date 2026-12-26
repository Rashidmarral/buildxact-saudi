<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\Company;
use App\Models\Supplier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A supplier's statement of account sent to the supplier so both sides can
 * agree a balance before a payment run. Same shape as StatementMail (the
 * PDF is stored base64 so it survives the queue).
 */
class SupplierStatementMail extends Mailable implements ShouldQueue
{
    use AppliesTenantMailConfig, Queueable, SerializesModels;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    private readonly string $pdfBase64;

    public function __construct(
        public readonly Supplier $supplier,
        public readonly Company $company,
        public readonly float $closingBalance,
        string $pdfBinary,
        public readonly ?string $currency = null,
    ) {
        $this->pdfBase64 = base64_encode($pdfBinary);
    }

    public function envelope(): Envelope
    {
        $this->applyTenantMailConfig($this->company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $this->company->name),
            replyTo: \App\Support\MailReplyTo::for($this->company),
            subject: __('Statement of account from :company', ['company' => $this->company->name]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.supplier-statement', with: [
            'supplier' => $this->supplier,
            'company' => $this->company,
            'closingBalance' => $this->closingBalance,
            'currency' => $this->currency ?? $this->company->currency,
        ]);
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => base64_decode($this->pdfBase64), __('Statement of Account').'.pdf')->withMime('application/pdf'),
        ];
    }
}
