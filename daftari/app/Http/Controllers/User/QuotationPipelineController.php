<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Models\Quotation;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * How quotations turn into business: what was sent, won, lost, expired or is
 * still open, with win rate, value won and average days to accept, by
 * salesperson, customer or month of issue.
 *
 * Counts quotations issued in the period. Drafts, ones waiting for approval and
 * superseded revisions are not counted, so a revised quote counts once. Won =
 * accepted or converted to an invoice; decided = won + rejected + expired; win
 * rate = won ÷ decided. Values are the net amount before VAT and only cover
 * quotations in the company currency; quotations in another currency are counted
 * but not valued, because a quotation stores no exchange rate.
 */
class QuotationPipelineController extends Controller
{
    use ExportsCsv;

    private const SENT = ['issued', 'accepted', 'converted', 'expired', 'rejected'];

    private const GROUPS = ['salesperson', 'customer', 'month'];

    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'group' => ['nullable', 'in:'.implode(',', self::GROUPS)],
            'type' => ['nullable', 'in:quotation,proforma'],
        ]);
        $from = Carbon::parse($data['from'] ?? now()->startOfYear())->startOfDay();
        $to = Carbon::parse($data['to'] ?? now())->endOfDay();
        $group = $data['group'] ?? 'salesperson';
        $type = $data['type'] ?? 'quotation';
        $currency = Auth::user()->company?->currency ?? 'SAR';

        $quotations = Quotation::with(['client:id,name,name_ar', 'salesperson:id,name'])
            ->where('type', $type)->whereIn('status', self::SENT)
            ->whereBetween('issue_date', [$from, $to])->get();

        $blank = fn () => ['sent' => 0, 'won' => 0, 'lost' => 0, 'expired' => 0, 'open' => 0, 'value_sent' => 0.0, 'value_won' => 0.0, 'accept_days' => [], 'foreign' => 0];
        $tally = function (array &$bucket, Quotation $q) use ($currency) {
            $bucket['sent']++;
            $key = match ($q->status) {
                'accepted', 'converted' => 'won', 'rejected' => 'lost', 'expired' => 'expired', default => 'open',
            };
            $bucket[$key]++;

            if (strtoupper((string) $q->currency) === strtoupper($currency)) {
                $net = (float) $q->subtotal - (float) $q->discount_total;
                $bucket['value_sent'] += $net;
                if ($key === 'won') {
                    $bucket['value_won'] += $net;
                }
            } else {
                $bucket['foreign']++;
            }

            if ($key === 'won' && $q->accepted_at && $q->issue_date) {
                $bucket['accept_days'][] = max(0, $q->issue_date->startOfDay()->diffInDays($q->accepted_at->copy()->startOfDay()));
            }
        };

        $overall = $blank();
        $rows = [];
        foreach ($quotations as $q) {
            $tally($overall, $q);
            [$key, $label] = match ($group) {
                'customer' => ['c'.$q->client_id, $q->client?->name ?? __('Deleted client')],
                'month' => [$q->issue_date->format('Y-m'), $q->issue_date->format('Y-m')],
                default => [$q->salesperson_id ? 's'.$q->salesperson_id : 's0', $q->salesperson?->name ?? __('(No salesperson)')],
            };
            $rows[$key] ??= ['label' => $label] + $blank();
            $tally($rows[$key], $q);
        }

        $finish = function (array $r) {
            $decided = $r['won'] + $r['lost'] + $r['expired'];
            $r['win_rate'] = $decided > 0 ? round($r['won'] / $decided * 100, 1) : null;
            $r['avg_days'] = $r['accept_days'] ? round(array_sum($r['accept_days']) / count($r['accept_days']), 1) : null;
            $r['value_sent'] = round($r['value_sent'], 2);
            $r['value_won'] = round($r['value_won'], 2);

            return $r;
        };
        $rows = collect($rows)->map($finish);
        $rows = $group === 'month' ? $rows->sortKeys()->values() : $rows->sortByDesc('value_won')->sortByDesc('won')->values();
        $overall = $finish($overall);

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('quotation-pipeline-'.$group.'.csv',
                [__(ucfirst($group)), __('Sent'), __('Won'), __('Lost'), __('Expired'), __('Open'), __('Win rate %'), __('Value sent'), __('Value won'), __('Avg days to accept')],
                $rows->map(fn ($r) => [$r['label'], $r['sent'], $r['won'], $r['lost'], $r['expired'], $r['open'], $r['win_rate'] ?? '', number_format($r['value_sent'], 2, '.', ''), number_format($r['value_won'], 2, '.', ''), $r['avg_days'] ?? '']));
        }

        return view('user.reports.quotation-pipeline', compact('rows', 'overall', 'group', 'from', 'to', 'type', 'currency'));
    }
}
