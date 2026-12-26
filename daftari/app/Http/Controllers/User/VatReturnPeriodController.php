<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\VatReturnPeriod;
use App\Models\VatReturnPeriodPayment;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Accounting\VatApportionmentService;
use App\Services\Accounting\VatReturnBoxesService;
use App\Services\MpdfRenderer;
use App\Support\Money;
use App\Support\VatPeriods;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "we have submit vat returns for 2 quarters and third we have paid now
 * so we have already some advance vat ... how to tackle this" — a
 * persisted record per filed VAT period, so an input-VAT credit (input
 * exceeding output — a refundable position, not a loss) is carried
 * forward into the next period instead of being recalculated from
 * scratch with no memory of what came before. This is a bookkeeping aid
 * for preparing the figures — the actual return is still filed on
 * ZATCA's own portal; this just keeps the brought-forward/carried-forward
 * chain straight between quarters.
 *
 * Reworked to pick the period by quarter/month + year (via VatPeriods,
 * driven by Company::vat_filing_frequency) instead of making the user
 * work out raw from/to dates by hand, and to show which periods are
 * filed, due soon, or overdue — "full control" over VAT the way a
 * modern system offers it, not just a bare date-range report.
 */
class VatReturnPeriodController extends Controller
{
    use ResolvesPerPage;

    public function index(Request $request)
    {
        $company = Auth::user()->company;
        $frequency = $company->vat_filing_frequency;

        $periods = VatReturnPeriod::with('creator')->orderByDesc('period_end')->paginate($this->resolvePerPage($request, 12))->withQueryString();

        return view('user.vat-returns.index', [
            'periods' => $periods,
            'frequency' => $frequency,
            'statusRows' => $this->statusRows($company, $frequency),
        ]);
    }

    /**
     * Every period of this year and last year, each tagged against
     * what's actually on file — the "which quarters have I filed"
     * overview a bare list of recorded periods can't show, since it
     * only ever shows what's already there, never what's missing.
     * Bounded to two years so this never grows unbounded for an
     * old company — nothing before that is "due" in any meaningful
     * sense any more.
     */
    private function statusRows($company, string $frequency)
    {
        $now = now();
        $recorded = VatReturnPeriod::where('company_id', $company->id)->get();
        $booksStartDate = $company->books_start_date;

        $periods = collect(VatPeriods::periodsForYear($frequency, $now->year - 1))
            ->concat(VatPeriods::periodsForYear($frequency, $now->year));

        return $periods->map(function (array $period) use ($recorded, $now) {
            $match = $recorded->first(fn ($r) => $r->period_start->isSameDay($period['start']) && $r->period_end->isSameDay($period['end']));

            $status = match (true) {
                $match !== null => 'filed',
                VatPeriods::isOverdue($period, $now) => 'overdue',
                VatPeriods::dueInDays($period, $now) <= 15 && $period['start']->lte($now) => 'due_soon',
                $period['start']->gt($now) => 'upcoming',
                default => 'overdue',
            };

            return $period + ['status' => $status, 'recorded' => $match];
        })
            // Upcoming periods more than one step ahead are just noise —
            // nobody needs to see next year's Q4 sitting in this list.
            ->reject(fn ($row) => $row['status'] === 'upcoming' && $row['start']->gt($now->copy()->addDays(45)))
            // "my company financial year starts from 01 January 2026 but
            // on recording vat it shows me 2025 return overdue" — a
            // period this company's own books never reached can't be
            // "overdue" (or filed, or due soon); it's simply not this
            // company's period at all, so it's left out entirely rather
            // than shown with a status that doesn't apply to it.
            ->reject(fn ($row) => $booksStartDate && $row['end']->lt($booksStartDate))
            ->sortByDesc(fn ($row) => $row['start']->timestamp)
            ->values();
    }

