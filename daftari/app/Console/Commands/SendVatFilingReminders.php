<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Models\VatReturnPeriod;
use App\Notifications\GenericNotification;
use App\Support\VatPeriods;
use Illuminate\Console\Command;

/**
 * The dashboard already shows a banner when a VAT return is close to due, but
 * only to someone who opens the dashboard. This pushes the same warning to the
 * people who file: a week before the deadline, the day before, and once the
 * deadline has passed. Like the banner it only ever looks at the most recently
 * ended period, and stops nagging 45 days after the deadline.
 */
class SendVatFilingReminders extends Command
{
    protected $signature = 'vat:send-filing-reminders';

    protected $description = 'Notify users with Reports access when the latest VAT return is due soon or overdue and not yet recorded';

    public function handle(): int
    {
        $sent = 0;

        Company::whereNotNull('vat_number')->where('vat_number', '!=', '')->get()->each(function (Company $company) use (&$sent) {
            if (! $company->hasFeature('vat_return_report')) {
                return;
            }

            $current = VatPeriods::periodContaining($company->vat_filing_frequency ?: 'quarterly', now());
            $period = VatPeriods::periodContaining($company->vat_filing_frequency ?: 'quarterly', $current['start']->copy()->subDay());

            if ($company->books_start_date && $period['end']->lt($company->books_start_date)) {
                return;
            }

            $filed = VatReturnPeriod::withoutGlobalScopes()->where('company_id', $company->id)
                ->whereDate('period_start', $period['start']->toDateString())
                ->whereDate('period_end', $period['end']->toDateString())
                ->exists();
            if ($filed) {
                return;
            }

            $days = VatPeriods::dueInDays($period);
            $stage = match (true) {
                $days < -45 => null,
                $days < 0 => 'overdue',
                $days <= 1 => 'due1',
                $days <= 7 => 'due7',
                default => null,
            };
            if ($stage === null) {
                return;
            }

            $marker = $period['start']->toDateString().':'.$stage;
            if ($company->vat_reminder_sent_for === $marker) {
                return;
            }

            $label = app()->getLocale() === 'ar' ? $period['label_ar'] : $period['label_en'];
            $due = $period['due_date']->format('Y-m-d');
            $title = $stage === 'overdue' ? __('VAT return is overdue') : __('VAT return due soon');
            $body = $stage === 'overdue'
                ? __('The VAT return for :period was due on :date and is not recorded yet. Late filing carries a ZATCA penalty.', ['period' => $label, 'date' => $due])
                : __('The VAT return for :period is due on :date.', ['period' => $label, 'date' => $due]);

            User::where('company_id', $company->id)->get()
                ->filter(fn (User $u) => $u->hasPermission('reports'))
                ->each(fn (User $u) => $u->notify(new GenericNotification(
                    category: 'reminders', title: $title, body: $body,
                    url: route('app.reports.vat-returns.index', [], false), icon: 'alert',
                )));

            $company->update(['vat_reminder_sent_for' => $marker]);
            $sent++;
        });

        $this->info("Sent VAT filing reminders for {$sent} compan".($sent === 1 ? 'y' : 'ies').'.');

        return self::SUCCESS;
    }
}
