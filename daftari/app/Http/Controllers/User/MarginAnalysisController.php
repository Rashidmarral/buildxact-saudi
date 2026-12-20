<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Models\Tag;
use App\Services\Reports\SalesMarginService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Gross margin by customer, salesperson or month for any period.
 *
 * Built on SalesMarginService, so revenue matches the sales analysis (net of
 * discounts, before VAT, company currency) and cost is the unit cost frozen on
 * each invoice line when it was sold. Credit notes are not deducted: a credit
 * note does not record the cost of any goods that came back, so the margin is on
 * what was invoiced. Item and category margin live under Inventory profitability.
 * Hidden from users who may not see costs.
 */
class MarginAnalysisController extends Controller
{
    use ExportsCsv;

    private const GROUPS = ['customer', 'salesperson', 'month'];

    public function __invoke(Request $request, SalesMarginService $margins)
    {
        abort_unless(Auth::user()->canViewCosts(), 403);

        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'group' => ['nullable', 'in:'.implode(',', self::GROUPS)], 'tag' => ['nullable', 'integer'],
        ]);
        $tagId = $data['tag'] ?? null;
        $from = Carbon::parse($data['from'] ?? now()->startOfYear())->startOfDay();
        $to = Carbon::parse($data['to'] ?? now())->endOfDay();
        $group = $data['group'] ?? 'customer';

        $rows = $margins->lines($from, $to, $tagId, false)
            ->groupBy(function (array $row) use ($group) {
                $i = $row['invoice'];

                return match ($group) {
                    'customer' => 'c'.$i->client_id,
                    'salesperson' => $i->salesperson_id ? 's'.$i->salesperson_id : 's0',
                    default => $i->issue_date->format('Y-m'),
                };
            })
            ->map(function ($lines) use ($group) {
                $first = $lines->first()['invoice'];
                $revenue = round((float) $lines->sum('revenue'), 2);
                $cost = round((float) $lines->sum('cost'), 2);
                $margin = round($revenue - $cost, 2);

                return [
                    'label' => match ($group) {
                        'customer' => $first->displayClientName(),
                        'salesperson' => $first->salesperson?->name ?? __('(No salesperson)'),
                        default => $first->issue_date->format('Y-m'),
                    },
                    'invoices' => $lines->pluck('invoice.id')->unique()->count(),
                    'revenue' => $revenue,
                    'cost' => $cost,
                    'margin' => $margin,
                    'margin_percent' => $revenue > 0.004 ? round($margin / $revenue * 100, 1) : 0.0,
                ];
            });

        $rows = $group === 'month' ? $rows->sortKeys()->values() : $rows->sortByDesc('margin')->values();
        $totals = [
            'revenue' => round((float) $rows->sum('revenue'), 2),
            'cost' => round((float) $rows->sum('cost'), 2),
        ];
        $totals['margin'] = round($totals['revenue'] - $totals['cost'], 2);
        $totals['margin_percent'] = $totals['revenue'] > 0.004 ? round($totals['margin'] / $totals['revenue'] * 100, 1) : 0.0;

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('margin-analysis-'.$group.'.csv',
                [__(ucfirst($group)), __('Invoices'), __('Revenue'), __('Cost'), __('Margin'), __('Margin %')],
                $rows->map(fn ($r) => [$r['label'], $r['invoices'], number_format($r['revenue'], 2, '.', ''), number_format($r['cost'], 2, '.', ''), number_format($r['margin'], 2, '.', ''), number_format($r['margin_percent'], 1, '.', '')]));
        }

        return view('user.reports.margin-analysis', compact('rows', 'totals', 'group', 'from', 'to', 'tagId') + ['tags' => Tag::usedOn('client')]);
    }
}
