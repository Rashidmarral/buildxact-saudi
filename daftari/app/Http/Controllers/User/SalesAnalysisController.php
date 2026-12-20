<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Sales ranked by customer, item, category, salesperson or month for any period.
 *
 * Amounts are net of discounts and before VAT, in the company currency (each
 * invoice converted at its own rate). Draft, cancelled and pending-approval
 * invoices and imported history never count. Credit notes are netted off for the
 * customer, salesperson and month views; invoice lines have no credit-note link
 * per item, so the item and category views show sales before credit notes.
 */
class SalesAnalysisController extends Controller
{
    use ExportsCsv;

    private const EXCLUDED = ['draft', 'cancelled', 'pending_approval'];

    private const GROUPS = ['customer', 'item', 'category', 'salesperson', 'month'];

    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'group' => ['nullable', 'in:'.implode(',', self::GROUPS)], 'tag' => ['nullable', 'integer'],
        ]);
        $tagId = $data['tag'] ?? null;
        $from = Carbon::parse($data['from'] ?? now()->startOfYear())->startOfDay();
        $to = Carbon::parse($data['to'] ?? now())->endOfDay();
        $group = $data['group'] ?? 'customer';
        $byItem = in_array($group, ['item', 'category'], true);

        $rows = [];
        $add = function (string $key, string $label, float $sales, float $credits, int $invoiceId) use (&$rows) {
            $rows[$key] ??= ['label' => $label, 'sales' => 0.0, 'credits' => 0.0, 'invoices' => []];
            $rows[$key]['sales'] += $sales;
            $rows[$key]['credits'] += $credits;
            $rows[$key]['invoices'][$invoiceId] = true;
        };

        $invoices = Invoice::with(['client:id,name,name_ar', 'salesperson:id,name'] + ($byItem ? ['items.item:id,name,category'] : []))
            ->where('is_imported', false)->whereNotIn('status', self::EXCLUDED)
            ->whereBetween('issue_date', [$from, $to])
            ->when($tagId, fn ($q) => $q->whereIn('client_id', Tag::recordIds($tagId, 'client')))->get();

        foreach ($invoices as $i) {
            $rate = (float) $i->exchange_rate ?: 1.0;
            $net = round(((float) $i->subtotal - (float) $i->discount_total) * $rate, 2);

            if ($byItem) {
                $subtotal = (float) $i->subtotal;
                $keep = $subtotal > 0 ? 1 - ((float) $i->discount_total / $subtotal) : 1;
                foreach ($i->items as $line) {
                    $lineNet = round((float) $line->quantity * (float) $line->unit_price * $keep * $rate, 2);
                    if ($group === 'item') {
                        $key = $line->item_id ? 'i'.$line->item_id : 'd'.mb_strtolower((string) $line->description);
                        $label = $line->item?->name ?? ($line->description ?: __('(No item)'));
                    } else {
                        $label = trim((string) ($line->item?->category ?? '')) ?: __('Uncategorised');
                        $key = mb_strtolower($label);
                    }
                    $add($key, $label, $lineNet, 0.0, $i->id);
                }

                continue;
            }

            [$key, $label] = match ($group) {
                'customer' => ['c'.$i->client_id, $i->displayClientName()],
                'salesperson' => [$i->salesperson_id ? 's'.$i->salesperson_id : 's0', $i->salesperson?->name ?? __('(No salesperson)')],
                default => [$i->issue_date->format('Y-m'), $i->issue_date->format('Y-m')],
            };
            $add($key, $label, $net, 0.0, $i->id);
        }

        if (! $byItem) {
            CreditNote::with(['client:id,name,name_ar', 'invoice:id,salesperson_id,is_imported,exchange_rate'])
                ->where('status', 'issued')->whereBetween('issue_date', [$from, $to])
                ->when($tagId, fn ($q) => $q->whereIn('client_id', Tag::recordIds($tagId, 'client')))->get()
                ->each(function (CreditNote $c) use ($group, $add) {
                    if ($c->invoice && $c->invoice->is_imported) {
                        return;
                    }
                    $amount = round((float) $c->subtotal * ((float) $c->exchange_rate ?: 1.0), 2);
                    [$key, $label] = match ($group) {
                        'customer' => ['c'.$c->client_id, $c->client?->display_name ?? $c->client?->name ?? __('Customer')],
                        'salesperson' => [$c->invoice?->salesperson_id ? 's'.$c->invoice->salesperson_id : 's0', __('(No salesperson)')],
                        default => [$c->issue_date->format('Y-m'), $c->issue_date->format('Y-m')],
                    };
                    $add($key, $label, 0.0, $amount, 0);
                });
        }

        $rows = collect($rows)->map(function ($r) {
            $r['net'] = round($r['sales'] - $r['credits'], 2);
            $r['count'] = count(array_filter(array_keys($r['invoices']), fn ($id) => $id > 0));

            return $r;
        });
        $rows = $group === 'month' ? $rows->sortKeys()->values() : $rows->sortByDesc('net')->values();
        $total = round($rows->sum('net'), 2);
        $rows = $rows->map(fn ($r) => $r + ['share' => $total > 0 ? round($r['net'] / $total * 100, 1) : 0.0]);

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('sales-analysis-'.$group.'.csv',
                [__(ucfirst($group)), __('Invoices'), __('Sales'), __('Credit notes'), __('Net sales'), __('Share %')],
                $rows->map(fn ($r) => [$r['label'], $r['count'], number_format($r['sales'], 2, '.', ''), number_format($r['credits'], 2, '.', ''), number_format($r['net'], 2, '.', ''), $r['share']]));
        }

        return view('user.reports.sales-analysis', compact('rows', 'total', 'group', 'from', 'to', 'byItem', 'tagId') + ['tags' => Tag::usedOn('client')]);
    }
}
