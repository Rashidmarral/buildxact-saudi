<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\FixedAsset;
use Illuminate\Support\Facades\DB;

/**
 * The acquire/dispose GL-posting logic behind a Fixed Asset's lifecycle —
 * extracted out of FixedAssetController so a second caller (the Machinery
 * & Equipment module: buying and selling machinery) can post the exact
 * same acquisition/disposal accounting instead of re-deriving it. A
 * machine's purchase and sale are, financially, nothing but a Fixed Asset
 * acquisition and disposal.
 */
class FixedAssetLifecycleService
{
    public function __construct(private LedgerPostingService $ledger) {}

    /**
     * Creates the FixedAsset row and posts its acquisition (debit Fixed
     * Assets, credit the paying bank/cash account or Accounts Payable when
     * unpaid) — identical to FixedAssetController::store()'s prior inline
     * logic. Silently skips posting (asset still created) when a required
     * account mapping is missing, matching the pre-existing behavior this
     * was extracted from.
     *
     * "i have create a bill for fixed asset but that fixed asset not
     * showing into my asset show page" — when $data['linked_bill_item_id']
     * is set (FixedAssetController's ?bill_item_id= flow), the Bill this
     * line belongs to already posted the exact same debit to the Fixed
     * Assets account when it was posted — this only ever creates the
     * tracking row, never a second acquisition entry on top of it.
     */
    public function acquire(Company $company, array $data): FixedAsset
    {
        $data['account_id'] = $data['account_id'] ?? AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT')?->id;

        return DB::transaction(function () use ($data, $company) {
            $asset = FixedAsset::create($data);

            if (! $asset->linked_bill_item_id) {
                $this->postAcquisitionJournal($company, $asset, 'fixed_asset', __('Acquired :name (:code)', ['name' => $asset->name, 'code' => $asset->asset_code]));
            }

            return $asset;
        });
    }

    /**
     * Corrects an asset's acquisition facts (cost, date, financing
     * account, etc.) after the fact — e.g. a machine registered with a
     * placeholder cost because the real purchase price wasn't known yet.
     * Only safe while nothing downstream has relied on the original
     * numbers: no depreciation posted against it, and not yet disposed.
     * Rebuilds the acquisition journal entry from scratch (deletePosting
     * + repost) rather than reverse()'s audit-trail-preserving approach,
     * since this is an in-place correction, not a cancellation.
     */
    public function amend(FixedAsset $fixedAsset, array $data): ?string
    {
        if ($fixedAsset->status !== 'active') {
            return __('This asset has already been disposed and cannot be amended.');
        }

        if ($fixedAsset->linked_bill_item_id) {
            return __('This asset is linked to a Bill, which already posted its acquisition cost — correct the Bill instead and its figures will carry over once posted again.');
        }

        if ((float) $fixedAsset->accumulated_depreciation > 0) {
            return $this->restate($fixedAsset, $data);
        }

        $company = $fixedAsset->company;
        $data['account_id'] = $data['account_id'] ?? AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT')?->id;

        DB::transaction(function () use ($data, $company, $fixedAsset) {
            $this->ledger->deletePosting($company, 'fixed_asset', $fixedAsset->id);
            $fixedAsset->update($data);
            $this->postAcquisitionJournal($company, $fixedAsset->refresh(), 'fixed_asset', __('Acquired :name (:code)', ['name' => $fixedAsset->name, 'code' => $fixedAsset->asset_code]));
        });

        return null;
    }

