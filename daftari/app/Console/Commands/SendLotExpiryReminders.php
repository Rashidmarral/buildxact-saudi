<?php

namespace App\Console\Commands;

use App\Models\ItemLot;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;

/**
 * Warns users with Inventory access when stock lots are about to expire (or
 * already have) while quantity is still on hand. One notification per company
 * per run, listing how many lots are involved; a lot is reported once per
 * expiry date (item_lots.expiry_reminded_for), and editing the date re-arms it.
 */
class SendLotExpiryReminders extends Command
{
    protected $signature = 'lots:send-expiry-reminders {--days=30 : Warn this many days ahead}';

    protected $description = 'Notify Inventory users once when lots on hand are close to (or past) their expiry date';

    public function handle(): int
    {
        $horizon = now()->addDays(max(1, (int) $this->option('days')))->toDateString();

        $lots = ItemLot::withoutGlobalScopes()
            ->with(['item' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', $horizon)
            ->where(fn ($q) => $q->whereNull('expiry_reminded_for')->orWhereColumn('expiry_reminded_for', '!=', 'expiry_date'))
            ->get();

        $sent = 0;

        foreach ($lots->groupBy('company_id') as $companyId => $companyLots) {
            $expired = $companyLots->filter(fn (ItemLot $l) => $l->expiry_date->isPast() && ! $l->expiry_date->isToday())->count();
            $soon = $companyLots->count() - $expired;

            $body = $expired > 0
                ? __(':soon lot(s) expiring soon and :expired already expired — check them before they are sold', ['soon' => $soon, 'expired' => $expired])
                : __(':soon lot(s) expiring within :days days', ['soon' => $soon, 'days' => (int) $this->option('days')]);

            User::where('company_id', $companyId)->get()
                ->filter(fn (User $user) => $user->hasPermission('inventory'))
                ->each(fn (User $user) => $user->notify(new GenericNotification(
                    category: 'reminders',
                    title: __('Stock lots expiring'),
                    body: $body,
                    url: route('app.item-lots.index', ['expiry' => 'expiring']),
                    icon: 'inventory',
                )));

            ItemLot::withoutGlobalScopes()->whereIn('id', $companyLots->pluck('id'))
                ->update(['expiry_reminded_for' => \Illuminate\Support\Facades\DB::raw('expiry_date')]);
            $sent++;
        }

        $this->info("Sent {$sent} lot expiry reminder(s).");

        return self::SUCCESS;
    }
}
