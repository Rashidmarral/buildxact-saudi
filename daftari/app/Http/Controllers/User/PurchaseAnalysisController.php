<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Models\Bill;
use App\Models\PurchaseReturn;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Purchases ranked by supplier, item, category or month for any period — the
 * mirror of the sales analysis.
 *
 * Amounts are net of discounts and before VAT, in the company currency (each
 * bill converted at its own rate). Draft, void and pending-approval bills and
 * imported history never count. Purchase returns issued in the period are netted
 * off for the supplier and month views; bill lines have no return link per
 * item, so the item and category views show purchases before returns.
 */
class PurchaseAnalysisController extends Controller
{
    use ExportsCsv;

    private const EXCLUDED = ['draft', 'void', 'pending_approval', 'rejected'];

    private const GROUPS = ['supplier', 'item', 'category', 'month'];

    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'group' => ['nullable', 'in:'.implode(',', self::GROUPS)], 'tag' => ['nullable', 'integer'],
        ]);
        $tagId = $data['tag'] ?? null;
        $from = Carbon::parse($data['from'] ?? now()->startOfYear())->startOfDay();
        $to = Carbon::parse($data['to'] ?? now())->endOfDay();
        $group = $data['group'] ?? 'supplier';
        $byItem = in_array($group, ['item', 'category'], true);

        $rows = [];
        $add = function (string $key, string $label, float $purchases, float $returns, int $billId) use (&$rows) {
            $rows[$key] ??= ['label' => $label, 'purchases' => 0.0, 'returns' => 0.0, 'bills' => []];
            $rows[$key]['purchases'] += $purchases;
            $rows[$key]['returns'] += $returns;
            $rows[$key]['bills'][$billId] = true;
        };

        $bills = Bill::with(['supplier:id,name,name_ar'] + ($byItem ? ['items.item:id,name,category'] : []))
            ->whereNull('import_batch_id')->whereNotIn('status', self::EXCLUDED)
            ->whereBetween('bill_date', [$from, $to])
            ->when($tagId, fn ($q) => $q->whereIn('supplier_id', Tag::recordIds($tagId, 'supplier')))->get();

        foreach ($bills as $b) {
            $rate = (float) $b->exchange_rate ?: 1.0;
            $net = round(((float) $b->subtotal - (float) $b->discount_total) * $rate, 2);

            if ($byItem) {
                $subtotal = (float) $b->subtotal;
                $keep = $subtotal > 0 ? 1 - ((float) $b->discount_total / $subtotal) : 1;
                foreach ($b->items as $line) {
                    $lineNet = round((float) $line->quantity * (float) $line->unit_price * $keep * $rate, 2);
                    if ($group === 'item') {
                        $key = $line->item_id ? 'i'.$line->item_id : 'd'.mb_strtolower((string) $line->description);
                        $label = $line->item?->name ?? ($line->description ?: __('(No item)'));
                    } else {
                        $label = trim((string) ($line->item?->category ?? '')) ?: __('Uncategorised');
                        $key = mb_strtolower($label);
                    }
                    $add($key, $label, $lineNet, 0.0, $b->id);
                }

                continue;
            }

            [$key, $label] = match ($group) {
                'supplier' => ['s'.$b->supplier_id, $b->supplier?->name ?? __('(No supplier)')],
                default => [$b->bill_date->format('Y-m'), $b->bill_date->format('Y-m')],
            };
            $add($key, $label, $net, 0.0, $b->id);
        }

        if (! $byItem) {
            PurchaseReturn::with('supplier:id,name,name_ar')
                ->where('status', 'issued')->whereBetween('issue_date', [$from, $to])
                ->when($tagId, fn ($q) => $q->whereIn('supplier_id', Tag::recordIds($tagId, 'supplier')))->get()
                ->each(function (PurchaseReturn $r) use ($group, $add) {
                    $amount = round((float) $r->subtotal * ((float) $r->exchange_rate ?: 1.0), 2);
                    [$key, $label] = match ($group) {
                        'supplier' => ['s'.$r->supplier_id, $r->supplier?->name ?? __('(No supplier)')],
                        default => [$r->issue_date->format('Y-m'), $r->issue_date->format('Y-m')],
                    };
                    $add($key, $label, 0.0, $amount, 0);
                });
        }

        $rows = collect($rows)->map(function ($r) {
            $r['net'] = round($r['purchases'] - $r['returns'], 2);
            $r['count'] = count(array_filter(array_keys($r['bills']), fn ($id) => $id > 0));

            return $r;
        });
        $rows = $group === 'month' ? $rows->sortKeys()->values() : $rows->sortByDesc('net')->values();
        $total = round($rows->sum('net'), 2);
        $rows = $rows->map(fn ($r) => $r + ['share' => $total > 0 ? round($r['net'] / $total * 100, 1) : 0.0]);

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('purchase-analysis-'.$group.'.csv',
                [__(ucfirst($group)), __('Bills'), __('Purchases'), __('Returns'), __('Net purchases'), __('Share %')],
                $rows->map(fn ($r) => [$r['label'], $r['count'], number_format($r['purchases'], 2, '.', ''), number_format($r['returns'], 2, '.', ''), number_format($r['net'], 2, '.', ''), $r['share']]));
        }

        return view('user.reports.purchase-analysis', compact('rows', 'total', 'group', 'from', 'to', 'byItem', 'tagId') + ['tags' => Tag::usedOn('supplier')]);
    }
}
