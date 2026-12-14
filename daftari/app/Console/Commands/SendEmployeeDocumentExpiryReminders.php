<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;

/**
 * A weekly digest, not a daily nag: when any active employee has a document
 * that expired or lapses within 60 days, the people with payroll access get one
 * notification a week listing the count, until the dates are updated.
 */
class SendEmployeeDocumentExpiryReminders extends Command
{
    protected $signature = 'employees:send-document-expiry-reminders';

    protected $description = 'Weekly digest to payroll users of employee documents that expired or expire within 60 days';

    public function handle(): int
    {
        $sent = 0;

        Company::where(fn ($q) => $q->whereNull('employee_doc_reminder_sent_at')->orWhere('employee_doc_reminder_sent_at', '<=', now()->subDays(7)))
            ->get()->each(function (Company $company) use (&$sent) {
                $expired = 0;
                $soon = 0;
                foreach (Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('status', 'active')->get() as $employee) {
                    foreach ($employee->documentsExpiringWithin(60) as $date) {
                        $date->isPast() ? $expired++ : $soon++;
                    }
                }

                if ($expired + $soon === 0) {
                    return;
                }

                $body = __(':expired expired and :soon expiring within 60 days — update the employee records or renew the documents.', ['expired' => $expired, 'soon' => $soon]);
                User::where('company_id', $company->id)->get()
                    ->filter(fn (User $u) => $u->hasPermission('payroll'))
                    ->each(fn (User $u) => $u->notify(new GenericNotification(
                        category: 'reminders', title: __('Employee documents need attention'), body: $body,
                        url: route('app.employee-documents.index', [], false), icon: 'alert',
                    )));

                $company->update(['employee_doc_reminder_sent_at' => now()]);
                $sent++;
            });

        $this->info("Sent employee document reminders for {$sent} compan".($sent === 1 ? 'y' : 'ies').'.');

        return self::SUCCESS;
    }
}