    public function create(Request $request)
    {
        $company = Auth::user()->company;
        $frequency = $company->vat_filing_frequency;

        if ($request->query('custom') === '1') {
            $periodStart = $request->filled('period_start') ? Carbon::parse($request->query('period_start')) : $this->suggestedNextStart($company->id, $frequency);
            $periodEnd = $request->filled('period_end') ? Carbon::parse($request->query('period_end')) : $periodStart->copy()->addMonths($frequency === 'monthly' ? 1 : 3)->subDay();
            $selectedPeriod = null;
        } else {
            $year = (int) $request->query('year', 0) ?: null;
            $index = $request->query('index') !== null ? (int) $request->query('index') : null;

            if ($year && $index) {
                $all = VatPeriods::periodsForYear($frequency, $year);
                $selectedPeriod = $all[$index - 1] ?? null;
            } else {
                $selectedPeriod = null;
            }

            if (! $selectedPeriod) {
                $selectedPeriod = VatPeriods::periodAfter($frequency, $this->suggestedNextStart($company->id, $frequency)->copy()->subDay());
            }

            $periodStart = $selectedPeriod['start']->copy();
            $periodEnd = $selectedPeriod['end']->copy();
        }

        $summary = $this->summarize($company, $periodStart, $periodEnd->copy()->endOfDay());
        $priorPeriod = VatReturnPeriod::latestBefore($company->id, $periodStart);

        // A couple of years either side of today is plenty to pick from
        // — nobody is filing a period from 5 years ago through this
        // wizard; that edge case is exactly what "Custom range" is for.
        $selectableYears = [now()->year - 1, now()->year, now()->year + 1];

        return view('user.vat-returns.create', [
            'frequency' => $frequency,
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'selectedPeriod' => $selectedPeriod,
            'selectableYears' => $selectableYears,
            'periodsByYear' => collect($selectableYears)->mapWithKeys(fn ($y) => [$y => VatPeriods::periodsForYear($frequency, $y)]),
            'summary' => $summary,
            'creditBroughtForward' => $priorPeriod?->credit_carried_forward ?? 0.0,
            'cashCreditAvailable' => $priorPeriod?->cash_credit_carried_forward ?? 0.0,
            'priorPeriod' => $priorPeriod,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'credit_brought_forward' => ['required', 'numeric', 'min:0'],
            'cash_credit_available' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lock_books' => ['nullable', 'boolean'],
        ]);

        $company = Auth::user()->company;
        $periodStart = Carbon::parse($data['period_start']);
        $periodEnd = Carbon::parse($data['period_end'])->endOfDay();

        // Every tax figure is always recomputed here from the real
        // posted records for this exact date range — never trusted from
        // the request — the same reasoning as ZakatController::store():
        // a user could otherwise submit any number for the base the
        // payable/carried-forward figures are built on. Only
        // credit_brought_forward and cash_credit_available are genuine
        // user input, since periods filed before this feature existed
        // have no prior record to pull them from automatically.
        $summary = $this->summarize($company, $periodStart, $periodEnd);
        $creditBroughtForward = (float) $data['credit_brought_forward'];

        $netBeforeCarryForward = $summary['outputTax'] - $summary['netRecoverableInputTax'];
        $netPosition = $netBeforeCarryForward - $creditBroughtForward;
        $grossPayable = max(0, $netPosition);
        $creditCarriedForward = max(0, -$netPosition);

        // A prior period's SADAD overpayment (see recordSadadPayment())
        // reduces what's actually owed here dollar for dollar — it never
        // touches net_recoverable_input_tax/credit_brought_forward above,
        // since it never posted to the VAT_INPUT account at all; it's
        // real cash already sitting as a debit in VAT_OUTPUT from last
        // period's own payment entry, which this simply stops the user
        // from being asked to pay twice.
        $cashCreditAvailable = (float) ($data['cash_credit_available'] ?? 0);
        $amountPayable = round(max(0, $grossPayable - $cashCreditAvailable), 2);
        $cashCreditCarriedForward = round(max(0, $cashCreditAvailable - $grossPayable), 2);

        $period = $company->vatReturnPeriods()->create([
            'created_by' => Auth::id(),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'output_tax' => $summary['outputTax'],
            'input_tax_purchases' => $summary['inputTaxPurchases'],
            'expense_tax' => $summary['expenseTax'],
            'import_vat' => $summary['importVat'],
            'reverse_charge_vat' => $summary['reverseChargeVat'],
            'boxes' => $summary['boxes'],
            'net_recoverable_input_tax' => $summary['netRecoverableInputTax'],
            'credit_brought_forward' => $creditBroughtForward,
            'amount_payable' => $amountPayable,
            'credit_carried_forward' => $creditCarriedForward,
            'cash_credit_brought_forward' => $cashCreditAvailable,
            'cash_credit_carried_forward' => $cashCreditCarriedForward,
            'notes' => $data['notes'] ?? null,
        ]);

        AuditLog::record('vat_return_period.record', $period, __('Recorded VAT return period :from to :to', ['from' => $period->period_start->format('Y-m-d'), 'to' => $period->period_end->format('Y-m-d')]));

        $status = __('VAT return period recorded.');

        // Offered at filing time: close the books through the period end so
        // nothing can be dated inside what was just submitted. Only someone
        // who may change the lock date, and never backwards.
        if ($request->boolean('lock_books') && Auth::user()->hasPermission('settings')
            && (! $company->accounting_lock_date || $company->accounting_lock_date->lt($periodEnd->copy()->startOfDay()))) {
            $company->update(['accounting_lock_date' => $periodEnd->toDateString()]);
            AuditLog::record('vat_return_period.lock_books', $period, __('Locked the books through :date when filing the VAT return', ['date' => $periodEnd->format('Y-m-d')]));
            $status .= ' '.__('The books are now locked through :date.', ['date' => $periodEnd->format('Y-m-d')]);
        }

        return redirect()->route('app.reports.vat-returns.show', $period)->with('status', $status);
    }