    /**
     * Corrects an asset that already has depreciation posted (e.g. the
     * cost was keyed wrongly). History is never edited: ONE correcting
     * journal is posted, dated today, that
     *   1. moves the Fixed Assets account (and the original paying
     *      account — bank/cash, or Accounts Payable) by the cost
     *      difference, and
     *   2. catches accumulated depreciation up to what the months
     *      already depreciated would have been at the corrected cost /
     *      salvage / life / method (a positive difference is extra
     *      expense, a negative one a depreciation credit-back).
     * Depreciation then continues normally on the corrected figures.
     * The acquisition date can't change here — that would reshuffle which
     * months were depreciated.
     */
    private function restate(FixedAsset $asset, array $data): ?string
    {
        if ($asset->depreciation_opening_date) {
            return __('This asset was imported with opening accumulated depreciation, so its cost, life and method cannot be restated here. Dispose it and register a corrected asset if the figures were wrong.');
        }

        if ((float) $asset->impairment_total > 0) {
            return __('This asset has been impaired, so its cost, life and method can no longer be restated here. Dispose it and register a corrected asset if the figures were wrong.');
        }

        if (isset($data['acquisition_date']) && ! $asset->acquisition_date->isSameDay(\Carbon\Carbon::parse($data['acquisition_date']))) {
            return __('The acquisition date cannot be changed once depreciation has been posted — only cost, salvage value, useful life, method and descriptive details can.');
        }

        $company = $asset->company;
        $fixedAssetsAccount = (isset($data['account_id']) ? Account::find($data['account_id']) : null)
            ?? $asset->account
            ?? AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT');
        $depreciationAccount = AccountMapping::resolve($company->id, 'DEPRECIATION_EXPENSE_DEFAULT');
        $accumulatedAccount = AccountMapping::resolve($company->id, 'ACCUMULATED_DEPRECIATION_DEFAULT');
        $creditAccount = $asset->bankAccount
            ? AccountMapping::resolve($company->id, $asset->bankAccount->type === 'cash' ? 'DEFAULT_CASH' : 'DEFAULT_BANK')
            : AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');

        if (! $fixedAssetsAccount || ! $depreciationAccount || ! $accumulatedAccount || ! $creditAccount) {
            return __('Cannot restate this asset: the Fixed Assets, Depreciation Expense, Accumulated Depreciation and payables/bank account mappings must all be configured.');
        }

        $oldCost = (float) $asset->acquisition_cost;
        $oldAccumulated = (float) $asset->accumulated_depreciation;
        $monthsPosted = \App\Models\JournalEntry::where('company_id', $company->id)
            ->where('source_type', 'fixed_asset_depreciation')
            ->whereBetween('source_id', [$asset->id * 1_000_000, ($asset->id + 1) * 1_000_000 - 1])
            ->count();

        $changes = ['name', 'serial_number', 'fixed_asset_category_id', 'branch_id', 'notes', 'acquisition_cost', 'salvage_value', 'useful_life_years', 'depreciation_method'];
        $preview = $asset->replicate();
        $preview->id = $asset->id;
        $preview->fill(array_intersect_key($data, array_flip($changes)));

        $newCost = (float) $preview->acquisition_cost;
        $newAccumulated = $monthsPosted > 0 ? $preview->expectedAccumulatedDepreciation($monthsPosted) : $oldAccumulated;
        $costDelta = round($newCost - $oldCost, 2);
        $depDelta = round($newAccumulated - $oldAccumulated, 2);

        $lines = [];
        if (abs($costDelta) > 0.004) {
            $lines[] = ['account_id' => $fixedAssetsAccount->id, ($costDelta > 0 ? 'debit' : 'credit') => abs($costDelta)];
            $lines[] = ['account_id' => $creditAccount->id, ($costDelta > 0 ? 'credit' : 'debit') => abs($costDelta)];
        }
        if (abs($depDelta) > 0.004) {
            $lines[] = ['account_id' => $depreciationAccount->id, ($depDelta > 0 ? 'debit' : 'credit') => abs($depDelta)];
            $lines[] = ['account_id' => $accumulatedAccount->id, ($depDelta > 0 ? 'credit' : 'debit') => abs($depDelta)];
        }

        try {
            DB::transaction(function () use ($asset, $data, $changes, $company, $lines, $newAccumulated) {
                if ($lines) {
                    $sequence = \App\Models\JournalEntry::where('company_id', $company->id)
                        ->where('source_type', 'fixed_asset_restatement')
                        ->whereBetween('source_id', [$asset->id * 1_000, $asset->id * 1_000 + 999])
                        ->count() + 1;

                    $this->ledger->post(
                        $company,
                        'fixed_asset_restatement',
                        $asset->id * 1_000 + $sequence,
                        __('Cost correction — :name (:code)', ['name' => $asset->name, 'code' => $asset->asset_code]),
                        now(),
                        $lines
                    );
                }

                $asset->update(array_intersect_key($data, array_flip($changes)) + ['accumulated_depreciation' => $newAccumulated]);
            });
        } catch (\App\Exceptions\PeriodLockedException) {
            return __('Today falls in a locked accounting period, so the correcting entry cannot be posted. Unlock the period or ask an accountant to adjust it.');
        }

        return null;
    }

