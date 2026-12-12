<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\IncomeTaxCalculation;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * "Owner is Pakistani (non-Saudi, non-GCC): corporate income tax at 20%
 * of adjusted profit, not zakat" — a company whose ownership is wholly
 * or partly non-Saudi/non-GCC owes this instead of (or alongside) Zakat
 * on that share, and the app had no way to compute or record it at all.
 * An ESTIMATE for internal planning, same caveat as the existing Zakat
 * calculator: not a substitute for the actual return filed with ZATCA.
 * Mirrors ZakatController's own structure throughout.
 */
class IncomeTaxController extends Controller
{
    use ResolvesPerPage;

    public function index(Request $request)
    {
        $calculations = IncomeTaxCalculation::latest('period_end_date')->latest('id')->paginate($this->resolvePerPage($request, 15))->withQueryString();

        return view('user.income-tax.index', compact('calculations'));
    }

    public function create(Request $request)
    {
        $asOf = $request->filled('as_of') ? Carbon::parse($request->query('as_of'))->endOfDay() : now()->endOfDay();
        $profitBeforeTax = $this->profitBeforeTaxAsOf(Auth::user()->company_id, $asOf);

        return view('user.income-tax.create', ['asOf' => $asOf, 'profitBeforeTax' => $profitBeforeTax]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'period_end_date' => ['required', 'date'],
            'non_saudi_ownership_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'disallowed_expenses' => ['nullable', 'numeric'],
            'other_adjustments' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // Never trusted from the request — always recomputed here from the
        // real posted ledger as of the chosen date, the same figure the
        // create form displayed (see ZakatController::store()'s own note).
        $asOf = Carbon::parse($data['period_end_date'])->endOfDay();
        $profitBeforeTax = $this->profitBeforeTaxAsOf(Auth::user()->company_id, $asOf);

        $disallowedExpenses = (float) ($data['disallowed_expenses'] ?? 0);
        $otherAdjustments = (float) ($data['other_adjustments'] ?? 0);
        $ownershipPercent = (float) $data['non_saudi_ownership_percent'];

        $taxableProfit = max(0, $profitBeforeTax + $disallowedExpenses + $otherAdjustments);
        $taxDue = round($taxableProfit * ($ownershipPercent / 100) * IncomeTaxCalculation::RATE, 2);

        $calculation = Auth::user()->company->incomeTaxCalculations()->create([
            'created_by' => Auth::id(),
            'period_end_date' => $data['period_end_date'],
            'profit_before_tax' => $profitBeforeTax,
            'non_saudi_ownership_percent' => $ownershipPercent,
            'disallowed_expenses' => $disallowedExpenses,
            'other_adjustments' => $otherAdjustments,
            'taxable_profit' => $taxableProfit,
            'tax_due' => $taxDue,
            'notes' => $data['notes'] ?? null,
        ]);

        AuditLog::record('income_tax.calculate', $calculation, __('Calculated income tax estimate for period ending :date', ['date' => $calculation->period_end_date->format('Y-m-d')]));

        return redirect()->route('app.income-tax.show', $calculation)->with('status', __('Income tax estimate saved.'));
    }

    public function show(IncomeTaxCalculation $incomeTax)
    {
        return view('user.income-tax.show', ['calculation' => $incomeTax]);
    }

    public function destroy(IncomeTaxCalculation $incomeTax)
    {
        $periodEndDate = $incomeTax->period_end_date->format('Y-m-d');
        $incomeTax->delete();

        AuditLog::record('income_tax.delete', null, __('Deleted income tax estimate for period ending :date', ['date' => $periodEndDate]));

        return redirect()->route('app.income-tax.index')->with('status', __('Income tax estimate deleted.'));
    }

    public function downloadPdf(IncomeTaxCalculation $incomeTax)
    {
        $pdf = Pdf::loadView('user.income-tax.pdf', ['company' => Auth::user()->company, 'calculation' => $incomeTax]);

        return $pdf->download('income-tax-estimate-'.$incomeTax->period_end_date->format('Y-m-d').'.pdf');
    }

    /**
     * Same revenue/expense ledger walk as ZakatController::
     * totalEquityAsOf()'s own net-income component, just returned on its
     * own instead of folded into an equity total.
     */
    private function profitBeforeTaxAsOf(int $companyId, Carbon $asOf): float
    {
        $netIncomeToDate = Account::where('company_id', $companyId)
            ->whereIn('type', ['revenue', 'expense'])
            ->get()
            ->sum(function (Account $account) use ($asOf) {
                $debit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOf->toDateString()))->sum('debit');
                $credit = (float) $account->journalEntryLines()->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOf->toDateString()))->sum('credit');

                return $account->type === 'revenue' ? $credit - $debit : -($debit - $credit);
            });

        return round($netIncomeToDate, 2);
    }
}
