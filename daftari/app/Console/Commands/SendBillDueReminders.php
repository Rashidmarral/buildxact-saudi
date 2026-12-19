<?php

namespace App\Console\Commands;

use App\Models\Bill;
use App\Models\Company;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;

/**
 * One in-app digest per company per day: supplier bills that are overdue or
 * fall due within the next few days, sent to everyone who can manage
 * purchases. Nothing is sent when nothing is due.
 */
class SendBillDueReminders extends Command
{
    protected $signature = 'bills:send-due-reminders {--days=3 : How many days ahead count as "due soon"}';

    protected $description = 'Notify purchasing users about supplier bills that are overdue or due soon';

    public function handle(): int
    {
        $horizon = now()->addDays((int) $this->option('days'))->toDateString();
        $sent = 0;

        $bills = Bill::withoutGlobalScopes()
            ->where('status', 'posted')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', $horizon)
            ->get()
            ->filter(fn (Bill $b) => $b->balanceDue() > 0.004)
            ->groupBy('company_id');

        foreach ($bills as $companyId => $companyBills) {
            $company = Company::find($companyId);

            if (! $company || ! $company->isOperational()) {
                continue;
            }

            $today = now()->startOfDay();
            $overdue = $companyBills->filter(fn (Bill $b) => $b->due_date->lt($today));
            $soon = $companyBills->reject(fn (Bill $b) => $b->due_date->lt($today));

            $parts = [];
            if ($overdue->isNotEmpty()) {
                $parts[] = __(':count overdue (:amount)', ['count' => $overdue->count(), 'amount' => number_format($overdue->sum(fn (Bill $b) => $b->balanceDue() * ((float) $b->exchange_rate ?: 1)), 2)]);
            }
            if ($soon->isNotEmpty()) {
                $parts[] = __(':count due within :days days (:amount)', ['count' => $soon->count(), 'days' => $this->option('days'), 'amount' => number_format($soon->sum(fn (Bill $b) => $b->balanceDue() * ((float) $b->exchange_rate ?: 1)), 2)]);
            }

            User::where('company_id', $companyId)->get()
                ->filter(fn (User $u) => $u->hasPermission('purchases'))
                ->each(function (User $user) use ($parts, &$sent) {
                    $user->notify(new GenericNotification(
                        category: 'reminders',
                        title: __('Supplier bills need attention'),
                        body: implode(' · ', $parts),
                        url: route('app.bills.index'),
                        icon: 'bills',
                    ));
                    $sent++;
                });
        }

        $this->info("Sent {$sent} bill reminder(s).");

        return self::SUCCESS;
    }
}
