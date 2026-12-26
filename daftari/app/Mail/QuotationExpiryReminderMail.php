<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\Quotation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Tells a client their quotation stops being valid in a few days. */
class QuotationExpiryReminderMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly Quotation $quotation) {}

    public function envelope(): Envelope
    {
        $company = $this->quotation->company;
        $this->applyTenantMailConfig($company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: __('Reminder: quotation :number from :company is valid until :date', [
                'number' => $this->quotation->quotation_number,
                'company' => $company->name,
                'date' => $this->quotation->expiry_date->format('Y-m-d'),
            ]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.quotation-expiry-reminder', with: [
            'quotation' => $this->quotation,
            'company' => $this->quotation->company,
            'client' => $this->quotation->client,
        ]);
    }
}
