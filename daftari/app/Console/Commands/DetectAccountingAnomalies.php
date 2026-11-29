<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Audit\CompanyAuditService;
use Illuminate\Console\Command;

/**
 * "Write a background script that flags suspicious transactions" — runs
 * CompanyAuditService's negative-balance and expense-spike checks for
 * every company, for the current month to date, and notifies users with
 * audit access once a day while either keeps finding something. The
 * Company Audit page (app.audit.index) already surfaces the same two
 * checks live whenever someone opens it; this is the unattended half —
 * an owner who never opens that page still gets told.
 */
class DetectAccountingAnomalies extends Command
{
    protected $signature = 'audit:detect-anomalies';

    protected $description = 'Flag negative account balances and unusually large expenses for every company, notifying audit-permission users once a day while an issue persists';

    public function handle(CompanyAuditService $audit): int
    {
        $companiesFlagged = 0;

        foreach (Company::withoutGlobalScopes()->get() as $company) {
            if ($this->checkCompany($company, $audit)) {
                $companiesFlagged++;
            }
        }

        $this->info("Found anomalies for {$companiesFlagged} company/companies.");

        return self::SUCCESS;
    }

    private function checkCompany(Company $company, CompanyAuditService $audit): bool
    {
        $to = now();
        $from = $to->copy()->startOfMonth();

        $result = $audit->run($company, $from, $to);

        $totalItems = collect($result['sections'])
            ->whereIn('key', ['negative_balances', 'expense_spikes'])
            ->sum(fn (array $section) => $section['items']->count());

        if ($totalItems === 0) {
            return false;
        }

        if (! $company->last_anomaly_alert_sent_at?->isToday()) {
            $this->notifyUsers($company, $totalItems);
            $company->update(['last_anomaly_alert_sent_at' => now()]);
        }

        return true;
    }

    private function notifyUsers(Company $company, int $count): void
    {
        $body = __(':count account balance(s) or expense(s) look wrong — overdrawn accounts, an abnormal revenue balance, or an expense far above a vendor\'s recent average. Review the Company Audit page.', ['count' => $count]);

        User::where('company_id', $company->id)
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('audit'))
            ->each(fn (User $user) => $user->notify(new GenericNotification(
                title: __('Anomaly check found :count issue(s)', ['count' => $count]),
                body: $body,
                url: route('app.audit.index'),
                icon: 'alert',
            )));
    }
}
