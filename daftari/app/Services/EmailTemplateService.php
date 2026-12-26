<?php

namespace App\Services;

use App\Models\Company;
use App\Models\EmailTemplate;

/**
 * A company's own wording for the emails it sends to its customers. A saved
 * template replaces the subject and the opening message; the details table,
 * the pay/respond button and the sign-off stay as designed. With nothing
 * saved the built-in wording is used unchanged.
 *
 * Text is plain with {placeholders}. Values are escaped, so a template (or a
 * client name) can never inject markup into the email.
 */
class EmailTemplateService
{
    /** key => [label, placeholders, default subject, default body] */
    public static function definitions(): array
    {
        $invoiceVars = ['client_name', 'company_name', 'invoice_number', 'issue_date', 'due_date', 'total', 'balance_due'];

        return [
            'invoice' => [
                'label' => __('Invoice email'),
                'placeholders' => $invoiceVars,
                'subject' => 'Invoice {invoice_number} from {company_name}',
                'body' => "Dear {client_name},\n\nPlease find attached invoice {invoice_number} from {company_name}.",
            ],
            'quotation' => [
                'label' => __('Quotation / proforma email'),
                'placeholders' => ['client_name', 'company_name', 'document_type', 'quotation_number', 'issue_date', 'expiry_date', 'total'],
                'subject' => '{document_type} {quotation_number} from {company_name}',
                'body' => "Dear {client_name},\n\nPlease find attached {document_type} {quotation_number} from {company_name}.",
            ],
            'statement' => [
                'label' => __('Statement of account email'),
                'placeholders' => ['client_name', 'company_name', 'balance'],
                'subject' => 'Statement of Account from {company_name}',
                'body' => "Dear {client_name},\n\nPlease find attached your statement of account from {company_name}.",
            ],
            'reminder_due' => [
                'label' => __('Upcoming due date reminder'),
                'placeholders' => array_merge($invoiceVars, ['days_until_due']),
                'subject' => 'Reminder: invoice {invoice_number} from {company_name} is due on {due_date}',
                'body' => "Dear {client_name},\n\nThis is a friendly reminder that invoice {invoice_number} from {company_name} falls due on {due_date}, in {days_until_due} day(s).",
            ],
            'reminder_1' => [
                'label' => __('Payment reminder (first, friendly)'),
                'placeholders' => array_merge($invoiceVars, ['days_overdue']),
                'subject' => 'Payment reminder: invoice {invoice_number} from {company_name}',
                'body' => "Dear {client_name},\n\nThis is a friendly reminder that invoice {invoice_number} from {company_name} is now {days_overdue} day(s) past its due date.",
            ],
            'reminder_2' => [
                'label' => __('Payment reminder (second, firm)'),
                'placeholders' => array_merge($invoiceVars, ['days_overdue']),
                'subject' => 'Overdue notice: invoice {invoice_number} from {company_name}',
                'body' => "Dear {client_name},\n\nInvoice {invoice_number} from {company_name} is now {days_overdue} day(s) overdue. This is a second reminder - please arrange payment as soon as possible.",
            ],
            'reminder_3' => [
                'label' => __('Payment reminder (final notice)'),
                'placeholders' => array_merge($invoiceVars, ['days_overdue']),
                'subject' => 'Final notice: invoice {invoice_number} from {company_name} is seriously overdue',
                'body' => "Dear {client_name},\n\nInvoice {invoice_number} from {company_name} is now {days_overdue} day(s) past its due date and remains unpaid despite earlier reminders. Please settle this balance immediately to avoid further action.",
            ],
        ];
    }

    public static function keys(): array
    {
        return array_keys(self::definitions());
    }

    /**
     * The company's saved template rendered with $vars, or null to keep the
     * built-in wording. 'body' comes back HTML-escaped, with single line
     * breaks preserved for the markdown mail layout.
     *
     * @param  array<string, scalar|null>  $vars
     * @return array{subject: string, body: string}|null
     */
    public function render(Company $company, string $key, array $vars): ?array
    {
        $template = EmailTemplate::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('key', $key)->first();

        if (! $template) {
            return null;
        }

        $subject = trim(preg_replace('/\s+/', ' ', $this->fill($template->subject, $vars, false)));
        $body = $this->fill($template->body, $vars, true);

        return [
            'subject' => $subject,
            'body' => str_replace(["\r\n", "\r", "\n"], "  \n", trim($body)),
        ];
    }

    private function fill(string $text, array $vars, bool $escape): string
    {
        $text = $escape ? e($text) : $text;

        return preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($vars, $escape) {
            if (! array_key_exists($m[1], $vars)) {
                return $m[0]; // unknown placeholder stays visible so the typo is noticed
            }
            $value = (string) ($vars[$m[1]] ?? '');

            return $escape ? e($value) : $value;
        }, $text);
    }
}
