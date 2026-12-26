<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** An employee's own payslip PDF, mailed to the address on their record. */
class PayslipMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    private readonly string $pdfBase64;

    public function __construct(
        public readonly Employee $employee,
        public readonly PayrollRun $payrollRun,
        public readonly Company $company,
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
            subject: __('Your payslip for :period from :company', ['period' => $this->payrollRun->pay_date?->format('F Y') ?? $this->payrollRun->run_number, 'company' => $this->company->name]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.payslip', with: ['employee' => $this->employee, 'payrollRun' => $this->payrollRun, 'company' => $this->company]);
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => base64_decode($this->pdfBase64), 'Payslip-'.$this->payrollRun->run_number.'.pdf')->withMime('application/pdf'),
        ];
    }
}