    public function show(VatReturnPeriod $vatReturn)
    {
        return view('user.vat-returns.show', [
            'period' => $vatReturn,
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'linkableEntries' => $this->linkableManualPaymentEntries($vatReturn->company_id),
        ]);
    }

    /**
     * "i have already recorded manual entry for vat that i have paid
     * from bank how can i link it" — every manual journal entry
     * (source_type 'manual') that debits VAT_OUTPUT and credits a
     * specific bank account's own ledger line looks exactly like a
     * SADAD payment someone recorded by hand before finding this page,
     * or instead of it. Offered here so it can be claimed as a
     * period's own tracked payment instead of needing to be reversed
     * and re-entered through the form.
     */
    private function linkableManualPaymentEntries(int $companyId)
    {
        $vatOutput = AccountMapping::resolve($companyId, 'VAT_OUTPUT');

        if (! $vatOutput) {
            return collect();
        }

        $bankAccountsByGlAccount = BankAccount::where('company_id', $companyId)->whereNotNull('account_id')->get()->keyBy('account_id');

        if ($bankAccountsByGlAccount->isEmpty()) {
            return collect();
        }

        return JournalEntry::where('company_id', $companyId)
            ->where('source_type', 'manual')
            ->with('lines')
            ->get()
            ->map(function (JournalEntry $entry) use ($vatOutput, $bankAccountsByGlAccount) {
                $debitLine = $entry->lines->first(fn ($l) => (int) $l->account_id === $vatOutput->id && (float) $l->debit > 0);
                $creditLine = $debitLine ? $entry->lines->first(fn ($l) => $bankAccountsByGlAccount->has($l->account_id) && (float) $l->credit > 0) : null;

                if (! $debitLine || ! $creditLine) {
                    return null;
                }

                return (object) [
                    'entry' => $entry,
                    'amount' => (float) $debitLine->debit,
                    'bank_account' => $bankAccountsByGlAccount->get($creditLine->account_id),
                ];
            })
            ->filter()
            ->sortByDesc(fn ($row) => $row->entry->entry_date)
            ->values();
    }

