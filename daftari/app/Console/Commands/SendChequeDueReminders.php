<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;

/** One daily in-app digest of cheques that are due (or overdue) and still uncleared. */
class SendChequeDueReminders extends Command
{
    protected $signature = 'cheques:send-due-reminders {--days=2 : How many days ahead count as "due soon"}';

    protected $description = 'Notify cash & bank users about cheques that are due or overdue and not yet cleared';

    public function handle(): int
    {
        $horizon = now()->addDays((int) $this->option('days'))->toDateString();
        $sent = 0;

        $byCompany = [];
        foreach (['in' => ReceiptVoucher::class, 'out' => PaymentVoucher::class] as $dir => $model) {
            $model::withoutGlobalScopes()
                ->where('method', 'cheque')->where('status', 'issued')
                ->whereNull('cheque_cleared_at')->whereNotNull('cheque_date')
                ->whereDate('cheque_date', '<=', $horizon)
                ->get()
                ->each(function ($v) use (&$byCompany, $dir) {
                    $byCompany[$v->company_id][$dir][] = (float) $v->amount;
                });
        }

        foreach ($byCompany as $companyId => $groups) {
            $company = Company::find($companyId);
            if (! $company || ! $company->isOperational()) {
                continue;
            }

            $parts = [];
            if (! empty($groups['in'])) {
                $parts[] = __(':count cheque(s) to collect (:amount)', ['count' => count($groups['in']), 'amount' => number_format(array_sum($groups['in']), 2)]);
            }
            if (! empty($groups['out'])) {
                $parts[] = __(':count cheque(s) to pay out (:amount)', ['count' => count($groups['out']), 'amount' => number_format(array_sum($groups['out']), 2)]);
            }

            User::where('company_id', $companyId)->get()
                ->filter(fn (User $u) => $u->hasPermission('cash_banks'))
                ->each(function (User $user) use ($parts, &$sent) {
                    $user->notify(new GenericNotification(
                        category: 'reminders',
                        title: __('Cheques need attention'),
                        body: implode(' · ', $parts),
                        url: route('app.cheques.index', ['status' => 'due']),
                        icon: 'bank',
                    ));
                    $sent++;
                });
        }

        $this->info("Sent {$sent} cheque reminder(s).");

        return self::SUCCESS;
    }
}
