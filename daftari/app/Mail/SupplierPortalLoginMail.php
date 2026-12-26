<?php

namespace App\Mail;

use App\Models\Supplier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SupplierPortalLoginMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly Supplier $supplier, public readonly string $loginUrl) {}

    public function envelope(): Envelope
    {
        $company = $this->supplier->company;

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: __('Your supplier portal sign-in link for :company', ['company' => $company->name]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.supplier-portal-login', with: ['supplier' => $this->supplier, 'company' => $this->supplier->company, 'loginUrl' => $this->loginUrl]);
    }
}
