<?php

namespace App\Services\Accounting;

use App\Exceptions\PeriodLockedException;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\FixedAsset;
use Carbon\Carbon;

/**
 * Posts one month of straight-line depreciation for every active,
 * not-yet-fully-depreciated asset in a company. Safe to run more than
 * once for the same month — see the sourceId packing note below for how
 * that idempotency is achieved without a dedicated tracking table.
 */
class AssetDepreciationService
{
    public function __construct(private LedgerPostingService $ledger) {}

    /**
     * "i have added more asset before and never run depreciation like
     * those asset registered in previous month" — postForCompany() alone
     * only ever posts ONE month (today's, by default), so an asset
     * registered months ago with nobody clicking "Run depreciation" in
     * between stayed at zero accumulated depreciation forever; the next
     * run would only ever add the current month on top of that gap, not
     * close it. This walks every month from the earliest active asset's
     * acquisition month through the current one and posts each in turn —
     * already-posted months are a no-op (see sourceIdFor()), so this is
     * exactly as safe to call every time as postForCompany() itself was.
     *
     * Never attempts a month the books are locked through — that month
     * is skipped, not treated as a reason to give up on every later,
     * genuinely open month this same run would otherwise have caught
     * up too; whatever depreciation predates the lock is something a
     * correcting journal entry handles, not this.
     */
    public function postCatchUpForCompany(Company $company): int
    {
        $earliestAcquisition = FixedAsset::where('company_id', $company->id)->where('status', 'active')->min('acquisition_date');

        if (! $earliestAcquisition) {
            return 0;
        }

        $period = Carbon::parse($earliestAcquisition)->startOfMonth();
        $end = now()->startOfMonth();
        $totalPosted = 0;

        while ($period->lte($end)) {
            try {
                $totalPosted += $this->postForCompany($company, $period->copy());
            } catch (PeriodLockedException) {
                // This month is closed — move on to the next one rather
                // than aborting the whole catch-up here.
            }

            $period->addMonthNoOverflow();
        }

        return $totalPosted;
    }

    public function postForCompany(Company $company, ?Carbon $period = null): int
    {
        $period ??= now();

        $depreciationAccount = AccountMapping::resolve($company->id, 'DEPRECIATION_EXPENSE_DEFAULT');
        $accumulatedAccount = AccountMapping::resolve($company->id, 'ACCUMULATED_DEPRECIATION_DEFAULT');

        if (! $depreciationAccount || ! $accumulatedAccount) {
            return 0;
        }

        $assets = FixedAsset::where('company_id', $company->id)->where('status', 'active')->get();
        $posted = 0;

        foreach ($assets as $asset) {
            if ($asset->isFullyDepreciated()) {
                continue;
            }

            // A catch-up run walks months starting from the EARLIEST
            // active asset's acquisition date — an asset bought later
            // than that must never be charged depreciation for a month
            // before it existed.
            if (Carbon::parse($asset->acquisition_date)->startOfMonth()->gt($period->copy()->startOfMonth())) {
                continue;
            }

            // An asset brought in with opening accumulated depreciation already
            // has everything up to its opening month on the books — only later
            // months are depreciated from here on.
            if ($asset->depreciation_opening_date && $period->copy()->endOfMonth()->lte($asset->depreciation_opening_date->copy()->endOfMonth())) {
                continue;
            }

            $amount = min($asset->monthlyDepreciation(), $asset->remainingDepreciable());

            if ($amount <= 0) {
                continue;
            }

            $entry = $this->ledger->post(
                $company,
                'fixed_asset_depreciation',
                $this->sourceIdFor($asset, $period),
                __('Depreciation — :name (:code), :period', [
                    'name' => $asset->name,
                    'code' => $asset->asset_code,
                    'period' => $period->format('Y-m'),
                ]),
                $period->copy()->endOfMonth(),
                [
                    ['account_id' => $depreciationAccount->id, 'debit' => $amount],
                    ['account_id' => $accumulatedAccount->id, 'credit' => $amount],
                ]
            );

            if ($entry) {
                $asset->increment('accumulated_depreciation', $amount);
                $posted++;
            }
        }

        return $posted;
    }

    /**
     * LedgerPostingService's duplicate-posting guard keys on
     * (source_type, source_id) alone — there's no separate "period" column
     * to key on. Packing asset_id and year/month into one bigint gives
     * each (asset, month) pair its own unique, deterministic id under the
     * existing "fixed_asset_depreciation" source_type, so re-running this
     * for a month that's already posted is naturally a no-op instead of
     * needing a new tracking table.
     */
    private function sourceIdFor(FixedAsset $asset, Carbon $period): int
    {
        return $asset->id * 1_000_000 + ($period->year * 100 + $period->month);
    }
}
