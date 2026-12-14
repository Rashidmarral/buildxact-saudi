<?php

namespace App\Services\Inventory;

use App\Models\Company;
use App\Models\InventorySnapshot;
use App\Models\ItemStock;
use App\Models\JournalEntryLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The app keeps only the CURRENT quantity per item and warehouse (there is
 * no movement history to replay), so a past date can't be rebuilt after the
 * fact. Instead a snapshot of stock and value is stored at the end of every
 * day; "stock as of 31 December" then reads the snapshot for that day.
 * Snapshots exist from the day they were first taken and cannot be created
 * for earlier dates.
 */
class InventorySnapshotService
{
    /** Take (or refresh) the snapshot for $date from the live stock. Returns the number of rows. */
    public function take(Company $company, ?Carbon $date = null): int
    {
        $date = ($date ?? now())->copy()->startOfDay();

        $stocks = ItemStock::withoutGlobalScopes()
            ->join('items', 'items.id', '=', 'item_stocks.item_id')
            ->leftJoin('warehouses', 'warehouses.id', '=', 'item_stocks.warehouse_id')
            ->where('items.company_id', $company->id)
            ->where('items.track_inventory', true)
            ->get(['item_stocks.item_id', 'item_stocks.warehouse_id', 'item_stocks.quantity', 'items.name as item_name', 'items.sku', 'items.purchase_price', 'warehouses.name as warehouse_name']);

        return DB::transaction(function () use ($company, $date, $stocks) {
            InventorySnapshot::withoutGlobalScopes()->where('company_id', $company->id)->whereDate('snapshot_date', $date->toDateString())->delete();

            $rows = [];
            foreach ($stocks as $s) {
                $quantity = round((float) $s->quantity, 4);
                $cost = round((float) ($s->purchase_price ?? 0), 4);
                $rows[] = [
                    'company_id' => $company->id,
                    'snapshot_date' => $date->toDateString(),
                    'item_id' => $s->item_id,
                    'warehouse_id' => $s->warehouse_id,
                    'item_name' => $s->item_name,
                    'sku' => $s->sku,
                    'warehouse_name' => $s->warehouse_name,
                    'quantity' => $quantity,
                    'unit_cost' => $cost,
                    'value' => round($quantity * $cost, 2),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                InventorySnapshot::withoutGlobalScopes()->insert($chunk);
            }

            return count($rows);
        });
    }

    /** Keep every day for about 13 months and only month-ends before that. */
    public function prune(Company $company): int
    {
        $cutoff = now()->subDays(400)->toDateString();

        return InventorySnapshot::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereDate('snapshot_date', '<', $cutoff)
            ->get(['id', 'snapshot_date'])
            ->filter(fn ($r) => ! $r->snapshot_date->isSameDay($r->snapshot_date->copy()->endOfMonth()))
            ->pipe(function ($old) {
                $ids = $old->pluck('id')->all();
                foreach (array_chunk($ids, 500) as $chunk) {
                    InventorySnapshot::withoutGlobalScopes()->whereIn('id', $chunk)->delete();
                }

                return count($ids);
            });
    }

    /** The most recent snapshot date on or before $asOf, or null when none exists that early. */
    public function dateFor(Company $company, Carbon $asOf): ?Carbon
    {
        $date = InventorySnapshot::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereDate('snapshot_date', '<=', $asOf->toDateString())
            ->max('snapshot_date');

        return $date ? Carbon::parse($date) : null;
    }

    /** The books' own view: what the Inventory account held at the end of $asOf, from journal lines. */
    public function glBalance(Company $company, Carbon $asOf): ?float
    {
        $account = \App\Models\AccountMapping::resolve($company->id, 'INVENTORY_ASSET');
        if (! $account) {
            return null;
        }

        $base = JournalEntryLine::withoutGlobalScopes()
            ->where('account_id', $account->id)
            ->whereHas('journalEntry', fn ($q) => $q->withoutGlobalScopes()->whereDate('entry_date', '<=', $asOf->toDateString()));

        $debit = (float) (clone $base)->sum('debit');
        $credit = (float) (clone $base)->sum('credit');

        return round($account->normal_balance === 'debit' ? $debit - $credit : $credit - $debit, 2);
    }
}
