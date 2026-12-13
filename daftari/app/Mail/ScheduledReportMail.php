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

class ScheduledReportMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly Company $company, public readonly array $report) {}

    public function envelope(): Envelope
    {
        $this->applyTenantMailConfig($this->company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $this->company->name),
            subject: $this->company->name.' — '.$this->report['title'].' ('.$this->report['subtitle'].')',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.scheduled-report', with: ['company' => $this->company, 'report' => $this->report]);
    }

    public function csv(): string
    {
        $csv = "\xEF\xBB\xBF".$this->csvLine([$this->report['title'], $this->report['subtitle']]);
        foreach ($this->report['rows'] as [$label, $amount]) {
            $csv .= $this->csvLine([trim($label), $amount === null ? '' : number_format((float) $amount, 2, '.', '')]);
        }

        return $csv;
    }

    public function attachments(): array
    {
        $csv = $this->csv();

        return [Attachment::fromData(fn () => $csv, str_replace(' ', '-', strtolower($this->report['title'])).'.csv')->withMime('text/csv')];
    }

    private function csvLine(array $cells): string
    {
        // A leading = + - @ would be run as a formula by Excel; prefix it so the cell stays text.
        return implode(',', array_map(fn ($c) => '"'.str_replace('"', '""', preg_match('/^[=+\-@]/', (string) $c) && ! is_numeric($c) ? "'".$c : (string) $c).'"', $cells))."\n";
    }
}
