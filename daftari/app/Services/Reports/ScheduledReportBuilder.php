<?php

namespace App\Services\Reports;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\ScheduledReport;
use Illuminate\Support\Carbon;

/**
 * Turns a scheduled report into a plain table (title, subtitle, rows of
 * label/amount) that the email shows in its body and attaches as CSV. Uses
 * the same FinancialReportService figures as the on-screen reports.
 */
class ScheduledReportBuilder
{
    public function __construct(private FinancialReportService $reports) {}

    /** @return array{title: string, subtitle: string, rows: array<int, array{0: string, 1: float|null}>} */
    public function build(ScheduledReport $schedule, Company $company, Carbon $today): array
    {
        [$from, $to] = $schedule->period($today);

        return match ($schedule->report) {
            'income_statement' => $this->incomeStatement($company, $from, $to),
            'balance_sheet' => $this->balanceSheet($company, $today),
            'receivables_aging' => $this->aging($company, $today),
        };
    }

    private function incomeStatement(Company $company, Carbon $from, Carbon $to): array
    {
        $is = $this->reports->incomeStatement($company, $from, $to);
        $rows = [[__('Revenue'), null]];
        foreach ($is['revenueLines'] as $line) {
            $rows[] = ['  '.$line['account']->name, round((float) $line['amount'], 2)];
        }
        $rows[] = [__('Net sales'), round($is['netSales'], 2)];
        $rows[] = [__('Expenses'), null];
        foreach ($is['expenseLines'] as $line) {
            $rows[] = ['  '.$line['account']->name, round((float) $line['amount'], 2)];
        }
        $rows[] = [__('Gross profit'), round($is['grossProfit'], 2)];
        $rows[] = [__('Net profit'), round($is['netProfit'], 2)];

        return ['title' => __('Income statement'), 'subtitle' => $from->toDateString().' → '.$to->toDateString(), 'rows' => $rows];
    }

    private function balanceSheet(Company $company, Carbon $asOf): array
    {
        $bs = $this->reports->balanceSheet($company, $asOf->copy()->endOfDay());
        $rows = [];
        foreach ([__('Assets') => ['assets', 'totalAssets'], __('Liabilities') => ['liabilities', 'totalLiabilities'], __('Equity') => ['equity', 'totalEquity']] as $label => [$group, $total]) {
            $rows[] = [$label, null];
            foreach ($bs[$group] as $line) {
                $rows[] = ['  '.($line['account']->name ?? $line['label'] ?? ''), round((float) $line['contribution'], 2)];
            }
            $rows[] = [__('Total :group', ['group' => strtolower($label)]), round((float) $bs[$total], 2)];
        }

        return ['title' => __('Balance sheet'), 'subtitle' => __('As of :date', ['date' => $asOf->toDateString()]), 'rows' => $rows];
    }

    private function aging(Company $company, Carbon $asOf): array
    {
        $buckets = ['current' => 0.0, '1_30' => 0.0, '31_60' => 0.0, '61_plus' => 0.0];
        $byClient = [];

        Invoice::withoutGlobalScopes()->with('client')->where('company_id', $company->id)->where('currency', $company->currency)
            ->whereIn('status', ['sent', 'partially_paid', 'overdue'])->get()
            ->each(function (Invoice $invoice) use (&$buckets, &$byClient, $asOf) {
                $balance = $invoice->balanceDue();
                if ($balance <= 0.004) {
                    return;
                }
                $late = $invoice->due_date ? (int) $invoice->due_date->startOfDay()->diffInDays($asOf->copy()->startOfDay(), false) : 0;
                $key = $late <= 0 ? 'current' : ($late <= 30 ? '1_30' : ($late <= 60 ? '31_60' : '61_plus'));
                $buckets[$key] += $balance;
                $byClient[$invoice->client?->name ?? '—'] = ($byClient[$invoice->client?->name ?? '—'] ?? 0) + $balance;
            });

        $rows = [
            [__('Current'), round($buckets['current'], 2)], [__('1–30 days'), round($buckets['1_30'], 2)],
            [__('31–60 days'), round($buckets['31_60'], 2)], [__('61+ days'), round($buckets['61_plus'], 2)],
            [__('Total outstanding'), round(array_sum($buckets), 2)], [__('Largest balances'), null],
        ];
        arsort($byClient);
        foreach (array_slice($byClient, 0, 10, true) as $name => $amount) {
            $rows[] = ['  '.$name, round($amount, 2)];
        }

        return ['title' => __('Aged receivables'), 'subtitle' => __('As of :date', ['date' => $asOf->toDateString()]), 'rows' => $rows];
    }
}
