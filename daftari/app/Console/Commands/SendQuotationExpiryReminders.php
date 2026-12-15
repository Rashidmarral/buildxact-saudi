<?php

namespace App\Console\Commands;

use App\Mail\QuotationExpiryReminderMail;
use App\Models\Company;
use App\Models\Quotation;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\CompanyMailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Warns the quotation's creator (and optionally the client) a few days before
 * an issued quotation lapses. Opt-in per company; each quotation is reminded
 * once. `quotations:expire` still closes it afterwards.
 */
class SendQuotationExpiryReminders extends Command
{
    protected $signature = 'quotations:send-expiry-reminders';

    protected $description = 'Remind creators (and optionally clients) that issued quotations are about to expire';

    public function handle(): int
    {
        $sent = 0;

        Company::where('quotation_expiry_reminder_enabled', true)->each(function (Company $company) use (&$sent) {
            if (! $company->isOperational()) {
                return;
            }

            $days = max(1, (int) ($company->quotation_expiry_reminder_days ?: 3));

            $quotations = Quotation::withoutGlobalScopes()
                ->with('client')
                ->where('company_id', $company->id)
                ->where('status', 'issued')
                ->whereNull('expiry_reminded_at')
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', now()->toDateString())
                ->whereDate('expiry_date', '<=', now()->addDays($days)->toDateString())
                ->get();

            foreach ($quotations as $quotation) {
                User::find($quotation->created_by)?->notify(new GenericNotification(
                    category: 'sales',
                    title: __('Quotation expiring soon'),
                    body: __('Quotation :number is valid until :date. Follow up with the client before it lapses.', ['number' => $quotation->quotation_number, 'date' => $quotation->expiry_date->format('Y-m-d')]),
                    url: route('app.quotations.show', $quotation),
                    icon: 'quotations',
                ));

                if ($company->quotation_expiry_reminder_email_client && $quotation->client?->email) {
                    app(CompanyMailService::class)->applyFor($company);
                    Mail::to($quotation->client->email)->send(new QuotationExpiryReminderMail($quotation));
                }

                $quotation->forceFill(['expiry_reminded_at' => now()])->save();
                $sent++;
            }
        });

        $this->info("Sent {$sent} quotation expiry reminder(s).");

        return self::SUCCESS;
    }
}
