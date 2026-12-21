<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\Rfq;
use App\Models\Supplier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RfqMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly Rfq $rfq, public readonly Supplier $supplier) {}

    public function envelope(): Envelope
    {
        $company = $this->rfq->company;
        $this->applyTenantMailConfig($company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: __('Request for quotation :number from :company', ['number' => $this->rfq->rfq_number, 'company' => $company->name]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.rfq', with: [
            'rfq' => $this->rfq->loadMissing('items.unit'), 'company' => $this->rfq->company, 'supplier' => $this->supplier,
        ]);
    }
}
