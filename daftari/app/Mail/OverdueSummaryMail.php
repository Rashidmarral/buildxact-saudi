<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\Client;
use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/** One email listing every overdue invoice of a client, with the total owed. */
class OverdueSummaryMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(
        public readonly Company $company,
        public readonly Client $client,
        public readonly Collection $invoices,
        public readonly float $total,
    ) {}

    public function envelope(): Envelope
    {
        $this->applyTenantMailConfig($this->company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $this->company->name),
            subject: __('Overdue invoices from :company', ['company' => $this->company->name]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.overdue-summary', with: [
            'company' => $this->company,
            'client' => $this->client,
            'invoices' => $this->invoices,
            'total' => $this->total,
        ]);
    }
}
