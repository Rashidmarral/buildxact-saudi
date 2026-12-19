<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Contract;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;

/**
 * Tells the people who manage accounting that a contract is inside its renewal
 * notice window. One reminder per contract per end date: renewing (moving the
 * end date) re-arms it.
 */
class SendContractRenewalReminders extends Command
{
    protected $signature = 'contracts:send-renewal-reminders';

    protected $description = 'Notify about active contracts that are inside their renewal notice window';

    public function handle(): int
    {
        $sent = 0;

        Company::where('status', 'active')->each(function (Company $company) use (&$sent) {
            if (! $company->isOperational()) {
                return;
            }

            $contracts = Contract::withoutGlobalScopes()
                ->where('company_id', $company->id)->where('status', 'active')->whereNotNull('end_date')
                ->whereDate('end_date', '>=', now()->toDateString())->get()
                ->filter(fn (Contract $c) => $c->end_date->lte(now()->startOfDay()->addDays((int) $c->renewal_notice_days))
                    && $c->reminded_for_end_date?->toDateString() !== $c->end_date->toDateString());

            if ($contracts->isEmpty()) {
                return;
            }

            $users = User::where('company_id', $company->id)->get()->filter(fn (User $u) => $u->hasPermission('accounting'));

            foreach ($contracts as $contract) {
                $days = $contract->daysLeft();

                $users->each(fn (User $u) => $u->notify(new GenericNotification(
                    category: 'reminders',
                    title: __('Contract ending soon'),
                    body: __(':title (:party) ends on :date (in :days day(s)).:renew', [
                        'title' => $contract->title, 'party' => $contract->counterpartyName(), 'date' => $contract->end_date->format('Y-m-d'), 'days' => $days,
                        'renew' => $contract->auto_renews ? ' '.__('It renews automatically unless cancelled.') : '',
                    ]),
                    url: route('app.contracts.edit', $contract),
                    icon: 'accounting',
                )));

                $contract->forceFill(['reminded_for_end_date' => $contract->end_date])->save();
                $sent++;
            }
        });

        $this->info("Sent {$sent} contract reminder(s).");

        return self::SUCCESS;
    }
}
