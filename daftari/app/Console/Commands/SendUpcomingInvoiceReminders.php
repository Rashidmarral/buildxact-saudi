<?php

namespace App\Console\Commands;

use App\Mail\UpcomingInvoiceReminderMail;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\CompanyMailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Opt-in (companies.due_reminder_enabled): emails a client once, N days before
 * an unpaid invoice falls due. Overdue invoices belong to the dunning ladder
 * (invoices:send-overdue-reminders), so this only looks forward.
 */
class SendUpcomingInvoiceReminders extends Command
{
    protected $signature = 'invoices:send-due-reminders';

    protected $description = 'Email clients a friendly reminder a few days before an invoice is due';

    public function handle(CompanyMailService $mailService): int
    {
        $sent = 0;

        Company::withoutGlobalScopes()->where('due_reminder_enabled', true)->get()->each(function (Company $company) use ($mailService, &$sent) {
            $days = max(1, (int) ($company->due_reminder_days ?: 3));
            $today = now()->startOfDay();

            Invoice::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereIn('status', ['sent', 'partially_paid'])
                ->whereNull('disputed_at')
                ->whereNull('due_reminder_sent_at')
                ->whereNotNull('due_date')
                ->whereDate('due_date', '>=', $today->toDateString())
                ->whereDate('due_date', '<=', $today->copy()->addDays($days)->toDateString())
                ->with('client', 'company')
                ->get()
                ->each(function (Invoice $invoice) use ($mailService, &$sent) {
                    if (! $invoice->client?->email || $invoice->balanceDue() <= 0.004) {
                        return;
                    }

                    $mailService->applyFor($invoice->company);
                    Mail::to($invoice->client->email)->send(new UpcomingInvoiceReminderMail($invoice));
                    $invoice->forceFill(['due_reminder_sent_at' => now()])->save();
                    $sent++;
                });
        });

        $this->info("Sent {$sent} upcoming-due reminder(s).");

        return self::SUCCESS;
    }
}