    /**
     * Claims an existing manual entry as this period's own SADAD
     * payment — never posts a second payment entry; the debit to
     * VAT_OUTPUT already sitting in that entry is this payment's entry.
     * Overpayment (the linked entry's amount exceeds what's still due)
     * is handled exactly like recordSadadPayment() above: the excess is
     * added onto cash_credit_carried_forward rather than rejected.
     */
    public function linkPayment(Request $request, VatReturnPeriod $vatReturn, LedgerPostingService $ledger)
    {
        $data = $request->validate([
            'journal_entry_id' => ['required', Rule::exists('journal_entries', 'id')->where('company_id', $vatReturn->company_id)->where('source_type', 'manual')],
        ]);

        $remaining = $vatReturn->remainingBalance();

        if ($remaining <= 0.004) {
            return back()->withErrors(['journal_entry_id' => __('This period has nothing left to pay.')]);
        }

        $candidates = $this->linkableManualPaymentEntries($vatReturn->company_id);
        $candidate = $candidates->first(fn ($row) => $row->entry->id === (int) $data['journal_entry_id']);

        if (! $candidate) {
            return back()->withErrors(['journal_entry_id' => __('This entry no longer looks like a VAT payment — it may have changed since the page loaded.')]);
        }

        $overpaid = round($candidate->amount - $remaining, 2);

        DB::transaction(function () use ($vatReturn, $candidate, $overpaid, $ledger) {
            if (! JournalEntry::where('company_id', $vatReturn->company_id)->where('source_type', 'vat_return_netting')->where('source_id', $vatReturn->id)->exists()) {
                $ledger->postVatReturnNetting($vatReturn);
            }

            $payment = $vatReturn->payments()->create([
                'bank_account_id' => $candidate->bank_account->id,
                'created_by' => Auth::id(),
                'amount' => $candidate->amount,
                'paid_at' => $candidate->entry->entry_date,
                'reference' => null,
            ]);

            // Re-parents the existing entry as this payment's own GL
            // posting instead of creating a new one — the netting entry
            // just above is the only new posting this ever makes.
            $candidate->entry->update(['source_type' => 'vat_return_payment', 'source_id' => $payment->id]);

            if ($overpaid > 0.004) {
                $vatReturn->increment('cash_credit_carried_forward', $overpaid);
            }
        });

        AuditLog::record('vat_return_period.sadad_payment', $vatReturn, __('Linked manual entry :number as a SADAD payment of :amount for VAT return :from to :to', [
            'number' => $candidate->entry->entry_number, 'amount' => $candidate->amount,
            'from' => $vatReturn->period_start->format('Y-m-d'), 'to' => $vatReturn->period_end->format('Y-m-d'),
        ]));

        $status = $overpaid > 0.004
            ? __('Linked. Overpaid by :overpaid — carried forward as a credit toward your next VAT return.', ['overpaid' => Money::format($overpaid)])
            : __('Linked. Remaining balance: :amount.', ['amount' => Money::format($vatReturn->fresh()->remainingBalance())]);

        return back()->with('status', $status);
    }

    public function pdf(VatReturnPeriod $vatReturn, MpdfRenderer $renderer)
    {
        $company = Auth::user()->company;

        $pdf = $renderer->render('user.reports.pdf.vat-return-period', [
            'company' => $company,
            'period' => $vatReturn,
            'template' => $company->defaultTemplateFor('vat_return_filing'),
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="vat-return-'.$vatReturn->period_start->format('Y-m-d').'-to-'.$vatReturn->period_end->format('Y-m-d').'.pdf"',
        ]);
    }

