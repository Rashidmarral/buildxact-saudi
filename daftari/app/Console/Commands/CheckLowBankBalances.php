<?php

namespace App\Console\Commands;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;

class CheckLowBankBalances extends Command
{
    protected $signature = 'bank:check-low-balances';

    protected $description = 'Notify users with cash and bank access when an account falls below its minimum balance, once per dip';

    public function handle(): int
    {
        $sent = 0;

        foreach (Company::withoutGlobalScopes()->get() as $company) {
            $sent += $this->checkCompany($company);
        }

        $this->info("Sent low-balance alerts for {$sent} account(s).");

        return self::SUCCESS;
    }

    private function checkCompany(Company $company): int
    {
        $accounts = BankAccount::withoutGlobalScopes()->where('company_id', $company->id)
            ->where('is_active', true)->where('is_personal', false)->whereNotNull('min_balance')->get();

        $newlyLow = [];

        foreach ($accounts as $account) {
            $balance = $account->currentBalance();
            $below = $balance < (float) $account->min_balance;

            if (! $below && $account->low_balance_notified_at !== null) {
                $account->forceFill(['low_balance_notified_at' => null])->save();
            }

            if ($below && $account->low_balance_notified_at === null) {
                $newlyLow[] = [$account, $balance];
            }
        }

        if ($newlyLow === []) {
            return 0;
        }

        $body = count($newlyLow) === 1
            ? __(':account is at :balance :currency, below its minimum of :min.', [
                'account' => $newlyLow[0][0]->name,
                'balance' => number_format($newlyLow[0][1], 2),
                'currency' => $newlyLow[0][0]->currency,
                'min' => number_format((float) $newlyLow[0][0]->min_balance, 2),
            ])
            : __(':count accounts are below their minimum balance.', ['count' => count($newlyLow)]);

        User::where('company_id', $company->id)->get()
            ->filter(fn (User $user) => $user->hasPermission('cash_banks'))
            ->each(fn (User $user) => $user->notify(new GenericNotification(
                category: 'alerts',
                title: __('Low balance alert'),
                body: $body,
                url: route('app.bank-accounts.index'),
                icon: 'bank',
            )));

        foreach ($newlyLow as [$account]) {
            $account->forceFill(['low_balance_notified_at' => now()])->save();
        }

        return count($newlyLow);
    }
}
