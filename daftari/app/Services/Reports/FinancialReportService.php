<?php

namespace App\Services\Reports;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AdvanceCreditApplication;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\BankTransfer;
use App\Models\Bill;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\CostCenterLink;
use App\Models\Expense;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PaymentMode;
use App\Models\PaymentVoucher;
use App\Models\PosPayment;
use App\Models\PrepaymentInvoice;
use App\Models\PrepaymentInvoiceApplication;
use App\Models\Project;
use App\Models\ProjectCost;
use App\Models\ReceiptVoucher;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The GL-derived computations behind the Trial Balance, Balance Sheet and
 * Income Statement report pages (User\ReportController), extracted so the
 * public API (Api\V1\ReportApiController) can return the exact same
 * figures as JSON instead of re-deriving them from the ledger a second
 * time in a way that could quietly drift from the web report.
 */
class FinancialReportService
{
    /**
     * @return Collection<int, array{account: Account, debit: float, credit: float}>
     */
    public function trialBalance(Company $company, Carbon $from, Carbon $to): Collection
    {
        return Account::where('company_id', $company->id)
            ->where('is_active', true)
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($from, $to) {
                $debit = (float) $account->journalEntryLines()
                    ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))
                    ->sum('debit');
                $credit = (float) $account->journalEntryLines()
                    ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))
                    ->sum('credit');

                return ['account' => $account, 'debit' => $debit, 'credit' => $credit];
            })
            ->filter(fn ($row) => $row['debit'] > 0 || $row['credit'] > 0)
            ->values();
    }

    /**
     * A normal_balance-signed amount (positive = normal side, negative =
     * an overdrawn/abnormal balance) split into the Dr/Cr pair a Trial
     * Balance actually prints — never both columns filled, never a
     * negative number.
     *
     * @return array{debit: float, credit: float}
     */
    private function signedBalanceToDrCr(Account $account, float $signedBalance): array
    {
        if ($account->normal_balance === 'debit') {
            return $signedBalance >= 0 ? ['debit' => $signedBalance, 'credit' => 0.0] : ['debit' => 0.0, 'credit' => -$signedBalance];
        }

        return $signedBalance >= 0 ? ['debit' => 0.0, 'credit' => $signedBalance] : ['debit' => -$signedBalance, 'credit' => 0.0];
    }

    private function accountTypeLabel(string $type): string
    {
        return match ($type) {
            'asset' => __('Assets'),
            'liability' => __('Liabilities'),
            'equity' => __('Equity'),
            // Hamly-parity: this type's own column/code is still 'revenue'
            // everywhere else in the app (unchanged, to avoid touching a
            // column value every other report already depends on) — only
            // the Trial Balance's own displayed label changes to "Income",
            // matching the term a user comparing against Hamly's own
            // Trial Balance expects to see.
            'revenue' => __('Income'),
            'expense' => __('Expenses'),
            default => $type,
        };
    }

    /**
     * Hamly-parity gap: the plain trialBalance() above is a flat list
     * with period activity only — three existing callers
     * (ReportApiController, CompanyAuditService, the Year-End Audit
     * Pack) already depend on that exact shape, so it's left alone and
     * this is a separate method rather than a breaking change to it.
     *
     * Groups every account under its category (Account::categoryForCode()
     * — "Cash and cash equivalents", "Accounts Receivable", ...; an
     * account with no category, i.e. a company's own custom one, falls
     * into an "Other <type>" bucket) with Opening balance / Transactions
     * / Closing balance Dr/Cr column-pairs and a subtotal per category
     * and per account type, mirroring Hamly's Trial Balance exactly. The
     * grouped `rows` are always included (needed to compute the
     * subtotals anyway) — the view decides whether to print them
     * (trial-balance-detailed) or only the category subtotal line
     * (plain trial-balance).
     *
     * Every active account is listed, including one with zero opening,
     * period, and closing activity — a real trial balance is a complete
     * list of the chart of accounts, not just the subset that happened
     * to move this period. This used to filter those out, which could
     * make an entire type section (most often Equity/Income/Expenses on
     * a company with no activity yet in the selected range) disappear
     * from the report entirely, reading as a missing category rather
     * than "nothing posted here this period."
     *
     * $costCenterId/$locationId mirror the same optional dimension
     * filters generalLedger() already established — left null (the
     * default), every existing caller's exact pre-filter figures are
     * unchanged; an account whose activity is all outside the filtered
     * dimension still contributes its opening balance (computed the same
     * filtered way) and simply shows no transactions for the period.
     *
     * @return array{types: Collection, grand: array}
     */
    public function trialBalanceGrouped(Company $company, Carbon $from, Carbon $to, ?int $costCenterId = null, ?int $locationId = null): array
    {
        $openingAsOf = $from->copy()->subDay();

        $invoiceIdsForLocation = $billIdsForLocation = null;
        if ($locationId) {
            $invoiceIdsForLocation = Invoice::where('company_id', $company->id)->where('branch_id', $locationId)->pluck('id');
            $billIdsForLocation = Bill::where('company_id', $company->id)->where('branch_id', $locationId)->pluck('id');
        }

        $applyFilters = function ($query) use ($costCenterId, $locationId, $invoiceIdsForLocation, $billIdsForLocation) {
            if ($costCenterId) {
                $query->where('cost_center_id', $costCenterId);
            }

            if ($locationId) {
                $query->whereHas('journalEntry', fn ($jq) => $jq->where(
                    fn ($q) => $q->where(fn ($q2) => $q2->where('source_type', 'invoice')->whereIn('source_id', $invoiceIdsForLocation))
                        ->orWhere(fn ($q2) => $q2->where('source_type', 'bill')->whereIn('source_id', $billIdsForLocation))
                ));
            }
        };

        $rows = Account::where('company_id', $company->id)
            ->where('is_active', true)
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($from, $to, $openingAsOf, $applyFilters, $costCenterId, $locationId) {
                $openingSigned = $costCenterId || $locationId
                    ? $this->filteredAccountBalanceAsOf($account, $openingAsOf, $applyFilters)
                    : $this->accountBalanceAsOf($account, $openingAsOf);
                $periodDebit = (float) $account->journalEntryLines()
                    ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))
                    ->tap($applyFilters)
                    ->sum('debit');
                $periodCredit = (float) $account->journalEntryLines()
                    ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))
                    ->tap($applyFilters)
                    ->sum('credit');
                $closingSigned = $openingSigned + ($account->normal_balance === 'debit' ? $periodDebit - $periodCredit : $periodCredit - $periodDebit);

                $opening = $this->signedBalanceToDrCr($account, $openingSigned);
                $closing = $this->signedBalanceToDrCr($account, $closingSigned);

                return [
                    'account' => $account,
                    // Display-only relabel, scoped to this report: the
                    // stored category value (also read by the Balance
                    // Sheet, General Ledger, etc.) stays "Revenue" — only
                    // the Trial Balance's own grouping, which just
                    // renamed the type header itself to "Income" above,
                    // shows the matching category name instead of the
                    // now-inconsistent "Revenue".
                    'category' => ($account->category === 'Revenue' ? __('Income') : $account->category) ?? __('Other :type', ['type' => strtolower($this->accountTypeLabel($account->type))]),
                    'openingDebit' => $opening['debit'], 'openingCredit' => $opening['credit'],
                    'periodDebit' => $periodDebit, 'periodCredit' => $periodCredit,
                    'closingDebit' => $closing['debit'], 'closingCredit' => $closing['credit'],
                ];
            });

        $sumPairs = fn (Collection $rows) => [
            'openingDebit' => $rows->sum('openingDebit'), 'openingCredit' => $rows->sum('openingCredit'),
            'periodDebit' => $rows->sum('periodDebit'), 'periodCredit' => $rows->sum('periodCredit'),
            'closingDebit' => $rows->sum('closingDebit'), 'closingCredit' => $rows->sum('closingCredit'),
        ];

        $types = $rows->groupBy(fn ($r) => $r['account']->type)
            ->map(function (Collection $typeRows, string $type) use ($sumPairs) {
                $categories = $typeRows->groupBy('category')
                    ->map(fn (Collection $categoryRows) => ['rows' => $categoryRows->values()] + $sumPairs($categoryRows));

                return ['label' => $this->accountTypeLabel($type), 'categories' => $categories] + $sumPairs($typeRows);
            });

        $grand = $sumPairs($rows);

        return ['types' => $types, 'grand' => $grand];
    }

    /**
     * The full, multi-account General Ledger — the single most-requested
     * document in any year-end audit PBC list (every account, its opening
     * balance, every line posted to it in the period, and its closing
     * balance), as distinct from JournalController::ledger() which only
     * ever shows one account the user picks from a dropdown with no
     * export. An account with no opening balance and no activity in the
     * period is left out entirely — same convention as trialBalance().
     *
     * Hamly-parity gap: this used to take no filters at all and always
     * dumped every account, unbounded — $accountIds/$costCenterId/
     * $locationId are optional and all default to "no filter" so the
     * two existing callers (ReportController's own export paths, the
     * Year-End Audit Pack) are unaffected. A location has no column on
     * journal_entry_lines itself, so it's resolved the same best-effort
     * way journalExport() does: through the branch of the invoice/bill
     * that actually generated the entry.
     *
     * @return Collection<int, array{account: Account, openingBalance: float, lines: Collection, closingBalance: float, periodDebit: float, periodCredit: float}>
     */
    public function generalLedger(Company $company, Carbon $from, Carbon $to, ?Collection $accountIds = null, ?int $costCenterId = null, ?int $locationId = null): Collection
    {
        $invoiceIdsForLocation = $billIdsForLocation = null;
        if ($locationId) {
            $invoiceIdsForLocation = Invoice::where('company_id', $company->id)->where('branch_id', $locationId)->pluck('id');
            $billIdsForLocation = Bill::where('company_id', $company->id)->where('branch_id', $locationId)->pluck('id');
        }

        $applyFilters = function ($query) use ($costCenterId, $locationId, $invoiceIdsForLocation, $billIdsForLocation) {
            if ($costCenterId) {
                $query->where('cost_center_id', $costCenterId);
            }

            if ($locationId) {
                $query->whereHas('journalEntry', fn ($jq) => $jq->where(
                    fn ($q) => $q->where(fn ($q2) => $q2->where('source_type', 'invoice')->whereIn('source_id', $invoiceIdsForLocation))
                        ->orWhere(fn ($q2) => $q2->where('source_type', 'bill')->whereIn('source_id', $billIdsForLocation))
                ));
            }
        };

        $accountsQuery = Account::where('company_id', $company->id)->where('is_active', true);
        if ($accountIds && $accountIds->isNotEmpty()) {
            $accountsQuery->whereIn('id', $accountIds);
        }

        return $accountsQuery
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($from, $to, $applyFilters) {
                // whereDate(), not a raw Carbon comparison — see
                // fixedAssetSchedule()'s note: a lone `<`/`<=` against
                // this mixed date/datetime column is unreliable for an
                // entry whose own time isn't midnight (e.g. a month-end
                // depreciation run or a same-day reversal).
                $openingDebit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $from->toDateString()))->tap($applyFilters)->sum('debit');
                $openingCredit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $from->toDateString()))->tap($applyFilters)->sum('credit');
                $openingBalance = $account->normal_balance === 'debit' ? $openingDebit - $openingCredit : $openingCredit - $openingDebit;

                $lines = $account->journalEntryLines()
                    ->with('journalEntry')
                    ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))
                    ->tap($applyFilters)
                    ->get()
                    ->sortBy(fn ($l) => $l->journalEntry->entry_date.'-'.$l->id)
                    ->values();

                $running = $openingBalance;
                $lines = $lines->map(function ($line) use (&$running, $account) {
                    $running += $account->normal_balance === 'debit' ? ($line->debit - $line->credit) : ($line->credit - $line->debit);
                    $line->running_balance = $running;

                    return $line;
                });

                return [
                    'account' => $account,
                    'openingBalance' => $openingBalance,
                    'lines' => $lines,
                    'closingBalance' => $running,
                    'periodDebit' => (float) $lines->sum('debit'),
                    'periodCredit' => (float) $lines->sum('credit'),
                ];
            })
            ->filter(fn ($row) => $row['lines']->isNotEmpty() || abs($row['openingBalance']) > 0.005 || abs($row['closingBalance']) > 0.005)
            ->values();
    }

    /**
     * "add more reports... Account Statement" with filters by
     * "location, transaction type and user" — a statement of one OR
     * MORE ledger accounts at once (not the single account
     * JournalController::ledger() offers), each with its own opening
     * balance, filtered postings and running balance, narrowable by
     * source type (invoice/bill/manual/...), the user who posted it,
     * and — like generalLedger()'s own $locationId — the branch of the
     * invoice/bill that generated the line, resolved the same
     * best-effort way since a journal line carries no branch/location
     * column of its own. A manual/payment-voucher/expense posting has
     * no location to match, so it's excluded whenever $locationId is
     * set; the view says so plainly rather than letting that look like
     * "every posting at this location."
     *
     * When $sourceType, $userId, or $locationId narrows the lines shown, the opening
     * balance stays the account's real, unfiltered balance as of the
     * day before $from (so it still means something), but the running/
     * closing balance in this view is then a running total of only the
     * filtered lines — it will not equal the account's true closing
     * balance unless every excluded line happens to be outside the
     * filter too. That's the deliberate trade-off of an
     * audit/investigation view ("every posting of this type/by this
     * user"), not a bug.
     *
     * @return Collection<int, array{account: Account, openingBalance: float, lines: Collection, closingBalance: float, periodDebit: float, periodCredit: float}>
     */
    public function accountStatementMulti(Company $company, Collection $accountIds, Carbon $from, Carbon $to, ?string $sourceType, ?int $userId, ?int $locationId = null): Collection
    {
        $invoiceIdsForLocation = $billIdsForLocation = null;
        if ($locationId) {
            $invoiceIdsForLocation = Invoice::where('company_id', $company->id)->where('branch_id', $locationId)->pluck('id');
            $billIdsForLocation = Bill::where('company_id', $company->id)->where('branch_id', $locationId)->pluck('id');
        }

        return Account::where('company_id', $company->id)
            ->whereIn('id', $accountIds)
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($from, $to, $sourceType, $userId, $locationId, $invoiceIdsForLocation, $billIdsForLocation) {
                $openingDebit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $from->toDateString()))->sum('debit');
                $openingCredit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $from->toDateString()))->sum('credit');
                $openingBalance = $account->normal_balance === 'debit' ? $openingDebit - $openingCredit : $openingCredit - $openingDebit;

                $lines = $account->journalEntryLines()
                    ->with('journalEntry.creator')
                    ->whereHas('journalEntry', function ($q) use ($from, $to, $sourceType, $userId, $locationId, $invoiceIdsForLocation, $billIdsForLocation) {
                        $q->whereBetween('entry_date', [$from, $to])
                            ->when($sourceType, fn ($q2) => $q2->where('source_type', $sourceType))
                            ->when($userId, fn ($q2) => $q2->where('created_by', $userId))
                            ->when($locationId, fn ($q2) => $q2->where(
                                fn ($q3) => $q3->where(fn ($q4) => $q4->where('source_type', 'invoice')->whereIn('source_id', $invoiceIdsForLocation))
                                    ->orWhere(fn ($q4) => $q4->where('source_type', 'bill')->whereIn('source_id', $billIdsForLocation))
                            ));
                    })
                    ->get()
                    ->sortBy(fn ($l) => $l->journalEntry->entry_date.'-'.$l->id)
                    ->values();

                $running = $openingBalance;
                $lines = $lines->map(function ($line) use (&$running, $account) {
                    $running += $account->normal_balance === 'debit' ? ($line->debit - $line->credit) : ($line->credit - $line->debit);
                    $line->running_balance = $running;

                    return $line;
                });

                return [
                    'account' => $account,
                    'openingBalance' => $openingBalance,
                    'lines' => $lines,
                    'closingBalance' => $running,
                    'periodDebit' => (float) $lines->sum('debit'),
                    'periodCredit' => (float) $lines->sum('credit'),
                ];
            })
            ->values();
    }

    /**
     * The #2 most-requested document on a year-end audit PBC list after
     * the General Ledger: a fixed asset roll-forward — opening net book
     * value + additions − disposals − depreciation for the period =
     * closing net book value, tied to the GL rather than guessed from
     * the FixedAsset row's own running accumulated_depreciation (which
     * is a to-date total, not period-scoped). Depreciation posted for an
     * asset is found via FixedAssetDepreciationService's own
     * (source_type='fixed_asset_depreciation', source_id packing) —
     * each such entry's total debit is that run's depreciation amount,
     * account-agnostic so this doesn't care which account mapping a
     * company configured.
     *
     * An asset not yet acquired by $to, or already disposed before
     * $from, has nothing to say about this period and is left out.
     *
     * @return Collection<int, array{asset: FixedAsset, openingNbv: float, additions: float, depreciation: float, disposals: float, closingNbv: float}>
     */
    public function fixedAssetSchedule(Company $company, Carbon $from, Carbon $to): Collection
    {
        $depreciationThrough = function (FixedAsset $asset, Carbon $asOf) {
            // whereDate() wraps the column in SQL date(...) so a
            // depreciation entry's end-of-month timestamp (23:59:59, see
            // AssetDepreciationService) compares correctly against a
            // plain cutoff date — a raw `where('entry_date', '<=', ...)`
            // comparison is unreliable for a mixed date/datetime column.
            return (float) JournalEntry::where('company_id', $asset->company_id)
                ->where('source_type', 'fixed_asset_depreciation')
                ->whereBetween('source_id', [$asset->id * 1_000_000, $asset->id * 1_000_000 + 999_999])
                ->whereDate('entry_date', '<=', $asOf->toDateString())
                ->with('lines')
                ->get()
                ->sum(fn (JournalEntry $je) => $je->totalDebit());
        };

        return FixedAsset::where('company_id', $company->id)
            ->where('acquisition_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('disposed_at')->orWhere('disposed_at', '>=', $from))
            ->orderBy('acquisition_date')
            ->get()
            ->map(function (FixedAsset $asset) use ($from, $to, $depreciationThrough) {
                $existedBeforePeriod = $asset->acquisition_date->lt($from);
                $openingNbv = $existedBeforePeriod
                    ? round((float) $asset->acquisition_cost - $depreciationThrough($asset, $from->copy()->subDay()), 2)
                    : 0.0;
                $additions = $existedBeforePeriod ? 0.0 : round((float) $asset->acquisition_cost, 2);
                $depreciation = round($depreciationThrough($asset, $to) - $depreciationThrough($asset, $from->copy()->subDay()), 2);

                $disposedThisPeriod = $asset->disposed_at && $asset->disposed_at->between($from, $to);
                $nbvBeforeDisposal = round($openingNbv + $additions - $depreciation, 2);
                $disposals = $disposedThisPeriod ? $nbvBeforeDisposal : 0.0;

                return [
                    'asset' => $asset,
                    'openingNbv' => $openingNbv,
                    'additions' => $additions,
                    'depreciation' => $depreciation,
                    'disposals' => $disposals,
                    'closingNbv' => round($nbvBeforeDisposal - $disposals, 2),
                ];
            })
            ->values();
    }

    /**
     * "add more detailed reports... compare" — merges a report's current-
     * period line rows with the same shape computed for a comparison
     * period (prior period / prior year), matching how Zoho/QuickBooks/
     * Xero show both side by side rather than making you run the report
     * twice. Keys on the account id where there is one, or on the
     * pseudo-row's own 'key'/'label' (balanceSheet()'s synthesized
     * "Retained earnings"/"Current year earnings" rows have no account).
     * An account that
     * only has activity in one of the two periods still gets a row,
     * with the other side at 0 — never silently dropped.
     *
     * @param  Collection<int, array<string, mixed>>  $current
     * @param  Collection<int, array<string, mixed>>  $prior
     * @return Collection<int, array<string, mixed>>
     */
    public function mergeComparison(Collection $current, Collection $prior, string $valueKey): Collection
    {
        $keyFor = fn ($row) => $row['account']?->id ?? 'pseudo:'.($row['key'] ?? $row['label'] ?? '');
        $merged = [];

        foreach ($current as $row) {
            $merged[$keyFor($row)] = $row + ['priorAmount' => 0.0];
        }

        foreach ($prior as $row) {
            $key = $keyFor($row);
            if (isset($merged[$key])) {
                $merged[$key]['priorAmount'] = (float) $row[$valueKey];
            } else {
                $merged[$key] = [...$row, $valueKey => 0.0, 'priorAmount' => (float) $row[$valueKey]];
            }
        }

        return collect($merged)
            ->sortBy(fn ($row) => $row['account']?->code ?? $row['label'] ?? '')
            ->values();
    }

    /**
     * A single account's balance as of a date, reused by balanceSheet(),
     * netIncomeToDate(), and statementOfChangesInEquity() so the
     * whereDate()-safe comparison (see FixedAssetSchedule's note: a
     * lone `<=` against this mixed date/datetime column is unreliable
     * when an entry's own time isn't midnight) lives in exactly one
     * place.
     */
    private function accountBalanceAsOf(Account $account, Carbon $asOf): float
    {
        $debit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOf->toDateString()))->sum('debit');
        $credit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOf->toDateString()))->sum('credit');

        return $account->normal_balance === 'debit' ? $debit - $credit : $credit - $debit;
    }

    /**
     * "Balance Sheet Fix: ensure the Balance Sheet query correctly
     * calculates Net Book Value (Fixed Assets minus Accumulated
     * Depreciation)" — $signedBalance (from accountBalanceAsOf() above)
     * is always positive when an account carries a balance on its own
     * normal_balance side, which is correct for an ordinary account but
     * wrong for a contra account: Accumulated Depreciation is type
     * 'asset' with normal_balance 'credit' specifically so a real
     * depreciation credit still reads as a positive balance in its own
     * terms, but that same positive figure must SUBTRACT from Fixed
     * Assets' total, not add to it — summing 'balance' directly across a
     * type (as balanceSheet() used to) silently overstated total assets
     * by the full depreciation balance instead of netting it out. Flips
     * the sign for any account whose normal_balance doesn't match its
     * type's own usual direction, so summing this is always correct
     * regardless of how many ordinary/contra accounts share that type.
     */
    private function contraAdjustedBalance(Account $account, float $signedBalance): float
    {
        return $account->is_contra ? -$signedBalance : $signedBalance;
    }

    /**
     * Same as accountBalanceAsOf(), restricted to a cost-centre/location
     * dimension via the same $applyFilters closure trialBalanceGrouped()
     * builds — kept separate rather than adding filter params to the
     * plain version so every other caller's unfiltered figure is
     * provably untouched.
     */
    private function filteredAccountBalanceAsOf(Account $account, Carbon $asOf, \Closure $applyFilters): float
    {
        $debit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOf->toDateString()))->tap($applyFilters)->sum('debit');
        $credit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOf->toDateString()))->tap($applyFilters)->sum('credit');

        return $account->normal_balance === 'debit' ? $debit - $credit : $credit - $debit;
    }

    /**
     * Retained earnings as of a date: without formal period-close
     * entries, net income to date (revenue minus expenses, since
     * inception) is the equity the books imply but never explicitly
     * post — without it, Assets would never actually equal Liabilities
     * + Equity on the Balance Sheet, or the Statement of Changes in
     * Equity's own opening balance would be short by exactly this.
     */
    private function netIncomeToDate(Company $company, Carbon $asOf): float
    {
        return (float) Account::where('company_id', $company->id)
            ->whereIn('type', ['revenue', 'expense'])
            ->get()
            ->sum(fn (Account $account) => $account->type === 'revenue'
                ? $this->accountBalanceAsOf($account, $asOf)
                : -$this->accountBalanceAsOf($account, $asOf));
    }

    public function balanceSheet(Company $company, Carbon $asOf): array
    {
        $balances = Account::where('company_id', $company->id)
            ->where('is_active', true)
            ->whereIn('type', ['asset', 'liability', 'equity'])
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($asOf) {
                $balance = $this->accountBalanceAsOf($account, $asOf);

                return ['account' => $account, 'balance' => $balance, 'contribution' => $this->contraAdjustedBalance($account, $balance)];
            })
            ->filter(fn ($row) => abs($row['balance']) > 0.005)
            ->groupBy(fn ($row) => $row['account']->type);

        $netIncomeToDate = $this->netIncomeToDate($company, $asOf);

        $equity = $balances->get('equity', collect());
        if (abs($netIncomeToDate) > 0.005) {
            // Hamly-parity: the Balance Sheet's "Profit & loss account"
            // group splits cumulative net income into what was earned
            // before the fiscal year now in progress (Retained earnings)
            // and what this fiscal year has earned so far (Current year
            // earnings) — same fiscal_year_start boundary
            // previewClosePeriod() already uses for its own year-close
            // preview, just read here instead of committed.
            $fiscalYearStart = $company->fiscalYearStartFor($asOf);
            $priorYearsEarnings = $this->netIncomeToDate($company, $fiscalYearStart->copy()->subDay());
            $currentYearEarnings = $netIncomeToDate - $priorYearsEarnings;

            $equity = $equity
                ->push(['account' => null, 'key' => 'RETAINED_EARNINGS', 'category' => __('Profit & loss account'), 'label' => __('Retained earnings (prior years)'), 'balance' => $priorYearsEarnings, 'contribution' => $priorYearsEarnings])
                ->push(['account' => null, 'key' => 'CURRENT_YEAR_EARNINGS', 'category' => __('Profit & loss account'), 'label' => __('Current year earnings'), 'balance' => $currentYearEarnings, 'contribution' => $currentYearEarnings]);
        }

        $assets = $balances->get('asset', collect());
        $liabilities = $balances->get('liability', collect());
        // Summed from 'contribution', not the raw 'balance' — a contra
        // account (Accumulated Depreciation: type 'asset' but
        // normal_balance 'credit'; Owner's Drawings: type 'equity' but
        // normal_balance 'debit') carries its balance on the opposite
        // side from its type's usual direction, so it must subtract from
        // that type's total rather than add to it. 'balance' itself
        // stays the account's own raw, normal-balance-signed figure —
        // every existing caller keying Dr/Cr display off of it (this
        // report's own Balance Sheet rows included, via
        // Account::drCrSuffix()) is unaffected.
        $totalAssets = $assets->sum('contribution');
        $totalLiabilities = $liabilities->sum('contribution');
        $totalEquity = $equity->sum('contribution');

        return [
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'totalAssets' => $totalAssets,
            'totalLiabilities' => $totalLiabilities,
            'totalEquity' => $totalEquity,
            'balanced' => abs($totalAssets - ($totalLiabilities + $totalEquity)) < 0.01,
        ];
    }

    /**
     * The fourth standard financial statement a full year-end audit
     * expects alongside the Balance Sheet, Income Statement and Cash
     * Flow — "add more detailed reports... keep in mind final year
     * Audit". Per real equity account (Owner's Capital, Drawings, …):
     * opening balance (as of the day before $from) + this period's own
     * movement (contributions/drawings actually posted to it) =
     * closing balance. Net income for the period is added as its own
     * line, same as balanceSheet()'s synthesized "Current period
     * earnings" row — this ledger never auto-posts profit into a real
     * equity account (see balanceSheet()'s own note on why), so without
     * it the statement's closing total would silently be short.
     *
     * @return array{rows: Collection, openingRetainedEarnings: float, netIncomeForPeriod: float, totalOpening: float, totalMovement: float, totalClosing: float}
     */
    public function statementOfChangesInEquity(Company $company, Carbon $from, Carbon $to): array
    {
        $openingAsOf = $from->copy()->subDay();

        $rows = Account::where('company_id', $company->id)
            ->where('is_active', true)
            ->where('type', 'equity')
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($openingAsOf, $to) {
                // A contra-equity account (Owner's Drawings: type
                // 'equity', normal_balance 'debit') reduces total equity
                // rather than adding to it — opening/closing (and the
                // movement derived from them) are shown signed negative
                // directly here, not abs()'d with a separate Dr/Cr
                // suffix like the Balance Sheet's own 'balance' field,
                // since this report has never used that convention; see
                // Account::is_contra / FinancialReportService::
                // contraAdjustedBalance().
                $opening = $this->contraAdjustedBalance($account, $this->accountBalanceAsOf($account, $openingAsOf));
                $closing = $this->contraAdjustedBalance($account, $this->accountBalanceAsOf($account, $to));

                return ['account' => $account, 'opening' => $opening, 'movement' => round($closing - $opening, 2), 'closing' => $closing];
            })
            ->filter(fn ($row) => abs($row['opening']) > 0.005 || abs($row['movement']) > 0.005 || abs($row['closing']) > 0.005)
            ->values();

        $openingRetainedEarnings = $this->netIncomeToDate($company, $openingAsOf);
        $netIncomeForPeriod = $this->incomeStatement($company, $from, $to)['netProfit'];

        $totalOpening = round((float) $rows->sum('opening') + $openingRetainedEarnings, 2);
        $totalMovement = round((float) $rows->sum('movement'), 2);
        $totalClosing = round($totalOpening + $totalMovement + $netIncomeForPeriod, 2);

        return [
            'rows' => $rows,
            'openingRetainedEarnings' => $openingRetainedEarnings,
            'netIncomeForPeriod' => $netIncomeForPeriod,
            'totalOpening' => $totalOpening,
            'totalMovement' => $totalMovement,
            'totalClosing' => $totalClosing,
        ];
    }

    public function incomeStatement(Company $company, Carbon $from, Carbon $to): array
    {
        $lines = function (string $type) use ($company, $from, $to) {
            // Revenue's and expense's own natural convention — credit-
            // positive for revenue, debit-positive for expense. A contra
            // account (Sales Discounts/Returns: type=revenue but
            // normal_balance=debit; Internal Cost Recovery: type=expense
            // but normal_balance=credit) has a normal_balance that
            // disagrees with this, and must SUBTRACT from the type's
            // total rather than add to it for netSales/totalExpenses to
            // actually net correctly — 'typeSigned' is that figure.
            // 'amount' stays signed relative to each account's OWN
            // normal_balance (positive = normal side) exactly as
            // accountBalanceAsOf() signs a balance sheet row, so
            // Account::drCrSuffix() and a plain abs()+suffix display
            // still read correctly even for a contra account.
            $typeIsCredit = $type === 'revenue';

            return Account::where('company_id', $company->id)
                ->where('is_active', true)
                ->where('type', $type)
                ->orderBy('code')
                ->get()
                ->map(function (Account $account) use ($from, $to, $typeIsCredit) {
                    $debit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))->sum('debit');
                    $credit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))->sum('credit');
                    $amount = $account->normal_balance === 'credit' ? $credit - $debit : $debit - $credit;
                    $typeSigned = $typeIsCredit ? $credit - $debit : $debit - $credit;

                    return ['account' => $account, 'amount' => $amount, 'typeSigned' => $typeSigned];
                })
                ->filter(fn ($row) => abs($row['amount']) > 0.005);
        };

        $revenueLines = $lines('revenue');
        $expenseLines = $lines('expense');

        $netSales = (float) $revenueLines->sum('typeSigned');
        $cogsRow = $expenseLines->first(fn ($r) => $r['account']->code === '5000');
        $cogs = (float) ($cogsRow['typeSigned'] ?? 0);
        $operatingExpenses = (float) $expenseLines->reject(fn ($r) => $r['account']->code === '5000')->sum('typeSigned');
        $grossProfit = $netSales - $cogs;
        $operatingProfit = $grossProfit - $operatingExpenses;

        return [
            'revenueLines' => $revenueLines,
            'expenseLines' => $expenseLines,
            'netSales' => $netSales,
            'grossProfit' => $grossProfit,
            'operatingProfit' => $operatingProfit,
            'netProfit' => $operatingProfit,
            'priorPeriodAdjustments' => $this->priorPeriodAdjustments($company, $from, $to),
        ];
    }

    /**
     * Hamly-parity: the classic Trading and Profit & Loss Account
     * staging — Direct Income (core sales, the "Revenue" category)
     * against Direct Expenses (Cost of Goods Sold) gives Gross profit;
     * Other Income is then added and Indirect Expenses (Operating
     * Expenses, and anything else expense-typed) subtracted to give Net
     * profit. This is a genuine change from incomeStatement()'s own
     * grossProfit/operatingProfit, which lump Other Income into net
     * sales — here it's deliberately held out and only added back in at
     * the net-profit stage, matching the reference ledger-style report
     * exactly. Reuses incomeStatement()'s own revenue/expense lines so
     * the two never drift apart; just re-buckets them by each account's
     * own `category` (seeded by Account::categoryForCode()) instead of
     * a flat revenue/expense split.
     *
     * Both the "detailed" (full ledger line) and "two-sided" (group
     * totals only) presentations of the Income Statement are built from
     * this one grouped shape.
     *
     * @return array{directIncome: Collection, otherIncome: Collection, directExpenses: Collection, indirectExpenses: Collection, totalDirectIncome: float, totalOtherIncome: float, totalDirectExpenses: float, totalIndirectExpenses: float, grossProfit: float, grossTotal: float, netProfit: float, netTotal: float, priorPeriodAdjustments: Collection}
     */
    public function incomeStatementGrouped(Company $company, Carbon $from, Carbon $to): array
    {
        $statement = $this->incomeStatement($company, $from, $to);
        $revenueLines = $statement['revenueLines'];
        $expenseLines = $statement['expenseLines'];

        $isOtherIncome = fn ($r) => $r['account']->category === 'Other Income';
        $isDirectExpense = fn ($r) => $r['account']->category === 'Cost of Goods Sold';

        $directIncomeLines = $revenueLines->reject($isOtherIncome)->values();
        $otherIncomeLines = $revenueLines->filter($isOtherIncome)->values();
        $directExpenseLines = $expenseLines->filter($isDirectExpense)->values();
        $indirectExpenseLines = $expenseLines->reject($isDirectExpense)->values();

        $groupByCategory = fn (Collection $rows, string $relabel) => $rows
            ->groupBy(fn ($r) => match ($r['account']->category) {
                'Revenue' => __('Income'),
                'Cost of Goods Sold' => __('Cost of sales'),
                'Operating Expenses' => __('Expenses'),
                default => $r['account']->category ?? $relabel,
            })
            ->map(fn (Collection $categoryRows) => ['rows' => $categoryRows->values(), 'total' => (float) $categoryRows->sum('typeSigned')]);

        $totalDirectIncome = (float) $directIncomeLines->sum('typeSigned');
        $totalOtherIncome = (float) $otherIncomeLines->sum('typeSigned');
        $totalDirectExpenses = (float) $directExpenseLines->sum('typeSigned');
        $totalIndirectExpenses = (float) $indirectExpenseLines->sum('typeSigned');

        $grossProfit = $totalDirectIncome - $totalDirectExpenses;
        // The Trading Account's balancing total: whichever side is
        // larger before the Gross profit/loss balancing line is added —
        // the other side then reaches the same figure once its own
        // Gross profit/loss line is added in.
        $grossTotal = max($totalDirectIncome, $totalDirectExpenses);

        // The P&L Account carries Gross profit forward onto the credit
        // (income) side, alongside Other Income — unless the Trading
        // Account actually made a loss, in which case that Gross loss is
        // itself a cost, carried onto the debit (expense) side instead,
        // alongside Indirect Expenses. Net profit/loss then balances
        // whichever two sides that produces, same shape as Gross
        // profit/loss above.
        $creditSideTotal = $totalOtherIncome + max($grossProfit, 0.0);
        $debitSideTotal = $totalIndirectExpenses + max(-$grossProfit, 0.0);
        $netProfit = $grossProfit + $totalOtherIncome - $totalIndirectExpenses;
        $netTotal = max($creditSideTotal, $debitSideTotal);

        return [
            'directIncome' => $groupByCategory($directIncomeLines, __('Income')),
            'otherIncome' => $groupByCategory($otherIncomeLines, __('Other income')),
            'directExpenses' => $groupByCategory($directExpenseLines, __('Cost of sales')),
            'indirectExpenses' => $groupByCategory($indirectExpenseLines, __('Expenses')),
            'totalDirectIncome' => $totalDirectIncome,
            'totalOtherIncome' => $totalOtherIncome,
            'totalDirectExpenses' => $totalDirectExpenses,
            'totalIndirectExpenses' => $totalIndirectExpenses,
            'grossProfit' => $grossProfit,
            'grossTotal' => $grossTotal,
            'netProfit' => $netProfit,
            'netTotal' => $netTotal,
            'priorPeriodAdjustments' => $statement['priorPeriodAdjustments'],
        ];
    }

    /**
     * "add more reports... Profit & Loss by month" — one column per
     * calendar month of the period, to spot trends and seasonality the
     * single-total Income Statement can't show. Pulls each account's
     * lines once (not once per month) and buckets them in PHP, so this
     * stays two queries per account type regardless of how many months
     * the period spans.
     *
     * @return array{months: Collection<int, Carbon>, revenueLines: Collection, expenseLines: Collection, monthlyIncome: Collection, monthlyExpenses: Collection, monthlyNetProfit: Collection, totalIncome: float, totalExpenses: float, netProfit: float}
     */
    public function incomeStatementByMonth(Company $company, Carbon $from, Carbon $to): array
    {
        $months = collect();
        for ($cursor = $from->copy()->startOfMonth(); $cursor->lte($to); $cursor->addMonth()) {
            $months->push($cursor->copy());
        }

        $revenueLines = $this->monthlyAmountsByType($company, 'revenue', $from, $to, $months);
        $expenseLines = $this->monthlyAmountsByType($company, 'expense', $from, $to, $months);

        $monthlyIncome = $months->mapWithKeys(fn (Carbon $m) => [$m->format('Y-m') => (float) $revenueLines->sum(fn ($r) => $r['monthly'][$m->format('Y-m')])]);
        $monthlyExpenses = $months->mapWithKeys(fn (Carbon $m) => [$m->format('Y-m') => (float) $expenseLines->sum(fn ($r) => $r['monthly'][$m->format('Y-m')])]);
        $monthlyNetProfit = $months->mapWithKeys(fn (Carbon $m) => [$m->format('Y-m') => $monthlyIncome[$m->format('Y-m')] - $monthlyExpenses[$m->format('Y-m')]]);

        return [
            'months' => $months,
            'revenueLines' => $revenueLines,
            'expenseLines' => $expenseLines,
            'monthlyIncome' => $monthlyIncome,
            'monthlyExpenses' => $monthlyExpenses,
            'monthlyNetProfit' => $monthlyNetProfit,
            'totalIncome' => (float) $monthlyIncome->sum(),
            'totalExpenses' => (float) $monthlyExpenses->sum(),
            'netProfit' => (float) $monthlyNetProfit->sum(),
        ];
    }

    /**
     * @return Collection<int, array{account: Account, monthly: Collection<string, float>, total: float}>
     */
    private function monthlyAmountsByType(Company $company, string $type, Carbon $from, Carbon $to, Collection $months): Collection
    {
        $accounts = Account::where('company_id', $company->id)->where('is_active', true)->where('type', $type)->orderBy('code')->get();

        $lines = JournalEntryLine::whereIn('account_id', $accounts->pluck('id'))
            ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))
            ->with('journalEntry:id,entry_date')
            ->get(['id', 'account_id', 'journal_entry_id', 'debit', 'credit']);

        return $accounts->map(function (Account $account) use ($lines, $months) {
            $accountLines = $lines->where('account_id', $account->id);
            $monthly = $months->mapWithKeys(function (Carbon $month) use ($accountLines, $account) {
                $monthLines = $accountLines->filter(fn ($l) => $l->journalEntry->entry_date->isSameMonth($month) && $l->journalEntry->entry_date->isSameYear($month));
                $amount = $account->normal_balance === 'credit'
                    ? (float) $monthLines->sum('credit') - (float) $monthLines->sum('debit')
                    : (float) $monthLines->sum('debit') - (float) $monthLines->sum('credit');

                return [$month->format('Y-m') => $amount];
            });

            return ['account' => $account, 'monthly' => $monthly, 'total' => (float) $monthly->sum()];
        })->filter(fn ($row) => abs($row['total']) > 0.005)->values();
    }

    /**
     * "how this showing profit this month... these vouchers assigned to
     * project manager... this payment will not be considered as used
     * expenses where goes" — the real cause: voiding a Bill/Invoice/
     * Payment Voucher/Receipt Voucher posts a reversing entry dated the
     * moment it's voided (see LedgerPostingService::reverse()), not
     * back-dated to the original document's own date — correct practice
     * (a closed period's figures are never silently rewritten), but it
     * means a prior month's expense/revenue can flip in THIS month's
     * Income Statement with nothing else around it to explain the swing,
     * exactly the "0 paid / 0 expenses / 0 purchases but SAR X profit"
     * pattern reported. This finds every such reversal landing in
     * [$from, $to] whose own original entry was dated outside it, so the
     * report can show it as a labelled adjustment instead of a mystery.
     *
     * Each row's 'amount' is only the reversal's net effect on THIS
     * statement's own revenue/expense accounts (a reversal's other leg —
     * Accounts Payable, Bank, etc. — is a balance-sheet matter and
     * already excluded), signed so a positive amount means the reversal
     * INCREASED this period's reported net profit (undoing a prior
     * period's expense) and a negative amount means it DECREASED it
     * (undoing a prior period's revenue) — this is a breakdown of what
     * the totals above already include, not an addition to them.
     *
     * @return Collection<int, array{entry: JournalEntry, original: JournalEntry, label: string, originalDate: Carbon, amount: float}>
     */
    public function priorPeriodAdjustments(Company $company, Carbon $from, Carbon $to): Collection
    {
        return JournalEntry::where('company_id', $company->id)
            ->whereBetween('entry_date', [$from, $to])
            ->where('source_type', 'like', '%_reversal')
            ->with('lines.account')
            ->get()
            ->map(function (JournalEntry $entry) use ($company) {
                $originalType = Str::beforeLast($entry->source_type, '_reversal');
                $original = JournalEntry::where('company_id', $company->id)
                    ->where('source_type', $originalType)
                    ->where('source_id', $entry->source_id)
                    ->first();

                return ['entry' => $entry, 'original' => $original];
            })
            ->filter(fn ($row) => $row['original'] && ! $row['original']->entry_date->between($from, $to))
            ->map(function ($row) {
                $pnlDelta = $row['entry']->lines
                    ->filter(fn ($line) => in_array($line->account->type, ['revenue', 'expense'], true))
                    ->sum(function ($line) {
                        $netCredit = $line->account->normal_balance === 'credit' ? $line->credit - $line->debit : $line->debit - $line->credit;

                        return $line->account->type === 'revenue' ? $netCredit : -$netCredit;
                    });

                return [
                    'entry' => $row['entry'],
                    'original' => $row['original'],
                    'label' => $row['entry']->description,
                    'originalDate' => $row['original']->entry_date,
                    'amount' => (float) $pnlDelta,
                ];
            })
            ->values();
    }

    /**
     * A real classified Statement of Cash Flows, indirect method — not the
     * cash/bank ledger roll-forward this used to be (that told you WHAT
     * moved through the cash accounts, not WHY, and couldn't answer "is
     * this company burning cash on operations or just spent it on
     * equipment"). Three sections, standard shape:
     *
     *  - Operating: net income, plus non-cash add-backs (depreciation),
     *    plus the swing in working-capital accounts (a receivable going up
     *    ties up cash even though it's booked as revenue; a payable going
     *    up delays a cash outflow that's already booked as an expense).
     *  - Investing: real fixed-asset acquisitions/disposals, read directly
     *    from the FixedAsset register (acquisition_cost / disposal_proceeds)
     *    rather than inferred from the Fixed Assets account's GL delta —
     *    the register already knows exactly what was bought or sold and
     *    for how much, so there's no need to guess from a debit/credit mix
     *    that also contains depreciation's own postings.
     *  - Financing: the net change in equity-type accounts. Net income is
     *    never auto-posted into equity in this ledger (see
     *    balanceSheet()'s own note on why) — so any equity movement here
     *    is a real capital transaction (an owner contribution or a
     *    drawing), not double-counted profit.
     *
     * 'reconciled' cross-checks the three sections' net change against the
     * cash & bank accounts' actual balance change over the period, the
     * same spirit as balanceSheet()'s own 'balanced' flag — informational,
     * not a hard requirement, since this reads acquisitions/disposals as
     * fully cash-funded and can't see a transaction a company financed on
     * credit without a dedicated loan account to track it against.
     */
    public function cashFlow(Company $company, Carbon $from, Carbon $to): array
    {
        // "why it's showing only one account" — every real bank/cash
        // account gets its own dedicated ledger line under the generic
        // 1000/1100 parents (BankAccount::glAccount()), and nothing ever
        // posts to those two parent codes directly — hardcoding just
        // ['1000', '1100'] here counted a balance that's always close to
        // zero as "all of cash" and missed every actual cash/bank
        // account entirely. Every one of them (and the two parents
        // themselves, in case something genuinely did post there) shares
        // the same category, which is what every other report that
        // groups by this already keys on (trialBalanceGrouped(), and the
        // Balance Sheet's own cash-accounts filter).
        $cashAccounts = Account::where('company_id', $company->id)->where('category', 'Cash and cash equivalents')->get();
        $cashAccountIds = $cashAccounts->pluck('id');

        // Same reasoning, for Fixed Assets: the system default (1500) and
        // Accumulated Depreciation (1550) share this category, but a
        // company can also capitalize against a custom asset-type
        // account of its own (see FixedAssetController's scoped GL
        // dropdown) — included here by checking which accounts fixed
        // assets are actually posted against, not just the category.
        $fixedAssetAccountIds = Account::where('company_id', $company->id)
            ->where(fn ($q) => $q->where('category', 'Fixed Assets')
                ->orWhereIn('id', FixedAsset::where('company_id', $company->id)->whereNotNull('account_id')->pluck('account_id')->unique()))
            ->pluck('id');

        $balanceAt = function (Account $account, Carbon $asOf) {
            // whereDate(), not a raw Carbon comparison — see
            // fixedAssetSchedule()'s note on why a lone `<=` against this
            // mixed date/datetime column is unreliable.
            $debit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOf->toDateString()))->sum('debit');
            $credit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOf->toDateString()))->sum('credit');

            return $account->normal_balance === 'debit' ? $debit - $credit : $credit - $debit;
        };

        $income = $this->incomeStatement($company, $from, $to);
        $netIncome = (float) $income['netProfit'];

        // Depreciation Expense defaults to code 5150 (see
        // Account::seedSystemAccounts()), but what actually gets debited
        // every month is whatever DEPRECIATION_EXPENSE_DEFAULT is mapped
        // to (AssetDepreciationService::postForCompany()) — a company
        // that repointed that mapping to its own account had every
        // month's real depreciation missed here entirely.
        $depreciationAccount = AccountMapping::resolve($company->id, 'DEPRECIATION_EXPENSE_DEFAULT')
            ?? Account::where('company_id', $company->id)->where('code', '5150')->first();

        $depreciation = $depreciationAccount
            ? (float) $depreciationAccount->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))->sum('debit')
                - (float) $depreciationAccount->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))->sum('credit')
            : 0.0;

        $workingCapitalLines = Account::where('company_id', $company->id)
            ->where('is_active', true)
            ->whereIn('type', ['asset', 'liability'])
            ->whereNotIn('id', $cashAccountIds->merge($fixedAssetAccountIds))
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($balanceAt, $from, $to) {
                $change = $balanceAt($account, $to) - $balanceAt($account, $from->copy()->subDay());

                // A receivable/inventory increase ties up cash (outflow); a
                // payable/accrual increase delays a cash outflow (inflow).
                $cashEffect = $account->type === 'asset' ? -$change : $change;

                return ['account' => $account, 'change' => $change, 'cashEffect' => $cashEffect];
            })
            ->filter(fn ($row) => abs($row['cashEffect']) > 0.005)
            ->values();

        $workingCapitalTotal = (float) $workingCapitalLines->sum('cashEffect');
        $operatingTotal = $netIncome + $depreciation + $workingCapitalTotal;

        $acquisitions = (float) FixedAsset::where('company_id', $company->id)->whereBetween('acquisition_date', [$from, $to])->sum('acquisition_cost');
        $disposalProceeds = (float) FixedAsset::where('company_id', $company->id)->whereBetween('disposed_at', [$from, $to])->sum('disposal_proceeds');
        $investingTotal = $disposalProceeds - $acquisitions;

        $equityLines = Account::where('company_id', $company->id)
            ->where('is_active', true)
            ->where('type', 'equity')
            ->orderBy('code')
            ->get()
            ->map(fn (Account $account) => ['account' => $account, 'change' => $balanceAt($account, $to) - $balanceAt($account, $from->copy()->subDay())])
            ->filter(fn ($row) => abs($row['change']) > 0.005)
            ->values();

        $financingTotal = (float) $equityLines->sum('change');
        $netChange = $operatingTotal + $investingTotal + $financingTotal;

        $openingCash = (float) $cashAccounts->sum(fn (Account $a) => $balanceAt($a, $from->copy()->subDay()));
        $actualClosingCash = (float) $cashAccounts->sum(fn (Account $a) => $balanceAt($a, $to));

        return [
            'netIncome' => $netIncome,
            'depreciation' => $depreciation,
            'workingCapitalLines' => $workingCapitalLines,
            'workingCapitalTotal' => $workingCapitalTotal,
            'operatingTotal' => $operatingTotal,
            'acquisitions' => $acquisitions,
            'disposalProceeds' => $disposalProceeds,
            'investingTotal' => $investingTotal,
            'equityLines' => $equityLines,
            'financingTotal' => $financingTotal,
            'netChange' => $netChange,
            'openingCash' => $openingCash,
            'closingCash' => $openingCash + $netChange,
            'actualClosingCash' => $actualClosingCash,
            'reconciled' => abs(($openingCash + $netChange) - $actualClosingCash) < 0.01,
        ];
    }

    /**
     * What the books currently show for output/input VAT over a date
     * range, computed fresh from live Invoice/Bill/Expense/prepayment
     * data — the same live-recompute formula
     * CompanyAuditService::vatReconciliationSection() already needs to
     * diff against a filed VatReturnPeriod's stored figures, extracted
     * here as its own public method so a second caller (the AI chat
     * assistant's get_vat_liability tool) can call one real
     * implementation instead of a third copy of the same formula.
     *
     * @return array{output_tax: float, input_tax: float}
     */
    public function liveVatPosition(Company $company, Carbon $from, Carbon $to): array
    {
        $salesRows = Invoice::where('company_id', $company->id)
            ->whereBetween('issue_date', [$from, $to])
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->get();

        $prepaymentVatDue = (float) PrepaymentInvoice::where('company_id', $company->id)
            ->whereBetween('issue_date', [$from, $to])
            ->where('status', 'issued')
            ->sum('vat_amount');
        $advanceCreditVatAlreadyReported = (float) AdvanceCreditApplication::whereIn('invoice_id', $salesRows->pluck('id'))->sum('vat_amount');
        $prepaymentVatApplied = (float) PrepaymentInvoice::whereHas('appliedToInvoice', fn ($q) => $q->whereIn('id', $salesRows->pluck('id')))->sum('vat_amount')
            + (float) PrepaymentInvoiceApplication::whereIn('invoice_id', $salesRows->pluck('id'))->sum('vat_amount');

        $outputTax = round((float) $salesRows->sum('vat_total') + $prepaymentVatDue - $advanceCreditVatAlreadyReported - $prepaymentVatApplied, 2);
        $inputTax = round(
            (float) Bill::where('company_id', $company->id)->whereBetween('bill_date', [$from, $to])->whereNotIn('status', ['draft', 'void'])->sum('vat_total')
            + (float) Expense::where('company_id', $company->id)->whereBetween('expense_date', [$from, $to])->where('status', '!=', 'rejected')->sum('vat_amount'),
            2
        );

        return ['output_tax' => $outputTax, 'input_tax' => $inputTax];
    }

    /**
     * "add more reports... bank reconciliation" — one row per bank
     * statement reconciled within the period, across every bank/cash
     * account, so an owner or auditor can see at a glance which
     * accounts are actually reconciled (and whether the book balance
     * their own ledger shows as of that statement date agrees with
     * what the bank said) without opening each account's reconciliation
     * workflow one at a time.
     *
     * @return Collection<int, array{reconciliation: BankReconciliation, bankAccount: BankAccount, statementBalance: float, bookBalance: float, difference: float, outstandingCount: int}>
     */
    public function bankReconciliationSummary(Company $company, Carbon $from, Carbon $to): Collection
    {
        return BankReconciliation::where('company_id', $company->id)
            ->whereBetween('statement_date', [$from, $to])
            ->with('bankAccount.account', 'lines')
            ->orderBy('statement_date')
            ->get()
            ->map(function (BankReconciliation $reconciliation) {
                $bankAccount = $reconciliation->bankAccount;
                $glAccount = $bankAccount?->account;
                $statementBalance = (float) $reconciliation->statement_ending_balance;
                $bookBalance = $glAccount ? $this->accountBalanceAsOf($glAccount, $reconciliation->statement_date) : 0.0;

                return [
                    'reconciliation' => $reconciliation,
                    'bankAccount' => $bankAccount,
                    'statementBalance' => $statementBalance,
                    'bookBalance' => $bookBalance,
                    'difference' => round($statementBalance - $bookBalance, 2),
                    'outstandingCount' => $reconciliation->lines->whereNull('matched_type')->count(),
                ];
            });
    }

    /**
     * "add more reports... uncleared bank items" — deposits not yet on
     * the bank statement and payments/cheques not yet presented, as at
     * a date: every issued receipt/payment voucher, bank transfer leg
     * and directly-paid expense through this account that isn't matched
     * to a statement line in any reconciliation yet. Mirrors
     * BankReconciliationController::unmatchedBookTransactions() — kept
     * as a separate read here (not shared) so this standalone report
     * has no dependency on the reconciliation workflow's own controller,
     * same as every other report in this service.
     *
     * @return Collection<int, array{type: string, id: int, date: Carbon, amount: float, label: string}>
     */
    public function unclearedBankItems(BankAccount $bankAccount, Carbon $asOf): Collection
    {
        $accountId = $bankAccount->id;
        $alreadyMatched = fn (string $type) => BankStatementLine::where('matched_type', $type)->pluck('matched_id')->all();

        $receipts = ReceiptVoucher::where('bank_account_id', $accountId)
            ->where('status', 'issued')
            ->whereDate('date', '<=', $asOf->toDateString())
            ->whereNotIn('id', $alreadyMatched('receipt_voucher'))
            ->get()
            ->map(fn ($v) => ['type' => 'receipt_voucher', 'id' => $v->id, 'date' => $v->date, 'amount' => (float) $v->amount, 'label' => __('Receipt :number — :party', ['number' => $v->voucher_number, 'party' => $v->payer_name])]);

        $payments = PaymentVoucher::with('lines')
            ->where('bank_account_id', $accountId)
            ->where('status', 'issued')
            ->whereDate('date', '<=', $asOf->toDateString())
            ->whereNotIn('id', $alreadyMatched('payment_voucher'))
            ->get()
            // totalAmount(), not amount: a voucher with extra lines (bank
            // charges, VAT on them, ...) shows on the real bank statement
            // as one combined figure — this is what has to match it.
            ->map(fn ($v) => ['type' => 'payment_voucher', 'id' => $v->id, 'date' => $v->date, 'amount' => -$v->totalAmount(), 'label' => __('Payment :number — :party', ['number' => $v->voucher_number, 'party' => $v->payee_name])]);

        $transfersOut = BankTransfer::where('from_bank_account_id', $accountId)
            ->where('status', 'issued')
            ->whereDate('date', '<=', $asOf->toDateString())
            ->whereNotIn('id', $alreadyMatched('bank_transfer'))
            ->get()
            ->map(fn ($t) => ['type' => 'bank_transfer', 'id' => $t->id, 'date' => $t->date, 'amount' => -(float) $t->amount, 'label' => __('Transfer to :account', ['account' => $t->toAccount->name])]);

        $transfersIn = BankTransfer::where('to_bank_account_id', $accountId)
            ->where('status', 'issued')
            ->whereDate('date', '<=', $asOf->toDateString())
            ->whereNotIn('id', $alreadyMatched('bank_transfer'))
            ->get()
            ->map(fn ($t) => ['type' => 'bank_transfer', 'id' => $t->id, 'date' => $t->date, 'amount' => (float) $t->amount, 'label' => __('Transfer from :account', ['account' => $t->fromAccount->name])]);

        $expenses = Expense::where('bank_account_id', $accountId)
            ->where('status', 'approved')
            ->whereDate('expense_date', '<=', $asOf->toDateString())
            ->whereNotIn('id', $alreadyMatched('expense'))
            ->get()
            ->map(fn (Expense $e) => ['type' => 'expense', 'id' => $e->id, 'date' => $e->expense_date, 'amount' => -(float) ($e->gross_amount ?? ($e->amount + $e->vat_amount)), 'label' => __('Expense — :vendor', ['vendor' => $e->vendor_name ?: $e->description])]);

        return $receipts->concat($payments)->concat($transfersOut)->concat($transfersIn)->concat($expenses)->sortBy('date')->values();
    }

    /**
     * "add more reports... journal export (all postings)" — every
     * posting line in the period in one flat list for auditors/external
     * accountants: date, reference, source, account code, debit,
     * credit, cost centre, contact, location and user. Contact/location
     * are only ever as good as the source document carries them — this
     * ledger has no company-wide "location"/"contact" column on
     * JournalEntry itself, so they're a best-effort lookup through the
     * invoice/bill that posted the entry (the two source types with a
     * branch and a party) and come back blank for every other source
     * type (manual, payment_voucher, expense, ...) rather than guessed.
     *
     * @return Collection<int, array{date: Carbon, reference: string, source: ?string, code: string, account: string, description: ?string, debit: float, credit: float, costCentre: ?string, contact: ?string, location: ?string, user: ?string}>
     */
    /**
     * $costCenterId/$locationId default to "no filter" — see
     * generalLedger()'s own note on why a location filter has to go
     * through the invoice/bill that generated the entry rather than a
     * column on the line itself.
     */
    public function journalExport(Company $company, Carbon $from, Carbon $to, ?int $costCenterId = null, ?int $locationId = null): Collection
    {
        $query = JournalEntryLine::whereHas('journalEntry', fn ($q) => $q->where('company_id', $company->id)->whereBetween('entry_date', [$from, $to]))
            ->with(['account', 'costCenter', 'journalEntry.creator']);

        if ($costCenterId) {
            $query->where('cost_center_id', $costCenterId);
        }

        if ($locationId) {
            $invoiceIdsForLocation = Invoice::where('company_id', $company->id)->where('branch_id', $locationId)->pluck('id');
            $billIdsForLocation = Bill::where('company_id', $company->id)->where('branch_id', $locationId)->pluck('id');
            $query->whereHas('journalEntry', fn ($jq) => $jq->where(
                fn ($q) => $q->where(fn ($q2) => $q2->where('source_type', 'invoice')->whereIn('source_id', $invoiceIdsForLocation))
                    ->orWhere(fn ($q2) => $q2->where('source_type', 'bill')->whereIn('source_id', $billIdsForLocation))
            ));
        }

        $lines = $query->get();

        $invoiceIds = $lines->filter(fn (JournalEntryLine $l) => $l->journalEntry->source_type === 'invoice')->pluck('journalEntry.source_id')->unique();
        $billIds = $lines->filter(fn (JournalEntryLine $l) => $l->journalEntry->source_type === 'bill')->pluck('journalEntry.source_id')->unique();

        $invoices = Invoice::whereIn('id', $invoiceIds)->with('client', 'branch')->get()->keyBy('id');
        $bills = Bill::whereIn('id', $billIds)->with('supplier', 'branch')->get()->keyBy('id');

        return $lines->map(function (JournalEntryLine $line) use ($invoices, $bills) {
            $entry = $line->journalEntry;
            $contact = null;
            $location = null;

            if ($entry->source_type === 'invoice' && $invoice = $invoices->get($entry->source_id)) {
                $contact = $invoice->client?->name;
                $location = $invoice->branch?->name;
            } elseif ($entry->source_type === 'bill' && $bill = $bills->get($entry->source_id)) {
                $contact = $bill->supplier?->name;
                $location = $bill->branch?->name;
            }

            return [
                'date' => $entry->entry_date,
                'reference' => $entry->entry_number,
                'source' => $entry->source_type,
                'code' => $line->account->code,
                'account' => $line->account->name,
                'description' => $entry->description,
                'debit' => (float) $line->debit,
                'credit' => (float) $line->credit,
                'costCentre' => $line->costCenter?->label(),
                'contact' => $contact,
                'location' => $location,
                'user' => $entry->creator?->name,
                // External accounts review finding (EX-16/EX-17): a
                // posting dated weeks or months before it was actually
                // entered — a back-dated correction — is invisible once
                // the export only shows the posting date. Surfacing when
                // the entry was really created lets an auditor spot that
                // gap themselves instead of discovering it by sequence
                // number later.
                'createdAt' => $entry->created_at,
            ];
        })->sortBy('date')->values();
    }

    /**
     * "add more reports... Profit & Loss by cost centre" — income and
     * expenses split by cost centre, with lines that carry no cost
     * centre shown separately as "Unassigned", matching Hamly's own
     * report. A line counts toward a cost centre two ways: tagged
     * directly on the journal line itself (journal_entry_lines.
     * cost_center_id — the fully general mechanism, for whenever a
     * posting path sets it), or for a revenue line posted from an
     * invoice, through that invoice's own CostCenterLink allocation
     * (split by its allocation_percent when more than one cost centre
     * is linked to the same invoice). Every other line — most expenses
     * today, since nothing yet threads a cost centre onto a bill or
     * expense posting — lands in Unassigned; that's an honest reflection
     * of how little of the ledger is actually cost-centre-tagged yet,
     * not a bug in this report.
     *
     * @return array{rows: Collection<int, array{costCentre: ?CostCenter, income: float, expenses: float, net: float}>, totalIncome: float, totalExpenses: float}
     */
    public function profitLossByCostCentre(Company $company, Carbon $from, Carbon $to): array
    {
        $costCenters = CostCenter::where('company_id', $company->id)->where('is_active', true)->orderBy('code')->get();

        $lines = JournalEntryLine::whereHas('account', fn ($q) => $q->where('company_id', $company->id)->whereIn('type', ['revenue', 'expense']))
            ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))
            ->with('account', 'journalEntry')
            ->get();

        $invoiceLinks = CostCenterLink::where('company_id', $company->id)->where('entity_type', 'invoice')->get()->groupBy('entity_id');

        $totals = $costCenters->mapWithKeys(fn (CostCenter $cc) => [$cc->id => ['income' => 0.0, 'expenses' => 0.0]])->all();
        $unassigned = ['income' => 0.0, 'expenses' => 0.0];

        foreach ($lines as $line) {
            $account = $line->account;
            $signed = $account->normal_balance === 'credit' ? ((float) $line->credit - (float) $line->debit) : ((float) $line->debit - (float) $line->credit);
            $bucket = $account->type === 'revenue' ? 'income' : 'expenses';

            if ($line->cost_center_id && isset($totals[$line->cost_center_id])) {
                $totals[$line->cost_center_id][$bucket] += $signed;

                continue;
            }

            if ($account->type === 'revenue' && $line->journalEntry->source_type === 'invoice' && $invoiceLinks->has($line->journalEntry->source_id)) {
                foreach ($invoiceLinks[$line->journalEntry->source_id] as $link) {
                    if (isset($totals[$link->cost_center_id])) {
                        $totals[$link->cost_center_id][$bucket] += $signed * ((float) $link->allocation_percent / 100);
                    }
                }

                continue;
            }

            $unassigned[$bucket] += $signed;
        }

        $rows = $costCenters->map(fn (CostCenter $cc) => [
            'costCentre' => $cc,
            'income' => round($totals[$cc->id]['income'], 2),
            'expenses' => round($totals[$cc->id]['expenses'], 2),
            'net' => round($totals[$cc->id]['income'] - $totals[$cc->id]['expenses'], 2),
        ])->filter(fn (array $r) => abs($r['income']) > 0.005 || abs($r['expenses']) > 0.005)->values();

        $rows->push([
            'costCentre' => null,
            'income' => round($unassigned['income'], 2),
            'expenses' => round($unassigned['expenses'], 2),
            'net' => round($unassigned['income'] - $unassigned['expenses'], 2),
        ]);

        return [
            'rows' => $rows,
            'totalIncome' => round((float) $rows->sum('income'), 2),
            'totalExpenses' => round((float) $rows->sum('expenses'), 2),
        ];
    }

    /**
     * "add more reports... Profit & Loss by location" — income and
     * expenses split by business location (branch), with lines that
     * carry no location shown separately as "Unassigned". Journal
     * entries themselves carry no branch column, so a line's location
     * is derived through its source document: Invoice and Bill both
     * have branch_id, looked up in two batched queries to avoid N+1.
     * Every other source type (manual, payment_voucher, receipt_voucher,
     * expense, etc.) has no location to derive and lands in Unassigned.
     *
     * @return array{rows: Collection<int, array{branch: ?Branch, income: float, expenses: float, net: float}>, totalIncome: float, totalExpenses: float}
     */
    public function profitLossByLocation(Company $company, Carbon $from, Carbon $to): array
    {
        $branches = Branch::where('company_id', $company->id)->orderBy('code')->get();

        $lines = JournalEntryLine::whereHas('account', fn ($q) => $q->where('company_id', $company->id)->whereIn('type', ['revenue', 'expense']))
            ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$from, $to]))
            ->with('account', 'journalEntry')
            ->get();

        $invoiceIds = $lines->filter(fn (JournalEntryLine $l) => $l->journalEntry->source_type === 'invoice')->pluck('journalEntry.source_id')->unique();
        $billIds = $lines->filter(fn (JournalEntryLine $l) => $l->journalEntry->source_type === 'bill')->pluck('journalEntry.source_id')->unique();

        $invoices = Invoice::whereIn('id', $invoiceIds)->get()->keyBy('id');
        $bills = Bill::whereIn('id', $billIds)->get()->keyBy('id');

        $totals = $branches->mapWithKeys(fn (Branch $b) => [$b->id => ['income' => 0.0, 'expenses' => 0.0]])->all();
        $unassigned = ['income' => 0.0, 'expenses' => 0.0];

        foreach ($lines as $line) {
            $account = $line->account;
            $entry = $line->journalEntry;
            $signed = $account->normal_balance === 'credit' ? ((float) $line->credit - (float) $line->debit) : ((float) $line->debit - (float) $line->credit);
            $bucket = $account->type === 'revenue' ? 'income' : 'expenses';

            $branchId = null;
            if ($entry->source_type === 'invoice' && $invoice = $invoices->get($entry->source_id)) {
                $branchId = $invoice->branch_id;
            } elseif ($entry->source_type === 'bill' && $bill = $bills->get($entry->source_id)) {
                $branchId = $bill->branch_id;
            }

            if ($branchId && isset($totals[$branchId])) {
                $totals[$branchId][$bucket] += $signed;

                continue;
            }

            $unassigned[$bucket] += $signed;
        }

        $rows = $branches->map(fn (Branch $b) => [
            'branch' => $b,
            'income' => round($totals[$b->id]['income'], 2),
            'expenses' => round($totals[$b->id]['expenses'], 2),
            'net' => round($totals[$b->id]['income'] - $totals[$b->id]['expenses'], 2),
        ])->filter(fn (array $r) => abs($r['income']) > 0.005 || abs($r['expenses']) > 0.005)->values();

        $rows->push([
            'branch' => null,
            'income' => round($unassigned['income'], 2),
            'expenses' => round($unassigned['expenses'], 2),
            'net' => round($unassigned['income'] - $unassigned['expenses'], 2),
        ]);

        return [
            'rows' => $rows,
            'totalIncome' => round((float) $rows->sum('income'), 2),
            'totalExpenses' => round((float) $rows->sum('expenses'), 2),
        ];
    }

    /**
     * "Create a report that groups Revenue and Expenses by Project ID.
     * It must calculate the Gross Profit per project by subtracting
     * COGS (Subbase, Asphalt) and Direct Costs from the Project
     * Revenue" — Project itself already has revenue()/costs()/margin()
     * for its own all-time overview page, but nothing listed every
     * project side by side for one period, and costs() lumps everything
     * into one figure. This keeps the three cost sources Project::costs()
     * already draws on, but period-scoped and split apart:
     *
     *   Gross Profit = Revenue − COGS (ProjectCost: labour/materials/
     *                  subcontracts/equipment/other cost-head entries —
     *                  a subbase or asphalt delivery is a 'materials'
     *                  ProjectCost) − Direct Costs (posted supplier
     *                  Bills tied to the project — a subcontractor's own
     *                  bill for site work)
     *   Net Profit   = Gross Profit − Operating Expenses (project-tagged
     *                  Expense records — overhead like a site office
     *                  cost, kept out of Gross Profit on purpose)
     *
     * A project with zero activity in the period is left out — otherwise
     * every project ever created would clutter a report scoped to one
     * month or quarter.
     *
     * @return array{rows: Collection<int, array{project: Project, revenue: float, cogs: float, directCosts: float, grossProfit: float, grossMarginPercent: ?float, operatingExpenses: float, netProfit: float}>, totalRevenue: float, totalCogs: float, totalDirectCosts: float, totalGrossProfit: float, totalOperatingExpenses: float, totalNetProfit: float}
     */
    public function projectProfitability(Company $company, Carbon $from, Carbon $to): array
    {
        $projects = Project::where('company_id', $company->id)->orderBy('code')->get();

        $revenueByProject = Invoice::where('company_id', $company->id)
            ->whereNotNull('project_id')
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->whereBetween('issue_date', [$from, $to])
            ->selectRaw('project_id, SUM(total) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id');

        $cogsByProject = ProjectCost::whereIn('project_id', $projects->pluck('id'))
            ->whereBetween('cost_date', [$from, $to])
            ->selectRaw('project_id, SUM(amount) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id');

        $directCostsByProject = Bill::where('company_id', $company->id)
            ->whereNotNull('project_id')
            ->whereNotIn('status', ['draft', 'void'])
            ->whereBetween('bill_date', [$from, $to])
            ->selectRaw('project_id, SUM(total) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id');

        $operatingExpensesByProject = Expense::where('company_id', $company->id)
            ->whereNotNull('project_id')
            ->where('status', 'approved')
            ->whereBetween('expense_date', [$from, $to])
            ->selectRaw('project_id, SUM(amount) as total')
            ->groupBy('project_id')
            ->pluck('total', 'project_id');

        $rows = $projects
            ->map(function (Project $project) use ($revenueByProject, $cogsByProject, $directCostsByProject, $operatingExpensesByProject) {
                $revenue = round((float) ($revenueByProject[$project->id] ?? 0), 2);
                $cogs = round((float) ($cogsByProject[$project->id] ?? 0), 2);
                $directCosts = round((float) ($directCostsByProject[$project->id] ?? 0), 2);
                $operatingExpenses = round((float) ($operatingExpensesByProject[$project->id] ?? 0), 2);
                $grossProfit = round($revenue - $cogs - $directCosts, 2);

                return [
                    'project' => $project,
                    'revenue' => $revenue,
                    'cogs' => $cogs,
                    'directCosts' => $directCosts,
                    'grossProfit' => $grossProfit,
                    'grossMarginPercent' => $revenue > 0.005 ? round($grossProfit / $revenue * 100, 1) : null,
                    'operatingExpenses' => $operatingExpenses,
                    'netProfit' => round($grossProfit - $operatingExpenses, 2),
                ];
            })
            ->filter(fn (array $row) => abs($row['revenue']) > 0.005 || abs($row['cogs']) > 0.005 || abs($row['directCosts']) > 0.005 || abs($row['operatingExpenses']) > 0.005)
            ->values();

        return [
            'rows' => $rows,
            'totalRevenue' => round((float) $rows->sum('revenue'), 2),
            'totalCogs' => round((float) $rows->sum('cogs'), 2),
            'totalDirectCosts' => round((float) $rows->sum('directCosts'), 2),
            'totalGrossProfit' => round((float) $rows->sum('grossProfit'), 2),
            'totalOperatingExpenses' => round((float) $rows->sum('operatingExpenses'), 2),
            'totalNetProfit' => round((float) $rows->sum('netProfit'), 2),
        ];
    }

    /**
     * "add more... Payment Mode Statement" — every POS/restaurant/
     * repair-shop sale payment in a period for one or all payment modes,
     * running total included, same idea as the Bank/Cash Account
     * Statement but for the tender dimension rather than the GL account
     * one — a voided sale's payments are excluded since its journal
     * entry was already reversed. $modeId narrows to a single mode;
     * null returns every active mode's payments together, sorted by date.
     *
     * @return Collection<int, array{date: \Illuminate\Support\Carbon, saleNumber: string, mode: string, amount: float, reference: ?string, runningTotal: float}>
     */
    public function paymentModeStatement(Company $company, Carbon $from, Carbon $to, ?int $modeId = null): Collection
    {
        $modes = PaymentMode::where('company_id', $company->id)
            ->when($modeId, fn ($q) => $q->where('id', $modeId))
            ->get()
            ->keyBy('code');

        $payments = PosPayment::where('company_id', $company->id)
            ->whereIn('method', $modes->keys())
            ->whereHas('sale', fn ($q) => $q->where('status', '!=', 'void')->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]))
            ->with('sale')
            ->get()
            ->sortBy(fn (PosPayment $p) => $p->sale->created_at)
            ->values();

        $running = 0.0;

        return $payments->map(function (PosPayment $payment) use ($modes, &$running) {
            $running += (float) $payment->amount;

            return [
                'date' => $payment->sale->created_at,
                'saleId' => $payment->sale->id,
                'saleNumber' => $payment->sale->sale_number,
                'mode' => $modes->get($payment->method)?->name ?? $payment->method,
                'amount' => round((float) $payment->amount, 2),
                'reference' => $payment->reference,
                'runningTotal' => round($running, 2),
            ];
        });
    }

    /**
     * "add more... Payment Mode Balances" — one row per active payment
     * mode: how much it collected in the period (summed straight off
     * PosPayment, matching paymentModeStatement()'s own filtering) next
     * to its linked GL account's actual closing balance as of the
     * period end — ties day-to-day POS takings back to the ledger, the
     * way a cash/bank reconciliation does for a bank account.
     *
     * @return Collection<int, array{mode: PaymentMode, periodTotal: float, accountBalance: ?float}>
     */
    public function paymentModeBalances(Company $company, Carbon $from, Carbon $to): Collection
    {
        $modes = PaymentMode::where('company_id', $company->id)->where('is_active', true)->with('linkedAccount')->orderBy('sort_order')->orderBy('name')->get();

        $totals = PosPayment::where('company_id', $company->id)
            ->whereHas('sale', fn ($q) => $q->where('status', '!=', 'void')->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]))
            ->selectRaw('method, sum(amount) as total')
            ->groupBy('method')
            ->pluck('total', 'method');

        return $modes->map(fn (PaymentMode $mode) => [
            'mode' => $mode,
            'periodTotal' => round((float) ($totals->get($mode->code) ?? 0), 2),
            'accountBalance' => $mode->linkedAccount ? round($this->accountBalanceAsOf($mode->linkedAccount, $to), 2) : null,
        ]);
    }
}
