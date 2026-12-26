<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Inventory\InventorySnapshotService;
use Illuminate\Console\Command;

class SnapshotInventory extends Command
{
    protected $signature = 'inventory:snapshot';

    protected $description = 'Store today\'s stock quantities and values so inventory can be valued as of a past date later';

    public function handle(InventorySnapshotService $snapshots): int
    {
        $rows = 0;
        Company::query()->where('status', 'active')->each(function (Company $company) use ($snapshots, &$rows) {
            if (! $company->isOperational()) {
                return;
            }
            $rows += $snapshots->take($company);
            $snapshots->prune($company);
        });

        $this->info("Stored {$rows} stock snapshot row(s).");

        return self::SUCCESS;
    }
}
