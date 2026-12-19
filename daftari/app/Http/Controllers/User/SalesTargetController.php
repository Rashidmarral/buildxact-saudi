<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Salesperson;
use App\Models\SalespersonTarget;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Monthly sales targets per salesperson and the achievement against them.
 * Actual sales use the same basis as the commission report: net sales
 * (after discount, before VAT) issued in the period, less credit notes issued
 * in it. Draft, cancelled and pending-approval invoices and imported history
 * never count.
 */
class SalesTargetController extends Controller
{
    private const EXCLUDED_STATUSES = ['draft', 'cancelled', 'pending_approval'];

    public function index(Request $request)
    {
        $data = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'period' => ['nullable', 'in:year,q1,q2,q3,q4,m1,m2,m3,m4,m5,m6,m7,m8,m9,m10,m11,m12'],
        ]);
        $year = (int) ($data['year'] ?? now()->year);
        $period = $data['period'] ?? 'year';

        [$months, $from, $to] = $this->resolvePeriod($year, $period);

        $people = Salesperson::where('is_active', true)->orderBy('name')->get();
        $targets = SalespersonTarget::where('year', $year)->whereIn('month', $months)
            ->selectRaw('salesperson_id, SUM(amount) as total')->groupBy('salesperson_id')->pluck('total', 'salesperson_id');
        $actuals = $this->actualSales($from, $to);

        $rows = $people->map(function (Salesperson $p) use ($targets, $actuals) {
            $target = round((float) ($targets[$p->id] ?? 0), 2);
            $actual = round((float) ($actuals[$p->id] ?? 0), 2);

            return ['person' => $p, 'target' => $target, 'actual' => $actual, 'gap' => round($actual - $target, 2), 'pct' => $target > 0 ? round($actual / $target * 100, 1) : null];
        })->filter(fn ($r) => $r['target'] > 0 || $r['actual'] != 0)->sortByDesc(fn ($r) => $r['pct'] ?? -1)->values();

        $totalTarget = round($rows->sum('target'), 2);
        $totalActual = round($rows->sum('actual'), 2);

        return view('user.sales-targets.index', [
            'rows' => $rows, 'year' => $year, 'period' => $period, 'from' => $from, 'to' => $to,
            'totalTarget' => $totalTarget, 'totalActual' => $totalActual,
            'totalPct' => $totalTarget > 0 ? round($totalActual / $totalTarget * 100, 1) : null,
        ]);
    }

    public function edit(Request $request)
    {
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'min:2000', 'max:2100']])['year'] ?? now()->year);

        $targets = SalespersonTarget::where('year', $year)->get()->groupBy('salesperson_id')
            ->map(fn ($rows) => $rows->pluck('amount', 'month'));

        return view('user.sales-targets.edit', [
            'year' => $year,
            'people' => Salesperson::where('is_active', true)->orderBy('name')->get(),
            'targets' => $targets,
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'targets' => ['nullable', 'array'],
            'targets.*' => ['nullable', 'array'],
            'targets.*.*' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $companyId = Auth::user()->company_id;
        $allowed = Salesperson::where('company_id', $companyId)->pluck('id')->all();

        DB::transaction(function () use ($data, $companyId, $allowed) {
            foreach (($data['targets'] ?? []) as $personId => $months) {
                if (! in_array((int) $personId, $allowed, true)) {
                    continue;
                }

                foreach ($months as $month => $amount) {
                    $month = (int) $month;

                    if ($month < 1 || $month > 12) {
                        continue;
                    }

                    $where = ['company_id' => $companyId, 'salesperson_id' => (int) $personId, 'year' => (int) $data['year'], 'month' => $month];

                    if ($amount === null || $amount === '' || (float) $amount <= 0) {
                        SalespersonTarget::where($where)->delete();

                        continue;
                    }

                    SalespersonTarget::updateOrCreate($where, ['amount' => round((float) $amount, 2)]);
                }
            }
        });

        AuditLog::record('sales_targets.update', null, __('Updated sales targets for :year', ['year' => $data['year']]));

        return redirect()->route('app.salespersons.targets', ['year' => $data['year']])->with('status', __('Sales targets saved.'));
    }

    /** @return array{0: int[], 1: Carbon, 2: Carbon} */
    private function resolvePeriod(int $year, string $period): array
    {
        if ($period === 'year') {
            $months = range(1, 12);
        } elseif ($period[0] === 'q') {
            $q = (int) substr($period, 1);
            $months = range(($q - 1) * 3 + 1, $q * 3);
        } else {
            $months = [(int) substr($period, 1)];
        }

        $from = Carbon::create($year, min($months), 1)->startOfDay();
        $to = Carbon::create($year, max($months), 1)->endOfMonth()->endOfDay();

        return [$months, $from, $to];
    }

    /** @return array<int, float> salesperson id => net sales less credit notes, in base currency */
    private function actualSales(Carbon $from, Carbon $to): array
    {
        $totals = [];

        Invoice::whereNotNull('salesperson_id')->where('is_imported', false)
            ->whereNotIn('status', self::EXCLUDED_STATUSES)->whereBetween('issue_date', [$from, $to])->get()
            ->each(function (Invoice $i) use (&$totals) {
                $totals[$i->salesperson_id] = ($totals[$i->salesperson_id] ?? 0) + round(((float) $i->subtotal - (float) $i->discount_total) * ((float) $i->exchange_rate ?: 1.0), 2);
            });

        CreditNote::with('invoice:id,salesperson_id,is_imported')->where('status', 'issued')->whereBetween('issue_date', [$from, $to])->get()
            ->each(function (CreditNote $c) use (&$totals) {
                if ($c->invoice && ! $c->invoice->is_imported && $c->invoice->salesperson_id) {
                    $totals[$c->invoice->salesperson_id] = ($totals[$c->invoice->salesperson_id] ?? 0) - round((float) $c->subtotal * ((float) $c->exchange_rate ?: 1.0), 2);
                }
            });

        return $totals;
    }
}
