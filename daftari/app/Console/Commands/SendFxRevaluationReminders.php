<?php

namespace App\Console\Commands;

use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;

/**
 * "FX revaluation... no live FX feed, no scheduled auto-run" — making
 * this run fully unattended would need a live exchange-rate source,
 * which means picking a third-party API (cost, reliability, which
 * currencies) and trusting its numbers in a financial posting — a real
 * product decision, not something to bake in silently behind a
 * scheduled command. The safe version of "automate it": once a month,
 * check whether a company actually HAS an open foreign-currency AR/AP
 * balance (the same check FxRevaluationController::openForeignBalances()
 * runs), and if so, remind whoever can act on it — rather than this
 * staying forgotten until someone happens to open the page. A company
 * that only ever trades in its own base currency is never notified at
 * all.
 */
class SendFxRevaluationReminders extends Command
{
    protected $signature = 'fx:send-revaluation-reminders';

    protected $description = 'Remind users with Accounting access once a month when a company has an open foreign-currency balance due for FX revaluation';

    public function handle(): int
    {
        $period = now()->format('Y-m');
        $asOf = now()->endOfDay();
        $notified = 0;

        Company::whereNotNull('currency')
            ->where(fn ($q) => $q->whereNull('fx_revaluation_reminder_sent_for')->orWhere('fx_revaluation_reminder_sent_for', '!=', $period))
            ->get()
            ->each(function (Company $company) use ($asOf, $period, &$notified) {
                if (! $this->hasOpenForeignBalance($company, $asOf)) {
                    return;
                }

                $this->notifyCompany($company);
                $company->update(['fx_revaluation_reminder_sent_for' => $period]);
                $notified++;
            });

        $this->info("Notified {$notified} compan".($notified === 1 ? 'y' : 'ies')." about an open FX revaluation.");

        return self::SUCCESS;
    }

    /**
     * Same existence check as FxRevaluationController::
     * openForeignBalances(), without building the full rate-entry table
     * this only needs a yes/no answer from.
     */
    private function hasOpenForeignBalance(Company $company, \Illuminate\Support\Carbon $asOf): bool
    {
        $hasOpenInvoice = Invoice::where('company_id', $company->id)
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->where('currency', '!=', $company->currency)
            ->where('issue_date', '<=', $asOf)
            ->get()
            ->contains(fn (Invoice $invoice) => $invoice->balanceDue() > 0.004);

        if ($hasOpenInvoice) {
            return true;
        }

        return Bill::where('company_id', $company->id)
            ->whereNotIn('status', ['draft', 'void'])
            ->where('currency', '!=', $company->currency)
            ->where('bill_date', '<=', $asOf)
            ->get()
            ->contains(fn (Bill $bill) => $bill->balanceDue() > 0.004);
    }

    private function notifyCompany(Company $company): void
    {
        User::where('company_id', $company->id)
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('accounting'))
            ->each(fn (User $user) => $user->notify(new GenericNotification(
                category: 'reminders',
                title: __('FX revaluation is due'),
                body: __('You have an open foreign-currency balance this month — review and post this period\'s unrealized FX revaluation.'),
                url: route('app.fx-revaluations.create'),
                icon: 'alert',
            )));
    }
}
