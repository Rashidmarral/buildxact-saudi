<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\PaymentVoucher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** "We paid you X on this date against these bills." */
class PaymentAdviceMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly PaymentVoucher $voucher) {}

    public function envelope(): Envelope
    {
        $company = $this->voucher->company;
        $this->applyTenantMailConfig($company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            replyTo: \App\Support\MailReplyTo::for($company),
            subject: __('Payment advice :number from :company', ['number' => $this->voucher->voucher_number, 'company' => $company->name]),
        );
    }

    public function content(): Content
    {
        $v = $this->voucher;

        // The bills this payment settled: one linked directly, or the allocations of a voucher linked afterwards.
        $bills = $v->billPaymentAllocations->isNotEmpty()
            ? $v->billPaymentAllocations->map(fn ($a) => ['number' => $a->bill?->bill_number, 'amount' => (float) $a->amount])->all()
            : ($v->bill ? [['number' => $v->bill->bill_number, 'amount' => (float) $v->amount]] : []);

        return new Content(markdown: 'mail.payment-advice', with: [
            'voucher' => $v, 'company' => $v->company, 'payee' => $v->supplier?->name ?: $v->payee_name, 'bills' => $bills,
        ]);
    }
}
