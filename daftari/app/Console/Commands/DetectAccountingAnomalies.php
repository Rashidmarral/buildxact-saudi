<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Audit\CompanyAuditService;
use Illuminate\Console\Command;

/**
 * "Write a background script that flags suspicious transactions" — runs
 * CompanyAuditService's structural checks for every company, for the
 * current month to date, and notifies users with audit access once a
 * day while any of them keeps finding something. The Company Audit page
 * (app.audit.index) already surfaces every one of these checks live
 * whenever someone opens it; this is the unattended half — an owner who
 * never opens that page still gets told.
 *
 * Originally only counted the negative_balances/expense_spikes sections
 * (hence the name) — books_balance (trial-balance tie-out) and
 * vat_reconciliation were already computed by CompanyAuditService::run()
 * and shown on the page, but their status was never looked at here, so a
 * books-don't-balance or VAT-drift problem sat silent until someone
 * happened to open the audit page themselves. Now widened to every
 * structural section, including the newly added bank_reconciliation.
 */
class DetectAccountingAnomalies extends Command
{
    protected $signature = 'audit:detect-anomalies';

    protected $description = 'Flag a books/VAT/bank-reconciliation problem or an unusual balance/expense for every company, notifying audit-permission users once a day while an issue persists';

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

        // books_balance never carries itemized entries (see
        // CompanyAuditService::booksBalanceSection()) — it signals purely
        // through status, ok or critical, with 'items' always an empty
        // collection. Counting items->count() alone would therefore never
        // register a books-don't-balance problem at all. max(items count,
        // 1 if not ok) covers that shape without changing the count for
        // every other section here, where items and status already agree.
        $totalItems = collect($result['sections'])
            ->whereIn('key', ['negative_balances', 'expense_spikes', 'books_balance', 'vat_reconciliation', 'bank_reconciliation'])
            ->sum(fn (array $section) => max($section['items']->count(), $section['status'] !== 'ok' ? 1 : 0));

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
        $body = __(':count issue(s) found — an overdrawn account, an abnormal revenue balance, an expense far above a vendor\'s recent average, a trial balance that doesn\'t tie out, a VAT reconciliation difference, or a bank reconciliation difference. Review the Company Audit page.', ['count' => $count]);

        User::where('company_id', $company->id)
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('audit'))
            ->each(fn (User $user) => $user->notify(new GenericNotification(
                category: 'alerts',
                title: __('Anomaly check found :count issue(s)', ['count' => $count]),
                body: $body,
                url: route('app.audit.index'),
                icon: 'alert',
            )));
    }
}
