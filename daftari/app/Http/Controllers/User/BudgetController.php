<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\CostCenter;
use App\Services\MpdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BudgetController extends Controller
{
    use ExportsCsv, ResolvesPerPage;

    public function index(Request $request)
    {
        return view('user.budgets.index', [
            'budgets' => Budget::with('costCenter')->withCount('lines')->orderByDesc('fiscal_year')->paginate($this->resolvePerPage($request))->withQueryString(),
        ]);
    }

    public function create()
    {
        return view('user.budgets.form', [
            'budget' => new Budget(['fiscal_year' => (int) now()->format('Y')]),
            'accounts' => $this->budgetableAccounts(),
            'costCenters' => CostCenter::where('is_active', true)->orderBy('name')->get(),
            'lines' => collect(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $budget = DB::transaction(function () use ($data) {
            $budget = Budget::create([
                'created_by' => Auth::id(),
                'cost_center_id' => $data['cost_center_id'] ?? null,
                'name' => $data['name'],
                'fiscal_year' => $data['fiscal_year'],
                'notes' => $data['notes'] ?? null,
            ]);

            $this->syncLines($budget, $data['lines'] ?? []);

            return $budget;
        });

        AuditLog::record('budget.create', $budget, __('Created budget ":name" for :year', ['name' => $budget->name, 'year' => $budget->fiscal_year]));

        return redirect()->route('app.budgets.show', $budget)->with('status', __('Budget created.'));
    }

    public function show(Request $request, Budget $budget)
    {
        // "add more detailed reports... more wide options" — the
        // budget's own fiscal year is still the default range (an
        // annual budget vs. an annual actual), but a custom from/to
        // lets you check progress against it mid-year without waiting
        // for the year to close, the same "Custom" option every other
        // report's period selector already offers.
        $fromDate = $request->filled('from') ? $request->query('from') : "{$budget->fiscal_year}-01-01";
        $toDate = $request->filled('to') ? $request->query('to') : "{$budget->fiscal_year}-12-31";
        $isCustomRange = $request->filled('from') || $request->filled('to');

        $rows = $budget->lines()->with('account')->get()->map(function (BudgetLine $line) use ($fromDate, $toDate, $budget) {
            $account = $line->account;
            $lines = fn () => $account->journalEntryLines()
                ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', [$fromDate, $toDate]))
                ->when($budget->cost_center_id, fn ($q) => $q->where('cost_center_id', $budget->cost_center_id));
            $debit = (float) $lines()->sum('debit');
            $credit = (float) $lines()->sum('credit');
            $actual = $account->normal_balance === 'credit' ? $credit - $debit : $debit - $credit;

            $budgeted = $line->budgetedBetween($fromDate, $toDate, (int) $budget->fiscal_year);
            $variance = $actual - $budgeted;

            return [
                'account' => $account,
                'budgeted' => $budgeted,
                'actual' => $actual,
                'variance' => $variance,
                // For revenue, coming in over budget is good news; for
                // expenses it's the opposite — so the color the report
                // shows a variance in depends on which side of the P&L
                // the account sits on, not just its sign.
                'unfavorable' => $account->type === 'revenue' ? $variance < 0 : $variance > 0,
            ];
        })->sortBy(fn ($row) => $row['account']->code)->values();

        $totalBudgeted = (float) $rows->sum('budgeted');
        $totalActual = (float) $rows->sum('actual');
        $filenameSuffix = $isCustomRange ? $fromDate.'-to-'.$toDate : (string) $budget->fiscal_year;

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('budget-vs-actual-'.$filenameSuffix.'.csv',
                [__('Code'), __('Account'), __('Budgeted'), __('Actual'), __('Variance')],
                $rows->map(fn (array $r) => [
                    $r['account']->code, $r['account']->name,
                    number_format($r['budgeted'], 2, '.', ''), number_format($r['actual'], 2, '.', ''), number_format($r['variance'], 2, '.', ''),
                ]));
        }

        if ($request->query('export') === 'pdf') {
            $pdf = app(MpdfRenderer::class)->render('user.budgets.pdf.show', [
                'company' => Auth::user()->company, 'budget' => $budget, 'rows' => $rows,
                'totalBudgeted' => $totalBudgeted, 'totalActual' => $totalActual,
                'fromDate' => $fromDate, 'toDate' => $toDate, 'isCustomRange' => $isCustomRange,
                'template' => Auth::user()->company->defaultTemplateFor('budget_vs_actual'),
            ]);

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="budget-vs-actual-'.$filenameSuffix.'.pdf"']);
        }

        $monthly = $request->query('view') === 'monthly' ? $this->monthlyGrid($budget) : null;

        return view('user.budgets.show', [
            'monthly' => $monthly,
            'budget' => $budget,
            'rows' => $rows,
            'totalBudgeted' => $totalBudgeted,
            'totalActual' => $totalActual,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
            'isCustomRange' => $isCustomRange,
        ]);
    }

    public function edit(Budget $budget)
    {
        return view('user.budgets.form', [
            'budget' => $budget,
            'accounts' => $this->budgetableAccounts(),
            'costCenters' => CostCenter::where('is_active', true)->orderBy('name')->get(),
            'lines' => $budget->lines()->pluck('amount', 'account_id'),
        ]);
    }

    public function update(Request $request, Budget $budget)
    {
        $data = $this->validated($request, $budget);

        DB::transaction(function () use ($budget, $data) {
            $budget->update([
                'cost_center_id' => $data['cost_center_id'] ?? null,
                'name' => $data['name'],
                'fiscal_year' => $data['fiscal_year'],
                'notes' => $data['notes'] ?? null,
            ]);

            // Keep any monthly phasing the user set — the form only edits annual totals.
            $phasing = $budget->lines()->pluck('monthly_amounts', 'account_id')->all();
            $oldTotals = $budget->lines()->pluck('amount', 'account_id')->all();
            $budget->lines()->delete();
            $this->syncLines($budget, $data['lines'] ?? [], $phasing, $oldTotals);
        });

        AuditLog::record('budget.update', $budget, __('Updated budget ":name"', ['name' => $budget->name]));

        return redirect()->route('app.budgets.show', $budget)->with('status', __('Budget updated.'));
    }

    public function activate(Budget $budget)
    {
        $budget->update(['status' => 'active']);

        AuditLog::record('budget.activate', $budget, __('Activated budget ":name"', ['name' => $budget->name]));

        return back()->with('status', __('Budget activated.'));
    }

    /**
     * Starts a new draft budget from an existing one: same scope (company-wide or
     * the same cost center) and the same accounts, for another fiscal year,
     * optionally raised or lowered by a percentage. Month-by-month phasing is
     * scaled to match. Lines on accounts that are no longer active are skipped.
     */
    public function copy(Request $request, Budget $budget)
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'fiscal_year' => [
                'required', 'integer', 'min:2000', 'max:2100',
                Rule::unique('budgets', 'fiscal_year')->where(function ($q) use ($companyId, $budget) {
                    $q->where('company_id', $companyId);
                    $budget->cost_center_id ? $q->where('cost_center_id', $budget->cost_center_id) : $q->whereNull('cost_center_id');
                }),
            ],
            'percent_change' => ['nullable', 'numeric', 'min:-90', 'max:500'],
            'keep_phasing' => ['nullable', 'boolean'],
        ], [
            'fiscal_year.unique' => __('A budget for that year already exists in this scope.'),
        ]);

        $factor = 1 + ((float) ($data['percent_change'] ?? 0)) / 100;
        $activeAccountIds = $this->budgetableAccounts()->pluck('id')->all();
        $skipped = 0;

        $copy = DB::transaction(function () use ($budget, $data, $factor, $activeAccountIds, &$skipped, $request) {
            $copy = Budget::create([
                'created_by' => Auth::id(),
                'cost_center_id' => $budget->cost_center_id,
                'name' => $budget->name.' ('.$data['fiscal_year'].')',
                'fiscal_year' => $data['fiscal_year'],
                'notes' => $budget->notes,
            ]);

            $lines = [];
            $phasing = [];
            $oldTotals = [];

            foreach ($budget->lines as $line) {
                if (! in_array($line->account_id, $activeAccountIds, true)) {
                    $skipped++;

                    continue;
                }

                $lines[$line->account_id] = round((float) $line->amount * $factor, 2);

                if ($request->boolean('keep_phasing', true) && is_array($line->monthly_amounts) && count($line->monthly_amounts) === 12) {
                    $phasing[$line->account_id] = $line->monthly_amounts;
                    $oldTotals[$line->account_id] = (float) $line->amount;
                }
            }

            $this->syncLines($copy, $lines, $phasing, $oldTotals);

            return $copy;
        });

        AuditLog::record('budget.copy', $copy, __('Copied budget ":name" to :year', ['name' => $budget->name, 'year' => $data['fiscal_year']]));

        $message = __('Budget copied as a draft for :year.', ['year' => $data['fiscal_year']]);
        if ($skipped > 0) {
            $message .= ' '.__(':count line(s) on inactive accounts were left out.', ['count' => $skipped]);
        }

        return redirect()->route('app.budgets.show', $copy)->with('status', $message);
    }

    public function destroy(Budget $budget)
    {
        $name = $budget->name;
        $budget->delete();

        AuditLog::record('budget.delete', null, __('Deleted budget ":name"', ['name' => $name]));

        return redirect()->route('app.budgets.index')->with('status', __('Budget deleted.'));
    }

    private function budgetableAccounts()
    {
        return Account::where('company_id', Auth::user()->company_id)
            ->where('is_active', true)
            ->whereIn('type', ['revenue', 'expense'])
            ->orderBy('code')
            ->get();
    }

    private function syncLines(Budget $budget, array $lines, array $phasing = [], array $oldTotals = []): void
    {
        foreach ($lines as $accountId => $amount) {
            if ((float) $amount <= 0) {
                continue;
            }

            $months = $phasing[$accountId] ?? null;
            // Annual total changed: scale the existing phasing so it still adds up.
            if (is_array($months) && count($months) === 12 && (float) ($oldTotals[$accountId] ?? 0) > 0 && abs((float) $amount - (float) $oldTotals[$accountId]) > 0.004) {
                $factor = (float) $amount / (float) $oldTotals[$accountId];
                $months = array_map(fn ($v) => round((float) $v * $factor, 2), $months);
                $months[11] = round((float) $amount - array_sum(array_slice($months, 0, 11)), 2);
            }

            BudgetLine::create([
                'budget_id' => $budget->id,
                'account_id' => $accountId,
                'amount' => $amount,
                'monthly_amounts' => is_array($months) && count($months) === 12 ? $months : null,
            ]);
        }
    }

    public function phasing(Budget $budget)
    {
        return view('user.budgets.phasing', ['budget' => $budget, 'lines' => $budget->lines()->with('account')->get()->sortBy(fn ($l) => $l->account->code)->values()]);
    }

    public function savePhasing(Request $request, Budget $budget)
    {
        $data = $request->validate([
            'months' => ['nullable', 'array'],
            'months.*' => ['nullable', 'array'],
            'months.*.*' => ['nullable', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($budget, $data) {
            foreach ($budget->lines as $line) {
                $row = $data['months'][$line->id] ?? null;
                if (! is_array($row) || count(array_filter($row, fn ($v) => $v !== null && $v !== '')) === 0) {
                    $line->update(['monthly_amounts' => null]); // blank row = back to an even spread
                    continue;
                }

                $months = [];
                for ($m = 1; $m <= 12; $m++) {
                    $months[] = round((float) ($row[$m] ?? 0), 2);
                }

                $total = round(array_sum($months), 2);
                if ($total <= 0) {
                    $line->update(['monthly_amounts' => null]);
                    continue;
                }

                $line->update(['monthly_amounts' => $months, 'amount' => $total]);
            }
        });

        AuditLog::record('budget.phase', $budget, __('Phased budget ":name" by month', ['name' => $budget->name]));

        return redirect()->route('app.budgets.show', ['budget' => $budget, 'view' => 'monthly'])->with('status', __('Monthly phasing saved. Annual totals now equal the sum of the months.'));
    }

    /**
     * Budget vs actual for each month of the fiscal year, per account.
     *
     * @return array<int, array{account: \App\Models\Account, budget: array<int,float>, actual: array<int,float>}>
     */
    private function monthlyGrid(Budget $budget): array
    {
        $year = (int) $budget->fiscal_year;
        $grid = [];

        foreach ($budget->lines()->with('account')->get()->sortBy(fn ($l) => $l->account->code) as $line) {
            $account = $line->account;
            $actual = array_fill(1, 12, 0.0);

            $account->journalEntryLines()->with('journalEntry:id,entry_date')
                ->when($budget->cost_center_id, fn ($q) => $q->where('cost_center_id', $budget->cost_center_id))
                ->whereHas('journalEntry', fn ($q) => $q->whereBetween('entry_date', ["{$year}-01-01", "{$year}-12-31"]))
                ->get(['id', 'journal_entry_id', 'debit', 'credit'])
                ->each(function ($l) use (&$actual, $account) {
                    $m = (int) $l->journalEntry->entry_date->format('n');
                    $actual[$m] += $account->normal_balance === 'credit' ? (float) $l->credit - (float) $l->debit : (float) $l->debit - (float) $l->credit;
                });

            $grid[] = [
                'account' => $account,
                'budget' => collect(range(1, 12))->mapWithKeys(fn ($m) => [$m => $line->monthAmount($m)])->all(),
                'actual' => array_map(fn ($v) => round($v, 2), $actual),
            ];
        }

        return $grid;
    }

    private function validated(Request $request, ?Budget $budget = null): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'cost_center_id' => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->where('company_id', $companyId)],
            'fiscal_year' => [
                'required', 'integer', 'min:2000', 'max:2100',
                // One budget per fiscal year per scope: company-wide, or one per cost center.
                Rule::unique('budgets', 'fiscal_year')->where(function ($q) use ($companyId, $request) {
                    $q->where('company_id', $companyId);
                    $request->filled('cost_center_id') ? $q->where('cost_center_id', $request->input('cost_center_id')) : $q->whereNull('cost_center_id');
                })->ignore($budget?->id),
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['nullable', 'array'],
            'lines.*' => ['nullable', 'numeric', 'min:0'],
        ]);
    }
}
