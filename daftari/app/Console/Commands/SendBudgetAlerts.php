<?php

namespace App\Console\Commands;

use App\Models\Budget;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Warns accounting users the first time an expense budget line reaches 80%
 * and again at 100% of its yearly amount. The highest level already sent is
 * kept on the line so a day-by-day run never repeats an alert.
 */
class SendBudgetAlerts extends Command
{
    protected $signature = 'budgets:send-alerts';

    protected $description = 'Notify when an expense budget line passes 80% or 100% of its amount';

    public function handle(): int
    {
        $sent = 0;
        $year = (int) now()->year;

        $budgets = Budget::withoutGlobalScopes()->where('status', 'active')->where('fiscal_year', $year)->with(['lines.account'])->get();

        foreach ($budgets as $budget) {
            $company = \App\Models\Company::find($budget->company_id);

            if (! $company || ! $company->isOperational()) {
                continue;
            }

            foreach ($budget->lines as $line) {
                $account = $line->account;

                if (! $account || $account->type !== 'expense' || (float) $line->amount <= 0) {
                    continue;
                }

                $row = DB::table('journal_entry_lines as l')
                    ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                    ->where('l.account_id', $account->id)
                    ->when($budget->cost_center_id, fn ($q) => $q->where('l.cost_center_id', $budget->cost_center_id))
                    ->whereBetween('e.entry_date', ["{$year}-01-01", "{$year}-12-31"])
                    ->selectRaw('COALESCE(SUM(l.debit),0) as d, COALESCE(SUM(l.credit),0) as c')->first();

                $actual = $account->normal_balance === 'credit' ? $row->c - $row->d : $row->d - $row->c;
                $pct = $actual / (float) $line->amount * 100;
                $level = $pct >= 100 ? 100 : ($pct >= 80 ? 80 : 0);

                if ($level <= (int) $line->alert_level) {
                    continue;
                }

                $line->forceFill(['alert_level' => $level])->save();

                User::where('company_id', $budget->company_id)->get()
                    ->filter(fn (User $u) => $u->hasPermission('accounting'))
                    ->each(function (User $u) use ($budget, $account, $level, $pct, $actual, $line, &$sent) {
                        $u->notify(new GenericNotification(
                            category: 'alerts',
                            title: $level === 100 ? __('Budget exceeded: :account', ['account' => $account->name]) : __('Budget at 80%: :account', ['account' => $account->name]),
                            body: __(':name — spent :actual of :budget (:pct%)', ['name' => $budget->name, 'actual' => number_format($actual, 2), 'budget' => number_format((float) $line->amount, 2), 'pct' => number_format($pct, 0)]),
                            url: route('app.budgets.show', $budget),
                            icon: 'accounting',
                        ));
                        $sent++;
                    });
            }
        }

        $this->info("Sent {$sent} budget alert(s).");

        return self::SUCCESS;
    }
}
