<?php

namespace App\Services\Reports;

use App\Models\Company;
use Carbon\Carbon;

/**
 * Standard liquidity / profitability / efficiency / leverage ratios, built
 * from the same balance sheet and income statement the reports show, so the
 * numbers always agree with them.
 *
 * Classification is by account code prefix, which also catches the
 * per-customer / per-supplier sub-accounts ("1200-001"):
 *   cash 10xx/11xx · receivables 1200/1250 · inventory 1400 · fixed assets 15xx
 *   payables 2000 · non-current liabilities 2280. Every other asset or
 *   liability counts as current. Ratios with a zero denominator come back
 *   null (shown as "—") rather than a misleading 0 or an error.
 */
class FinancialRatiosService
{
    public function __construct(private FinancialReportService $reports) {}

    public function compute(Company $company, Carbon $from, Carbon $to): array
    {
        $bs = $this->reports->balanceSheet($company, $to->copy()->endOfDay());
        $is = $this->reports->incomeStatement($company, $from->copy()->startOfDay(), $to->copy()->endOfDay());

        $codeStarts = fn ($row, array $prefixes) => $row['account'] && collect($prefixes)->contains(fn ($p) => str_starts_with((string) $row['account']->code, $p));
        $sum = fn ($rows, array $prefixes) => (float) $rows->filter(fn ($r) => $codeStarts($r, $prefixes))->sum('contribution');

        $cash = $sum($bs['assets'], ['10', '11']);
        $receivables = $sum($bs['assets'], ['1200', '1250']);
        $inventory = $sum($bs['assets'], ['1400']);
        $fixedAssets = $sum($bs['assets'], ['15']);
        $currentAssets = (float) $bs['assets']->sum('contribution') - $fixedAssets;

        $payables = $sum($bs['liabilities'], ['2000']);
        $nonCurrentLiabilities = $sum($bs['liabilities'], ['2280']);
        $currentLiabilities = (float) $bs['totalLiabilities'] - $nonCurrentLiabilities;

        $revenue = (float) $is['netSales'];
        $grossProfit = (float) $is['grossProfit'];
        $cogs = $revenue - $grossProfit;
        $operatingProfit = (float) $is['operatingProfit'];
        $netProfit = (float) $is['netProfit'];
        $days = max(1, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);

        $div = fn (float $a, float $b, int $dp = 2) => abs($b) < 0.005 ? null : round($a / $b, $dp);
        $pct = fn (float $a, float $b) => abs($b) < 0.005 ? null : round($a / $b * 100, 1);

        return [
            'days' => $days,
            'figures' => compact('cash', 'receivables', 'inventory', 'currentAssets', 'currentLiabilities', 'payables', 'revenue', 'cogs', 'grossProfit', 'operatingProfit', 'netProfit') + [
                'totalAssets' => (float) $bs['totalAssets'], 'totalLiabilities' => (float) $bs['totalLiabilities'], 'totalEquity' => (float) $bs['totalEquity'],
                'workingCapital' => round($currentAssets - $currentLiabilities, 2),
            ],
            'groups' => [
                'liquidity' => [
                    'current_ratio' => $div($currentAssets, $currentLiabilities),
                    'quick_ratio' => $div($cash + $receivables, $currentLiabilities),
                    'cash_ratio' => $div($cash, $currentLiabilities),
                ],
                'profitability' => [
                    'gross_margin' => $pct($grossProfit, $revenue),
                    'operating_margin' => $pct($operatingProfit, $revenue),
                    'net_margin' => $pct($netProfit, $revenue),
                    'return_on_equity' => $pct($netProfit, (float) $bs['totalEquity']),
                ],
                'efficiency' => [
                    'dso' => $div($receivables * $days, $revenue, 1),
                    'dpo' => $div($payables * $days, $cogs, 1),
                    'inventory_days' => $div($inventory * $days, $cogs, 1),
                ],
                'leverage' => [
                    'debt_to_equity' => $div((float) $bs['totalLiabilities'], (float) $bs['totalEquity']),
                    'liabilities_to_assets' => $pct((float) $bs['totalLiabilities'], (float) $bs['totalAssets']),
                ],
            ],
        ];
    }
}