    /**
     * Writes an asset down to a lower carrying value without disposing of it
     * (damage, obsolescence, a fall in recoverable value). One journal dated
     * $date: debit the chosen loss account, credit Accumulated Depreciation.
     * Depreciation then continues on what is left, spread over the remaining
     * life. Cannot take the net book value below zero.
     */
    public function impair(FixedAsset $asset, float $amount, \DateTimeInterface $date, ?int $lossAccountId, string $reason): ?string
    {
        if ($asset->status !== 'active') {
            return __('Only an active asset can be impaired.');
        }

        $amount = round($amount, 2);
        if ($amount <= 0.004) {
            return __('Enter the amount to write the asset down by.');
        }
        if ($amount > $asset->netBookValue() + 0.004) {
            return __('The write-down (:amount) cannot exceed the asset\'s net book value (:nbv).', ['amount' => number_format($amount, 2), 'nbv' => number_format($asset->netBookValue(), 2)]);
        }

        $company = $asset->company;
        $loss = $lossAccountId ? Account::where('company_id', $company->id)->where('type', 'expense')->where('is_active', true)->find($lossAccountId) : AccountMapping::resolve($company->id, 'DEFAULT_OPERATING_EXPENSES');
        $accumulated = AccountMapping::resolve($company->id, 'ACCUMULATED_DEPRECIATION_DEFAULT');

        if (! $loss || ! $accumulated) {
            return __('Cannot impair this asset: choose an expense account for the loss and make sure the Accumulated Depreciation mapping is configured.');
        }

        $monthsPosted = \App\Models\JournalEntry::where('company_id', $company->id)
            ->where('source_type', 'fixed_asset_depreciation')
            ->whereBetween('source_id', [$asset->id * 1_000_000, ($asset->id + 1) * 1_000_000 - 1])
            ->count();
        $remainingMonths = max(1, $asset->useful_life_years * 12 - $monthsPosted);

        try {
            DB::transaction(function () use ($asset, $amount, $date, $loss, $accumulated, $reason, $company, $remainingMonths) {
                $sequence = \App\Models\JournalEntry::where('company_id', $company->id)
                    ->where('source_type', 'fixed_asset_impairment')
                    ->whereBetween('source_id', [$asset->id * 1_000, $asset->id * 1_000 + 999])
                    ->count() + 1;

                $this->ledger->post(
                    $company,
                    'fixed_asset_impairment',
                    $asset->id * 1_000 + $sequence,
                    __('Impairment — :name (:code): :reason', ['name' => $asset->name, 'code' => $asset->asset_code, 'reason' => $reason]),
                    $date,
                    [
                        ['account_id' => $loss->id, 'debit' => $amount],
                        ['account_id' => $accumulated->id, 'credit' => $amount],
                    ]
                );

                $asset->accumulated_depreciation = round((float) $asset->accumulated_depreciation + $amount, 2);
                $asset->impairment_total = round((float) $asset->impairment_total + $amount, 2);
                if ($asset->depreciation_method !== 'declining_balance') {
                    $asset->post_impairment_monthly = round($asset->remainingDepreciable() / $remainingMonths, 2);
                }
                $asset->save();
            });
        } catch (\App\Exceptions\PeriodLockedException) {
            return __('That date falls in a locked accounting period, so the write-down cannot be posted.');
        }

        return null;
    }

    private function postAcquisitionJournal(Company $company, FixedAsset $asset, string $sourceType, string $description): void
    {
        $fixedAssetsAccount = Account::find($asset->account_id) ?? AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT');
        $creditAccount = $asset->bank_account_id
            ? AccountMapping::resolve($company->id, $asset->bankAccount->type === 'cash' ? 'DEFAULT_CASH' : 'DEFAULT_BANK')
            : AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');

        if ($fixedAssetsAccount && $creditAccount) {
            $this->ledger->post(
                $company,
                $sourceType,
                $asset->id,
                $description,
                $asset->acquisition_date,
                [
                    ['account_id' => $fixedAssetsAccount->id, 'debit' => (float) $asset->acquisition_cost],
                    ['account_id' => $creditAccount->id, 'credit' => (float) $asset->acquisition_cost],
                ]
            );
        }
    }

