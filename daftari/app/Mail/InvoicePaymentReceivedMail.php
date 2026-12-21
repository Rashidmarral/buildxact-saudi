<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\InvoicePayment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** "We received your payment" — sent to the client when a payment is recorded (opt-in). */
class InvoicePaymentReceivedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly InvoicePayment $payment) {}

    public function envelope(): Envelope
    {
        $invoice = $this->payment->invoice;
        $company = $invoice->company;
        $this->applyTenantMailConfig($company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: __('Payment received for invoice :number — thank you', ['number' => $invoice->invoice_number]),
        );
    }

    public function content(): Content
    {
        $invoice = $this->payment->invoice;

        return new Content(
            markdown: 'mail.invoice-payment-received',
            with: ['payment' => $this->payment, 'invoice' => $invoice, 'company' => $invoice->company, 'client' => $invoice->client],
        );
    }
}
