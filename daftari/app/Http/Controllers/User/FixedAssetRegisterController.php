<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The fixed asset register as of a date (cost, accumulated depreciation, net book
 * value, grouped by category or branch) plus the depreciation still to come.
 *
 * "As of" works by taking each asset's current accumulated depreciation and backing
 * out the depreciation and impairment journals dated after that date. Cost or life
 * restatements posted after the date are not backed out. Assets acquired after the
 * date, or disposed of on or before it, are left out.
 */
class FixedAssetRegisterController extends Controller
{
    use ExportsCsv;

    public const HORIZONS = [12, 24, 36, 60];

    public function __invoke(Request $request)
    {
        $company = Auth::user()->company;
        try {
            $asOf = Carbon::parse($request->query('as_of', now()->toDateString()))->startOfDay();
        } catch (\Throwable) {
            $asOf = now()->startOfDay();
        }
        $group = in_array($request->query('group'), ['category', 'branch', 'none'], true) ? $request->query('group') : 'category';
        $horizon = in_array((int) $request->query('months'), self::HORIZONS, true) ? (int) $request->query('months') : 12;

        $assets = FixedAsset::with(['fixedAssetCategory', 'branch'])
            ->whereDate('acquisition_date', '<=', $asOf)
            ->where(fn ($q) => $q->where('status', '!=', 'disposed')->orWhereNull('disposed_at')->orWhereDate('disposed_at', '>', $asOf))
            ->orderBy('asset_code')->get();

        $after = $this->postedAfter($company->id, $assets->pluck('id')->all(), $asOf);

        $rows = $assets->map(function (FixedAsset $a) use ($after, $asOf) {
            $accum = max(0, round((float) $a->accumulated_depreciation - ($after[$a->id] ?? 0), 2));
            $disposedLater = $a->status === 'disposed';

            return [
                'asset' => $a, 'cost' => (float) $a->acquisition_cost, 'accumulated' => $accum,
                'nbv' => round((float) $a->acquisition_cost - $accum, 2),
                'group' => match (request()->query('group', 'category')) {
                    'branch' => $a->branch?->name ?? __('No branch'),
                    'none' => __('All assets'),
                    default => $a->categoryLabel() ?? __('Uncategorised'),
                },
                'note' => $disposedLater ? __('disposed later') : null,
            ];
        });

        $groups = $rows->groupBy('group')->map(fn ($g) => [
            'rows' => $g, 'cost' => round($g->sum('cost'), 2), 'accumulated' => round($g->sum('accumulated'), 2), 'nbv' => round($g->sum('nbv'), 2),
        ])->sortKeys();

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('fixed-asset-register-'.$asOf->toDateString().'.csv',
                [__('Code'), __('Asset'), __('Group'), __('Acquired'), __('Cost'), __('Accumulated depreciation'), __('Net book value'), __('Method'), __('Life (years)')],
                $rows->map(fn ($r) => [
                    $r['asset']->asset_code, $r['asset']->name, $r['group'], $r['asset']->acquisition_date->toDateString(),
                    number_format($r['cost'], 2, '.', ''), number_format($r['accumulated'], 2, '.', ''), number_format($r['nbv'], 2, '.', ''),
                    $r['asset']->depreciation_method, $r['asset']->useful_life_years,
                ]));
        }

        return view('user.reports.fixed-asset-register', [
            'asOf' => $asOf, 'group' => $group, 'groups' => $groups, 'horizon' => $horizon, 'horizons' => self::HORIZONS,
            'totals' => ['cost' => round($rows->sum('cost'), 2), 'accumulated' => round($rows->sum('accumulated'), 2), 'nbv' => round($rows->sum('nbv'), 2)],
            'schedule' => $this->schedule(FixedAsset::where('status', 'active')->get(), $horizon),
        ]);
    }

    /** @return array<int, float> asset id => depreciation + impairment posted after $asOf */
    private function postedAfter(int $companyId, array $assetIds, Carbon $asOf): array
    {
        if (empty($assetIds)) {
            return [];
        }

        $entries = JournalEntry::where('company_id', $companyId)
            ->whereIn('source_type', ['fixed_asset_depreciation', 'fixed_asset_impairment'])
            ->whereDate('entry_date', '>', $asOf)
            ->get(['id', 'source_type', 'source_id']);

        if ($entries->isEmpty()) {
            return [];
        }

        $debits = JournalEntryLine::whereIn('journal_entry_id', $entries->pluck('id'))->selectRaw('journal_entry_id, SUM(debit) as d')->groupBy('journal_entry_id')->pluck('d', 'journal_entry_id');
        $out = [];
        foreach ($entries as $e) {
            $assetId = $e->source_type === 'fixed_asset_depreciation' ? intdiv((int) $e->source_id, 1_000_000) : intdiv((int) $e->source_id, 1_000);
            $out[$assetId] = ($out[$assetId] ?? 0) + (float) ($debits[$e->id] ?? 0);
        }

        return $out;
    }

    /**
     * Month-by-month depreciation still to come for active assets, starting next month,
     * simulated the same way the monthly run charges it (flat straight-line; declining
     * balance on the shrinking book value; never below salvage value).
     *
     * @return array<int, array{month: string, amount: float}>
     */
    private function schedule($assets, int $months): array
    {
        $state = [];
        foreach ($assets as $a) {
            if (! $a->isFullyDepreciated()) {
                $state[] = ['a' => $a, 'accum' => (float) $a->accumulated_depreciation];
            }
        }

        $out = [];
        $month = now()->startOfMonth()->addMonthNoOverflow();
        for ($i = 0; $i < $months; $i++, $month->addMonthNoOverflow()) {
            $total = 0.0;
            foreach ($state as &$s) {
                $a = $s['a'];
                if ($a->acquisition_date->copy()->startOfMonth()->gt($month)) {
                    continue; // not bought yet in this month
                }
                $remaining = max(0, $a->depreciableBase() - $s['accum']);
                if ($remaining <= 0.004) {
                    continue;
                }
                $amount = $a->depreciation_method === 'declining_balance'
                    ? round(((float) $a->acquisition_cost - $s['accum']) * ((2 / max(1, $a->useful_life_years)) / 12), 2)
                    : ($a->post_impairment_monthly !== null ? (float) $a->post_impairment_monthly : round($a->depreciableBase() / max(1, $a->useful_life_years * 12), 2));
                $amount = min($amount, $remaining);
                $s['accum'] += $amount;
                $total += $amount;
            }
            unset($s);
            $out[] = ['month' => $month->format('Y-m'), 'amount' => round($total, 2)];
        }

        return $out;
    }
}
