<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\PurchaseOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PurchaseOrderMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    /** @see InvoiceMail::$pdfBase64 */
    private readonly string $pdfBase64;

    public function __construct(public readonly PurchaseOrder $order, string $pdfBinary)
    {
        $this->pdfBase64 = base64_encode($pdfBinary);
    }

    public function envelope(): Envelope
    {
        $company = $this->order->company;
        $this->applyTenantMailConfig($company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: __('Purchase order :number from :company', ['number' => $this->order->po_number, 'company' => $company->name]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.purchase-order', with: ['order' => $this->order, 'company' => $this->order->company, 'supplier' => $this->order->supplier]);
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => base64_decode($this->pdfBase64), $this->order->po_number.'.pdf')->withMime('application/pdf'),
        ];
    }
}
