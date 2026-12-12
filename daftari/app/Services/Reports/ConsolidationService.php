<?php

namespace App\Services\Reports;

use App\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Account-type totals for one company straight from the ledger tables.
 * Deliberately bypasses the tenant-scoped Eloquent models — it is only
 * ever called for companies that are members of the caller's own group.
 */
class ConsolidationService
{
    /**
     * @return array{revenue: float, expenses: float, netIncome: float, assets: float, liabilities: float, equity: float, retained: float}
     */
    public function totals(Company $company, Carbon $from, Carbon $to): array
    {
        $net = fn (string $type, ?Carbon $start, Carbon $end, string $side) => (function () use ($company, $type, $start, $end, $side) {
            $row = DB::table('journal_entry_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('e.company_id', $company->id)
                ->where('a.type', $type)
                ->when($start, fn ($q) => $q->whereDate('e.entry_date', '>=', $start->toDateString()))
                ->whereDate('e.entry_date', '<=', $end->toDateString())
                ->selectRaw('COALESCE(SUM(l.debit),0) as d, COALESCE(SUM(l.credit),0) as c')
                ->first();

            return round($side === 'credit' ? $row->c - $row->d : $row->d - $row->c, 2);
        })();

        $revenue = $net('revenue', $from, $to, 'credit');
        $expenses = $net('expense', $from, $to, 'debit');

        // Balance sheet items as of the period end; profit earned before
        // the period start but still unclosed is shown as retained earnings.
        $incomeToDate = $net('revenue', null, $to, 'credit') - $net('expense', null, $to, 'debit');

        return [
            'revenue' => $revenue,
            'expenses' => $expenses,
            'netIncome' => round($revenue - $expenses, 2),
            'assets' => $net('asset', null, $to, 'debit'),
            'liabilities' => $net('liability', null, $to, 'credit'),
            'equity' => $net('equity', null, $to, 'credit'),
            'retained' => round($incomeToDate, 2),
        ];
    }

    /**
     * @param  iterable<Company>  $members
     * @return array{rows: array<int, array>, combined: array, excluded: array<int, Company>}
     */
    public function consolidate(iterable $members, Company $reporting, Carbon $from, Carbon $to, float $intercompanySales = 0.0, float $intercompanyBalances = 0.0): array
    {
        $rows = [];
        $excluded = [];

        foreach ($members as $member) {
            if ($member->currency !== $reporting->currency) {
                $excluded[] = $member;

                continue;
            }

            $rows[$member->id] = ['company' => $member] + $this->totals($member, $from, $to);
        }

        $sum = fn (string $key) => round(array_sum(array_column($rows, $key)), 2);

        $combined = [
            'revenue' => round($sum('revenue') - $intercompanySales, 2),
            'expenses' => round($sum('expenses') - $intercompanySales, 2),
            'netIncome' => $sum('netIncome'),
            'assets' => round($sum('assets') - $intercompanyBalances, 2),
            'liabilities' => round($sum('liabilities') - $intercompanyBalances, 2),
            'equity' => $sum('equity'),
            'retained' => $sum('retained'),
        ];

        return compact('rows', 'combined', 'excluded');
    }
}
