<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A plain "here is your document" email with the PDF attached, used for credit notes,
 * debit notes, delivery notes and sales orders. $rows is a small label => value summary
 * shown above the attachment note.
 */
class DocumentMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    /** @see InvoiceMail::$pdfBase64 */
    private readonly string $pdfBase64;

    /** @param array<string, string> $rows */
    public function __construct(
        public readonly Company $company,
        public readonly string $typeLabel,
        public readonly string $number,
        public readonly string $recipientName,
        public readonly array $rows,
        string $pdfBinary,
    ) {
        $this->pdfBase64 = base64_encode($pdfBinary);
    }

    public function envelope(): Envelope
    {
        $this->applyTenantMailConfig($this->company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $this->company->name),
            replyTo: \App\Support\MailReplyTo::for($this->company),
            subject: __(':type :number from :company', ['type' => $this->typeLabel, 'number' => $this->number, 'company' => $this->company->name]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.document', with: [
            'company' => $this->company, 'typeLabel' => $this->typeLabel, 'number' => $this->number, 'name' => $this->recipientName, 'rows' => $this->rows,
        ]);
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => base64_decode($this->pdfBase64), $this->number.'.pdf')->withMime('application/pdf')];
    }
}