    public function destroy(VatReturnPeriod $vatReturn)
    {
        $vatReturn->delete();

        return redirect()->route('app.reports.vat-returns.index')->with('status', __('VAT return period deleted.'));
    }

    /**
     * "Add a 'Record SADAD Payment' button. It must generate the Netting
     * Journal Entry (Debit VAT Output / Credit VAT Input) and the
     * Payment Entry (Debit VAT Output / Credit Bank), and show the
     * remaining balance" — the netting only ever happens once per
     * period (guarded below, same idempotency pattern as
     * BankAccountController::transferGlOpeningBalance()); a payment can
     * be split across more than one SADAD transaction, each one posting
     * its own payment entry.
     *
     * "now net payable is coming 2925.59 but we have 3113.41... what
     * other software doing this type?" — a real SADAD transfer can come
     * in higher than this period's own calculated figure (purchase
     * invoices not yet entered when it was filed, a rounding difference,
     * ...). The amount is no longer capped at the remaining balance;
     * whatever's paid beyond it is added onto cash_credit_carried_forward
     * rather than rejected or left for a manual journal entry to patch
     * up — see VatReturnPeriod::overpaidAmount() and this controller's
     * store(), which applies it to the next period's amount_payable.
     */
    public function recordSadadPayment(Request $request, VatReturnPeriod $vatReturn, LedgerPostingService $ledger)
    {
        $remaining = $vatReturn->remainingBalance();

        if ($remaining <= 0.004) {
            return back()->withErrors(['amount' => __('This period has nothing left to pay.')]);
        }

        $companyId = $vatReturn->company_id;
        $data = $request->validate([
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'paid_at' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);

        $overpaid = round($data['amount'] - $remaining, 2);

        DB::transaction(function () use ($vatReturn, $data, $ledger, $overpaid) {
            if (! JournalEntry::where('company_id', $vatReturn->company_id)->where('source_type', 'vat_return_netting')->where('source_id', $vatReturn->id)->exists()) {
                $ledger->postVatReturnNetting($vatReturn);
            }

            $payment = $vatReturn->payments()->create([
                'bank_account_id' => $data['bank_account_id'],
                'created_by' => Auth::id(),
                'amount' => $data['amount'],
                'overpaid_amount' => max(0, $overpaid),
                'paid_at' => $data['paid_at'],
                'reference' => $data['reference'] ?? null,
            ]);

            $ledger->postVatReturnSadadPayment($payment);

            if ($overpaid > 0.004) {
                $vatReturn->increment('cash_credit_carried_forward', $overpaid);
            }
        });

        AuditLog::record('vat_return_period.sadad_payment', $vatReturn, __('Recorded a SADAD payment of :amount for VAT return :from to :to', [
            'amount' => $data['amount'], 'from' => $vatReturn->period_start->format('Y-m-d'), 'to' => $vatReturn->period_end->format('Y-m-d'),
        ]));

        $status = $overpaid > 0.004
            ? __('SADAD payment recorded. Overpaid by :overpaid — carried forward as a credit toward your next VAT return.', ['overpaid' => Money::format($overpaid)])
            : __('SADAD payment recorded. Remaining balance: :amount.', ['amount' => Money::format($vatReturn->fresh()->remainingBalance())]);

        return back()->with('status', $status);
    }

    /**
     * External accounts review finding (EX-08/EX-09): a SADAD payment
     * recorded with the wrong date or amount had no way to be corrected
     * on its own — only deleting (and rebuilding) the whole VAT return
     * period. Restricted to the most recent payment on the period: this
     * same controller's recordSadadPayment() already refuses to record
     * a new payment once remainingBalance() reaches zero, so payments
     * on a period are always created in a strictly increasing order —
     * undoing the latest one is always safe, undoing an earlier one
     * while a later one still exists never happens in practice.
     */
    public function destroyPayment(VatReturnPeriod $vatReturn, VatReturnPeriodPayment $payment, LedgerPostingService $ledger)
    {
        abort_unless($payment->vat_return_period_id === $vatReturn->id, 404);

        if ($payment->id !== $vatReturn->payments()->max('id')) {
            return back()->withErrors(['payment' => __('Only the most recent payment on this period can be removed — delete payments in reverse order.')]);
        }

        DB::transaction(function () use ($vatReturn, $payment, $ledger) {
            $ledger->deletePosting($vatReturn->company, 'vat_return_payment', $payment->id);

            if ($payment->overpaid_amount > 0) {
                $vatReturn->decrement('cash_credit_carried_forward', $payment->overpaid_amount);
            }

            $payment->delete();
        });

        AuditLog::record('vat_return_period.sadad_payment_delete', $vatReturn, __('Removed a SADAD payment of :amount dated :date for VAT return :from to :to', [
            'amount' => Money::format($payment->amount), 'date' => $payment->paid_at->toDateString(),
            'from' => $vatReturn->period_start->format('Y-m-d'), 'to' => $vatReturn->period_end->format('Y-m-d'),
        ]));

        return back()->with('status', __('Payment removed — you can now record it again with the correct date, amount, or bank account.'));
    }

    /**
     * The day after the latest filed period's end, or today's period
     * start if nothing has been filed yet — a reasonable default so the
     * create form opens already pointed at "whatever comes next" instead
     * of an arbitrary blank range.
     */
    private function suggestedNextStart(int $companyId, string $frequency): Carbon
    {
        $latest = VatReturnPeriod::where('company_id', $companyId)->orderByDesc('period_end')->first();

        return $latest ? $latest->period_end->copy()->addDay() : VatPeriods::periodContaining($frequency, now())['start']->copy();
    }

    private function summarize($company, Carbon $periodStart, Carbon $periodEnd): array
    {
        $salesRows = Invoice::where('company_id', $company->id)
            ->whereBetween('issue_date', [$periodStart, $periodEnd])
            ->issued()
            ->get();

        $purchaseRows = Bill::where('company_id', $company->id)
            ->whereBetween('bill_date', [$periodStart, $periodEnd])
            ->finalized()
            ->get();

        $expenseRows = Expense::where('company_id', $company->id)
            ->whereBetween('expense_date', [$periodStart, $periodEnd])
            ->counted()
            ->get();

        // subtotal/vat_total are stored in each invoice's/bill's own
        // currency — see Invoice::baseCurrencyVatTotal()'s own comment
        // for why this goes through it rather than the raw attribute
        // (this is the persisted VAT Return filing figure, so a
        // foreign-currency document silently blended in here would
        // misstate the actual tax owed, not just a report display).
        $boxes = app(VatReturnBoxesService::class)->calculate($company, $periodStart, $periodEnd);
        $totals = $boxes['totals'];

        $outputTax = round((float) $salesRows->sum(fn (Invoice $i) => $i->baseCurrencyVatTotal()) - $totals['credit_note_vat'] + $totals['debit_note_vat'] + $totals['reverse_charge_vat'], 2);
        $inputTaxPurchases = round((float) $purchaseRows->sum(fn (Bill $b) => $b->baseCurrencyVatTotal()) + $totals['import_vat'] + $totals['reverse_charge_vat'], 2);
        $expenseTax = (float) $expenseRows->sum('vat_amount');

        $apportionment = app(VatApportionmentService::class)->calculate($company, $salesRows, $inputTaxPurchases + $expenseTax);

        return [
            'outputTax' => $outputTax,
            'inputTaxPurchases' => $inputTaxPurchases,
            'expenseTax' => $expenseTax,
            'netRecoverableInputTax' => $apportionment['netRecoverableInputTax'],
            'importVat' => $totals['import_vat'],
            'reverseChargeVat' => $totals['reverse_charge_vat'],
            'boxes' => $boxes,
        ] + $apportionment;
    }
}