    /**
     * Posts disposal (reverse cost + accumulated depreciation, book any
     * cash proceeds, plug the gain/loss), then marks the asset disposed —
     * identical to FixedAssetController::dispose()'s prior inline logic.
     * Returns an error message (and posts/updates nothing) when the
     * required Fixed Assets account mapping is missing, so the caller can
     * flash a clear error instead of the transaction silently doing the
     * wrong thing (audit finding MEDIUM-3 — see FixedAssetDisposalTest).
     */
    public function dispose(FixedAsset $fixedAsset, float $proceeds, \DateTimeInterface $disposedAt): ?string
    {
        $company = $fixedAsset->company;
        $fixedAssetsAccount = $fixedAsset->account ?? AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT');
        $accumulatedAccount = AccountMapping::resolve($company->id, 'ACCUMULATED_DEPRECIATION_DEFAULT');
        $bankAccount = $fixedAsset->bankAccount
            ? AccountMapping::resolve($company->id, $fixedAsset->bankAccount->type === 'cash' ? 'DEFAULT_CASH' : 'DEFAULT_BANK')
            : AccountMapping::resolve($company->id, 'DEFAULT_BANK');

        if (! $fixedAssetsAccount) {
            return __('Cannot dispose this asset: no Fixed Assets account mapping is configured. Set one in Settings > Semantic Account Mappings, or link an account directly on the asset.');
        }

        $netBookValue = $fixedAsset->netBookValue();
        $gainLoss = round($proceeds - $netBookValue, 2);

        $lines = [
            ['account_id' => $fixedAssetsAccount->id, 'credit' => (float) $fixedAsset->acquisition_cost],
        ];
        if ($accumulatedAccount && (float) $fixedAsset->accumulated_depreciation > 0) {
            $lines[] = ['account_id' => $accumulatedAccount->id, 'debit' => (float) $fixedAsset->accumulated_depreciation];
        }
        if ($proceeds > 0 && $bankAccount) {
            $lines[] = ['account_id' => $bankAccount->id, 'debit' => $proceeds];
        }
        if (abs($gainLoss) > 0.005) {
            $plugAccount = $gainLoss > 0
                ? AccountMapping::resolve($company->id, 'OTHER_INCOME_DEFAULT')
                : AccountMapping::resolve($company->id, 'DEFAULT_OPERATING_EXPENSES');

            if ($plugAccount) {
                $lines[] = $gainLoss > 0
                    ? ['account_id' => $plugAccount->id, 'credit' => $gainLoss]
                    : ['account_id' => $plugAccount->id, 'debit' => abs($gainLoss)];
            }
        }

        DB::transaction(function () use ($fixedAsset, $company, $disposedAt, $lines, $proceeds) {
            $this->ledger->post(
                $company,
                'fixed_asset_disposal',
                $fixedAsset->id,
                __('Disposed :name (:code)', ['name' => $fixedAsset->name, 'code' => $fixedAsset->asset_code]),
                $disposedAt,
                $lines
            );

            $fixedAsset->update([
                'status' => 'disposed',
                'disposed_at' => $disposedAt,
                'disposal_proceeds' => $proceeds,
            ]);
        });

        return null;
    }

    /**
     * External accounts review finding: a Fixed Asset marked disposed
     * had no way back — amend() exists to correct the acquisition side
     * of a mistake, but nothing covered the disposal side (e.g. the
     * wrong asset disposed, or the wrong date/proceeds entered). The
     * disposal posting carries its own clean source_type/source_id
     * (see dispose() above), so the same deletePosting()-then-restore
     * pattern amend() already uses applies directly here. Accumulated
     * depreciation is left exactly as it stood at disposal — this only
     * undoes the disposal itself, putting the asset back to where it
     * was the moment before it was disposed.
     */
    public function undispose(FixedAsset $fixedAsset): ?string
    {
        if ($fixedAsset->status !== 'disposed') {
            return __('This asset has not been disposed.');
        }

        $company = $fixedAsset->company;

        DB::transaction(function () use ($fixedAsset, $company) {
            $this->ledger->deletePosting($company, 'fixed_asset_disposal', $fixedAsset->id);

            $fixedAsset->update([
                'status' => 'active',
                'disposed_at' => null,
                'disposal_proceeds' => null,
            ]);
        });

        return null;
    }
}
