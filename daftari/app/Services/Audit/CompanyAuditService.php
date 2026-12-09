<?php

namespace App\Services\Audit;

use App\Models\Account;
use App\Models\AdvanceCreditApplication;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Expense;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PrepaymentInvoice;
use App\Models\PrepaymentInvoiceApplication;
use App\Models\VatReturnPeriod;
use App\Services\Reports\FinancialReportService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Backs the "Company Audit" dashboard (User\CompanyAuditController) — a
 * self-service compliance/reconciliation view meant to let an owner (or
 * an outside auditor/ZATCA reviewer they hand access to) see, without
 * an accountant walking them through it, whether a fiscal year's books
 * are internally consistent and ZATCA-complete for that period.
 *
 * Every check here is a *consistency* check against data this app itself
 * already generated (the ledger, ZATCA sync logs, the company profile) —
 * it can't verify the numbers are correct against reality, only that
 * nothing looks structurally wrong (unbalanced entries, invoices that
 * never made it to the ledger or to ZATCA, a profile ZATCA would reject).
 * That's the same class of check a bookkeeper does before handing books
 * to an auditor, made automatic.
 */
class CompanyAuditService
{
    public function __construct(private readonly FinancialReportService $reports) {}

    /**
     * @return array{overall_status: string, sections: array<int, array{key: string, label: string, status: string, summary: string, items: Collection}>, closing_checklist: Collection, transactions: Collection, transaction_totals: array{debit: float, credit: float}}
     */
    public function run(Company $company, Carbon $from, Carbon $to): array
    {
        $sections = array_values(array_filter([
            $this->booksBalanceSection($company, $from, $to),
            $this->ledgerPostingSection($company, $from, $to),
            $this->negativeBalancesSection($company, $from, $to),
            $this->bankReconciliationSection($company, $from, $to),
            $this->expenseSpikeSection($company, $from, $to),
            $this->vatReconciliationSection($company, $from, $to),
            $this->zatcaComplianceSection($company, $from, $to),
            $this->companyProfileSection($company),
        ]));

        $closingChecklist = $this->closingChecklist($company, $from, $to);

        $overallStatus = 'ok';
        foreach ($sections as $section) {
            if ($section['status'] === 'critical') {
                $overallStatus = 'critical';
                break;
            }
            if ($section['status'] === 'warning') {
                $overallStatus = 'warning';
            }
        }

        // Deliberately left out of $overallStatus: the sections above are
        // "something looks structurally wrong," which is what that
        // ok/warning/critical banner is for; the closing checklist is
        // "did you do this routine task yet" — a to-do an owner works
        // through over the course of a period, not a mistake to flag the
        // whole audit as not-ready over.
        $transactions = $this->transactions($company, $from, $to);

        return [
            'overall_status' => $overallStatus,
            'sections' => $sections,
            'closing_checklist' => $closingChecklist,
            'transactions' => $transactions,
            'transaction_totals' => [
                'debit' => round((float) $transactions->sum(fn (JournalEntry $e) => $e->totalDebit()), 2),
                'credit' => round((float) $transactions->sum(fn (JournalEntry $e) => $e->totalCredit()), 2),
            ],
        ];
    }

    /**
     * The full, line-level transaction register for the period — every
     * journal entry (and therefore every invoice, bill, payment, expense,
     * credit/debit note, and manual adjustment that was actually posted)
     * with its debit/credit lines and the GL account each line hit. This
     * is what makes the audit PDF a real detail report instead of just a
     * pass/fail checklist: an outside auditor or ZATCA reviewer can trace
     * every transaction in the period without opening the app.
     */
    private function transactions(Company $company, Carbon $from, Carbon $to): Collection
    {
        return JournalEntry::where('company_id', $company->id)
            ->whereBetween('entry_date', [$from, $to])
            ->with(['lines.account', 'creator'])
            ->orderBy('entry_date')
            ->orderBy('entry_number')
            ->get()
            ->map(function (JournalEntry $entry) {
                $entry->source_label = $entry->source_type
                    ? Str::headline($entry->source_type)
                    : __('Manual');
                $entry->source_url = $this->sourceUrl($entry);

                return $entry;
            });
    }

    private function sourceUrl(JournalEntry $entry): ?string
    {
        if (! $entry->source_type || ! $entry->source_id) {
            return null;
        }

        $routes = [
            'invoice' => 'app.invoices.show',
            'bill' => 'app.bills.show',
            'expense' => 'app.expenses.edit',
            'credit_note' => 'app.credit-notes.show',
            'debit_note' => 'app.debit-notes.show',
        ];

        if (! isset($routes[$entry->source_type]) || ! Route::has($routes[$entry->source_type])) {
            return null;
        }

        try {
            return route($routes[$entry->source_type], $entry->source_id);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Every journal entry this app posts is built and saved inside one DB
     * transaction with debit/credit lines that must already sum equal
     * (LedgerPostingService::post() throws on an unbalanced entry before
     * it ever reaches the database) — so this should always pass. It's
     * still worth stating explicitly: it's the one line item a non
     * -accountant actually needs to hear in plain language ("yes, your
     * books balance"), and it would catch a corrupted row from outside
     * this app (a direct DB edit, a botched restore) that nothing else
     * here checks for.
     */
    private function booksBalanceSection(Company $company, Carbon $from, Carbon $to): array
    {
        $trialBalance = $this->reports->trialBalance($company, $from, $to);
        $totalDebit = round((float) $trialBalance->sum('debit'), 2);
        $totalCredit = round((float) $trialBalance->sum('credit'), 2);
        $balanced = abs($totalDebit - $totalCredit) < 0.01;

        return [
            'key' => 'books_balance',
            'label' => __('Books balance'),
            'status' => $balanced ? 'ok' : 'critical',
            'summary' => $balanced
                ? __('Total debits and credits match for this period.')
                : __('Total debits (:debit) do not match total credits (:credit) for this period.', ['debit' => number_format($totalDebit, 2), 'credit' => number_format($totalCredit, 2)]),
            'items' => collect(),
        ];
    }

    /**
     * Every document type below moves into its "posted" status
     * (Invoice: sent/paid/partially_paid, Bill: posted, Expense: approved,
     * CreditNote/DebitNote: issued) and calls the matching
     * LedgerPostingService::post*() method inside the same DB transaction
     * — so a posted-status document with no journal entry means something
     * broke that atomicity from outside the normal flow (a failed
     * migration, a direct DB edit), not a business situation a user
     * caused. Real, actionable finding if it ever fires.
     */
    private function ledgerPostingSection(Company $company, Carbon $from, Carbon $to): array
    {
        $postedSourceIds = fn (string $sourceType) => JournalEntry::where('company_id', $company->id)
            ->where('source_type', $sourceType)
            ->whereBetween('entry_date', [$from, $to])
            ->pluck('source_id');

        $missing = collect();

        Invoice::where('company_id', $company->id)
            ->whereIn('status', ['sent', 'paid', 'partially_paid'])
            ->whereBetween('issue_date', [$from, $to])
            ->whereNotIn('id', $postedSourceIds('invoice'))
            ->get()
            ->each(fn (Invoice $invoice) => $missing->push([
                'label' => __('Invoice :number', ['number' => $invoice->invoice_number]),
                'url' => route('app.invoices.show', $invoice),
                'source_type' => 'invoice',
                'source_id' => $invoice->id,
            ]));

        Bill::where('company_id', $company->id)
            ->where('status', 'posted')
            ->whereBetween('bill_date', [$from, $to])
            ->whereNotIn('id', $postedSourceIds('bill'))
            ->get()
            ->each(fn (Bill $bill) => $missing->push([
                'label' => __('Bill :number', ['number' => $bill->bill_number]),
                'url' => route('app.bills.show', $bill),
                'source_type' => 'bill',
                'source_id' => $bill->id,
            ]));

        Expense::where('company_id', $company->id)
            ->where('status', 'approved')
            ->whereBetween('expense_date', [$from, $to])
            ->whereNotIn('id', $postedSourceIds('expense'))
            ->get()
            ->each(fn (Expense $expense) => $missing->push([
                'label' => __('Expense: :description', ['description' => $expense->description]),
                'url' => route('app.expenses.edit', $expense),
                'source_type' => 'expense',
                'source_id' => $expense->id,
            ]));

        CreditNote::where('company_id', $company->id)
            ->where('status', 'issued')
            ->whereBetween('issue_date', [$from, $to])
            ->whereNotIn('id', $postedSourceIds('credit_note'))
            ->get()
            ->each(fn (CreditNote $creditNote) => $missing->push([
                'label' => __('Credit note :number', ['number' => $creditNote->credit_note_number]),
                'url' => route('app.credit-notes.show', $creditNote),
                'source_type' => 'credit_note',
                'source_id' => $creditNote->id,
            ]));

        DebitNote::where('company_id', $company->id)
            ->where('status', 'issued')
            ->whereBetween('issue_date', [$from, $to])
            ->whereNotIn('id', $postedSourceIds('debit_note'))
            ->get()
            ->each(fn (DebitNote $debitNote) => $missing->push([
                'label' => __('Debit note :number', ['number' => $debitNote->debit_note_number]),
                'url' => route('app.debit-notes.show', $debitNote),
                'source_type' => 'debit_note',
                'source_id' => $debitNote->id,
            ]));

        return [
            'key' => 'ledger_posting',
            'label' => __('Ledger posting integrity'),
            'status' => $missing->isEmpty() ? 'ok' : 'critical',
            'summary' => $missing->isEmpty()
                ? __('Every posted document in this period has a matching ledger entry.')
                : __(':count document(s) are marked posted but have no matching ledger entry — this needs technical investigation.', ['count' => $missing->count()]),
            'items' => $missing,
        ];
    }

    /**
     * "Flag any Cash/Bank account that goes below zero" / "Flag any asset
     * account with a negative balance (cash, inventory)" — a healthy
     * asset account carries a balance on its own normal_balance side
     * (accountBalanceAsOf() returns a positive 'balance' when it does);
     * a negative one here means the account has actually flipped onto
     * its abnormal side (an overdrawn bank account, inventory gone
     * negative from a stock issue posted before its receipt, and so
     * on) — never correct by itself, always either a real cash problem
     * or a posting made in the wrong order or amount.
     *
     * Also checks the mirror image on the income side: "any income
     * account with a debit balance" — an ordinary revenue account only
     * ever carries a credit balance; one sitting in debit (excluding a
     * deliberate contra-revenue account like Sales Returns/Discounts,
     * which is SUPPOSED to be debit-normal — see Account::is_contra)
     * means more was reversed or refunded against it than was ever
     * earned in this period.
     */
    private function negativeBalancesSection(Company $company, Carbon $from, Carbon $to): array
    {
        $negativeAssets = $this->reports->balanceSheet($company, $to)['assets']
            ->filter(fn (array $row) => $row['account'] && $row['balance'] < -0.005)
            ->map(fn (array $row) => [
                'label' => __(':account is overdrawn (:balance)', ['account' => $row['account']->label(), 'balance' => number_format($row['balance'], 2)]),
                'url' => route('app.ledger.index', ['account_id' => $row['account']->id]),
            ]);

        $debitRevenue = $this->reports->incomeStatement($company, $from, $to)['revenueLines']
            ->filter(fn (array $row) => ! $row['account']->is_contra && $row['amount'] < -0.005)
            ->map(fn (array $row) => [
                'label' => __(':account carries a debit balance (:amount) for this period', ['account' => $row['account']->label(), 'amount' => number_format($row['amount'], 2)]),
                'url' => route('app.ledger.index', ['account_id' => $row['account']->id]),
            ]);

        $items = $negativeAssets->merge($debitRevenue)->values();

        return [
            'key' => 'negative_balances',
            'label' => __('Negative or abnormal account balances'),
            'status' => $items->isEmpty() ? 'ok' : 'critical',
            'summary' => $items->isEmpty()
                ? __('No asset account is overdrawn and no revenue account carries an abnormal debit balance.')
                : __(':count account(s) are sitting on the wrong side of their normal balance.', ['count' => $items->count()]),
            'items' => $items,
        ];
    }

    /**
     * For every bank reconciliation completed in the period, the real
     * bank statement balance it was reconciled to vs. this account's own
     * book balance (GL) as of that same statement date — the same
     * "difference" FinancialReportService::bankReconciliationSummary()
     * already computes for the on-demand Bank Reconciliation Summary
     * report, surfaced here so a real difference (bank fees never
     * recorded, a voucher posted to the wrong account, a duplicate entry)
     * doesn't sit unnoticed until someone happens to open that report.
     */
    private function bankReconciliationSection(Company $company, Carbon $from, Carbon $to): array
    {
        $items = $this->reports->bankReconciliationSummary($company, $from, $to)
            ->filter(fn (array $row) => abs($row['difference']) > 0.01)
            ->map(fn (array $row) => [
                'label' => __(':account — statement :statement vs. book :book (difference :diff) as of :date', [
                    'account' => $row['bankAccount']?->account?->label() ?? __('Unknown account'),
                    'statement' => number_format($row['statementBalance'], 2),
                    'book' => number_format($row['bookBalance'], 2),
                    'diff' => number_format($row['difference'], 2),
                    'date' => $row['reconciliation']->statement_date->format('Y-m-d'),
                ]),
                'url' => route('app.bank-reconciliations.show', $row['reconciliation']),
            ])
            ->values();

        return [
            'key' => 'bank_reconciliation',
            'label' => __('Bank reconciliation differences'),
            'status' => $items->isEmpty() ? 'ok' : 'warning',
            'summary' => $items->isEmpty()
                ? __('Every bank reconciliation in this period agrees with the book balance.')
                : __(':count bank reconciliation(s) in this period show a difference between the statement and the book balance.', ['count' => $items->count()]),
            'items' => $items,
        ];
    }

    /**
     * "flag expenses that are 300% higher than the 3-month average for
     * that supplier" — for each vendor with at least one expense before
     * this period (so there's an actual baseline to compare against — a
     * brand-new vendor's very first expense has nothing to be "unusually
     * high" relative to yet), flags any expense in the selected period
     * that is more than 300% higher (4x) than that vendor's own average
     * approved-expense amount over the 3 months immediately before the
     * period started. Expense::vendor_name is free text, not a Supplier
     * link, so vendors are grouped by that name (trimmed, case
     * -insensitive) — the same identifier the Expense form itself asks
     * for.
     */
    private function expenseSpikeSection(Company $company, Carbon $from, Carbon $to): array
    {
        $vendorKey = fn (Expense $expense) => mb_strtolower(trim($expense->vendor_name));

        $baselineAverages = Expense::where('company_id', $company->id)
            ->where('status', 'approved')
            ->whereNotNull('vendor_name')
            ->where('vendor_name', '!=', '')
            ->whereBetween('expense_date', [$from->copy()->subMonths(3), $from->copy()->subDay()])
            ->get()
            ->groupBy($vendorKey)
            ->map(fn (Collection $group) => (float) $group->avg('gross_amount'));

        $flagged = Expense::where('company_id', $company->id)
            ->where('status', 'approved')
            ->whereNotNull('vendor_name')
            ->where('vendor_name', '!=', '')
            ->whereBetween('expense_date', [$from, $to])
            ->get()
            ->map(function (Expense $expense) use ($vendorKey, $baselineAverages) {
                $expense->audit_baseline = $baselineAverages->get($vendorKey($expense));

                return $expense;
            })
            ->filter(fn (Expense $expense) => $expense->audit_baseline > 0.005 && (float) $expense->gross_amount > $expense->audit_baseline * 4)
            ->map(fn (Expense $expense) => [
                'label' => __(':vendor — :amount is :times times its 3-month average of :baseline', [
                    'vendor' => $expense->vendor_name,
                    'amount' => number_format((float) $expense->gross_amount, 2),
                    'times' => number_format((float) $expense->gross_amount / $expense->audit_baseline, 1),
                    'baseline' => number_format($expense->audit_baseline, 2),
                ]),
                'url' => route('app.expenses.edit', $expense),
            ])
            ->values();

        return [
            'key' => 'expense_spikes',
            'label' => __('Unusually large expenses'),
            'status' => $flagged->isEmpty() ? 'ok' : 'warning',
            'summary' => $flagged->isEmpty()
                ? __('No expense in this period is more than 300% above its vendor\'s recent average.')
                : __(':count expense(s) are more than 300% above their vendor\'s average over the prior 3 months.', ['count' => $flagged->count()]),
            'items' => $flagged,
        ];
    }

    /**
     * "Compare the total VAT Output and Input for the year with the
     * amounts filed in ZATCA returns, flag differences" — the gap this
     * closes is a documented, known one (docs/audit/VAT_RECONCILIATION_
     * GUIDE.md): VatReturnPeriod stores the output/input tax Daftari
     * computed at the moment a period was filed, and the live Tax Report
     * (ReportController::vat()) computes the same figures live from
     * today's data — nothing ever diffs the two, so a filed period can
     * silently drift from what the books now say (an invoice edited or
     * voided after filing, a bill entered late, …) with no warning.
     *
     * Only rendered once a company has actually recorded at least one
     * filed VAT return period — before that, this is an unused feature,
     * not a finding; nagging every VAT-registered company that has never
     * recorded a filing (including a brand-new one mid-way through its
     * very first, still-ongoing quarter) would be noise, not a real gap.
     * Once a company has started using it, a sub-period within the
     * audited range that was never filed shows up the same way an
     * already-filed-but-now-stale one does: as a plain variance between
     * what's on file and what the books currently total.
     *
     * Deliberately recomputes "live" output/input tax here with the
     * *exact* same formula as ReportController::vat() (including its
     * advance-credit/prepayment adjustment — summarize() in
     * VatReturnPeriodController, used when a period is first filed, does
     * NOT apply that adjustment, which is itself one real source of the
     * drift this flags) rather than calling into the controller, matching
     * every other check in this service being a self-contained query
     * against this app's own data. If that formula ever changes, this
     * must change with it.
     */
    private function vatReconciliationSection(Company $company, Carbon $from, Carbon $to): ?array
    {
        if (! $company->vat_number || ! VatReturnPeriod::where('company_id', $company->id)->exists()) {
            return null;
        }

        $filedPeriods = VatReturnPeriod::where('company_id', $company->id)
            ->whereDate('period_start', '>=', $from)
            ->whereDate('period_end', '<=', $to)
            ->get();

        $filedOutputTax = round((float) $filedPeriods->sum('output_tax'), 2);
        $filedInputTax = round((float) $filedPeriods->sum('input_tax_purchases') + (float) $filedPeriods->sum('expense_tax'), 2);

        $salesRows = Invoice::where('company_id', $company->id)
            ->whereBetween('issue_date', [$from, $to])
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->get();

        $prepaymentVatDue = (float) PrepaymentInvoice::where('company_id', $company->id)
            ->whereBetween('issue_date', [$from, $to])
            ->where('status', 'issued')
            ->sum('vat_amount');
        $advanceCreditVatAlreadyReported = (float) AdvanceCreditApplication::whereIn('invoice_id', $salesRows->pluck('id'))->sum('vat_amount');
        $prepaymentVatApplied = (float) PrepaymentInvoice::whereHas('appliedToInvoice', fn ($q) => $q->whereIn('id', $salesRows->pluck('id')))->sum('vat_amount')
            + (float) PrepaymentInvoiceApplication::whereIn('invoice_id', $salesRows->pluck('id'))->sum('vat_amount');

        $liveOutputTax = round((float) $salesRows->sum('vat_total') + $prepaymentVatDue - $advanceCreditVatAlreadyReported - $prepaymentVatApplied, 2);
        $liveInputTax = round(
            (float) Bill::where('company_id', $company->id)->whereBetween('bill_date', [$from, $to])->whereNotIn('status', ['draft', 'void'])->sum('vat_total')
            + (float) Expense::where('company_id', $company->id)->whereBetween('expense_date', [$from, $to])->where('status', '!=', 'rejected')->sum('vat_amount'),
            2
        );

        $items = collect();

        if (abs($filedOutputTax - $liveOutputTax) > 0.01) {
            $items->push([
                'label' => __('Output tax filed (:filed) does not match what the books currently show (:live) for this date range.', ['filed' => number_format($filedOutputTax, 2), 'live' => number_format($liveOutputTax, 2)]),
                'url' => route('app.reports.vat-returns.index'),
            ]);
        }

        if (abs($filedInputTax - $liveInputTax) > 0.01) {
            $items->push([
                'label' => __('Input tax filed (:filed) does not match what the books currently show (:live) for this date range.', ['filed' => number_format($filedInputTax, 2), 'live' => number_format($liveInputTax, 2)]),
                'url' => route('app.reports.vat-returns.index'),
            ]);
        }

        return [
            'key' => 'vat_reconciliation',
            'label' => __('VAT reconciliation'),
            'status' => $items->isEmpty() ? 'ok' : 'warning',
            'summary' => $items->isEmpty()
                ? __('Filed VAT return period(s) for this date range match what the books currently show.')
                : __(':count VAT difference(s) found for this date range.', ['count' => $items->count()]),
            'items' => $items,
        ];
    }

    /**
     * Only rendered when Phase 2 is the company's active integration mode
     * (zatcaIntegrationMode()) — Phase 1/Disabled companies never submit
     * to ZATCA at all, so "documents ZATCA hasn't cleared yet" isn't a
     * finding for them, it's just how the product works.
     */
    private function zatcaComplianceSection(Company $company, Carbon $from, Carbon $to): ?array
    {
        if ($company->zatcaIntegrationMode() !== Company::ZATCA_MODE_PHASE2) {
            return null;
        }

        $unsynced = collect();

        Invoice::where('company_id', $company->id)
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->whereBetween('issue_date', [$from, $to])
            ->whereDoesntHave('zatcaInvoiceLogs', fn ($q) => $q->whereIn('status', ['cleared', 'reported']))
            ->get()
            ->each(fn (Invoice $invoice) => $unsynced->push([
                'label' => __('Invoice :number', ['number' => $invoice->invoice_number]),
                'url' => route('app.invoices.show', $invoice),
            ]));

        CreditNote::where('company_id', $company->id)
            ->where('status', 'issued')
            ->whereBetween('issue_date', [$from, $to])
            ->whereDoesntHave('zatcaCreditNoteLogs', fn ($q) => $q->whereIn('status', ['cleared', 'reported']))
            ->get()
            ->each(fn (CreditNote $creditNote) => $unsynced->push([
                'label' => __('Credit note :number', ['number' => $creditNote->credit_note_number]),
                'url' => route('app.credit-notes.show', $creditNote),
            ]));

        DebitNote::where('company_id', $company->id)
            ->where('status', 'issued')
            ->whereBetween('issue_date', [$from, $to])
            ->whereDoesntHave('zatcaDebitNoteLogs', fn ($q) => $q->whereIn('status', ['cleared', 'reported']))
            ->get()
            ->each(fn (DebitNote $debitNote) => $unsynced->push([
                'label' => __('Debit note :number', ['number' => $debitNote->debit_note_number]),
                'url' => route('app.debit-notes.show', $debitNote),
            ]));

        return [
            'key' => 'zatca_compliance',
            'label' => __('ZATCA submission completeness'),
            'status' => $unsynced->isEmpty() ? 'ok' : 'warning',
            'summary' => $unsynced->isEmpty()
                ? __('Every eligible document in this period has been cleared or reported to ZATCA.')
                : __(':count document(s) in this period have not been cleared or reported to ZATCA yet.', ['count' => $unsynced->count()]),
            'items' => $unsynced,
        ];
    }

    /**
     * "Generate a pre-closing checklist" — a different shape from every
     * section above: those only ever list a *problem*, so a clean company
     * shows nothing at all for them. A closing checklist is meant to be
     * read start to finish regardless of outcome — every item renders
     * with its own pass/fail, so "yes, I checked this and it's fine" is
     * as visible as "no, this still needs doing."
     *
     * @return Collection<int, array{key: string, label: string, ok: bool, detail: string, url: ?string}>
     */
    public function closingChecklist(Company $company, Carbon $from, Carbon $to): Collection
    {
        return collect([
            $this->billsEnteredCheck($company, $from, $to),
            $this->depreciationPostedCheck($company, $to),
            $this->vatReconciledCheck($company, $from, $to),
            $this->drawingsClassifiedCheck($company),
        ]);
    }

    /**
     * "confirm all 2026 supplier bills have been entered" — this app has
     * no way to know about a bill that was never entered at all, so the
     * closest verifiable proxy is: nothing for this period is sitting
     * half-entered in draft, never posted to the ledger.
     */
    private function billsEnteredCheck(Company $company, Carbon $from, Carbon $to): array
    {
        $draftCount = Bill::where('company_id', $company->id)
            ->where('status', 'draft')
            ->whereBetween('bill_date', [$from, $to])
            ->count();

        return [
            'key' => 'bills_entered',
            'label' => __('All supplier bills for this period have been entered and posted'),
            'ok' => $draftCount === 0,
            'detail' => $draftCount === 0
                ? __('No draft (unposted) bills are sitting in this period.')
                : __(':count bill(s) for this period are still in draft and have not been posted.', ['count' => $draftCount]),
            'url' => route('app.bills.index'),
        ];
    }

    /**
     * "confirm all depreciation has been posted" — AssetDepreciationService
     * posts one straight-line month at a time, incrementing
     * FixedAsset::accumulated_depreciation as it goes, so comparing that
     * running total against how many months *should* have elapsed since
     * acquisition (capped at the asset's useful life and its full
     * depreciable base) catches an asset the monthly job never ran for —
     * a mapping that was missing at the time, a company that paused
     * billing, and so on.
     */
    private function depreciationPostedCheck(Company $company, Carbon $to): array
    {
        $behind = FixedAsset::where('company_id', $company->id)
            ->where('status', 'active')
            ->where('acquisition_date', '<=', $to)
            ->get()
            ->filter(function (FixedAsset $asset) use ($to) {
                $monthsElapsed = min($asset->acquisition_date->diffInMonths($to) + 1, $asset->useful_life_years * 12);
                $expected = $asset->expectedAccumulatedDepreciation($monthsElapsed);

                return (float) $asset->accumulated_depreciation < $expected - 0.01;
            });

        return [
            'key' => 'depreciation_posted',
            'label' => __('Depreciation has been posted through the end of this period for every active fixed asset'),
            'ok' => $behind->isEmpty(),
            'detail' => $behind->isEmpty()
                ? __('Every active fixed asset is caught up on depreciation.')
                : __(':count fixed asset(s) are behind schedule on depreciation — run it to catch them up.', ['count' => $behind->count()]),
            'url' => route('app.fixed-assets.index'),
        ];
    }

    /**
     * "confirm VAT Input has been reconciled with ZATCA filings" —
     * mirrors vatReconciliationSection()'s own gating, but spells out the
     * two different reasons that section can go quiet: not applicable
     * (no VAT number) is a pass; applicable but never actually used yet
     * is explicitly a fail, not silence.
     */
    private function vatReconciledCheck(Company $company, Carbon $from, Carbon $to): array
    {
        $label = __('VAT Input has been reconciled with ZATCA filings');

        if (! $company->vat_number) {
            return ['key' => 'vat_reconciled', 'label' => $label, 'ok' => true, 'detail' => __('Not applicable — this company is not VAT-registered.'), 'url' => null];
        }

        if (! VatReturnPeriod::where('company_id', $company->id)->exists()) {
            return ['key' => 'vat_reconciled', 'label' => $label, 'ok' => false, 'detail' => __('No VAT return period has been recorded as filed yet.'), 'url' => route('app.reports.vat-returns.index')];
        }

        $section = $this->vatReconciliationSection($company, $from, $to);

        return ['key' => 'vat_reconciled', 'label' => $label, 'ok' => $section['status'] === 'ok', 'detail' => $section['summary'], 'url' => route('app.reports.vat-returns.index')];
    }

    /**
     * "confirm Owner's Drawings have been classified as equity deductions
     * (not expenses)" — this session's own earlier contra-equity fix
     * already makes the system's own Owner's Drawings account (seeded as
     * type 'equity', normal_balance 'debit', is_contra true) correct by
     * construction; what this actually guards against is a *custom*
     * drawings-style account someone added by hand under the wrong type,
     * which would silently understate profit (an owner's personal
     * withdrawal posted as a business expense) rather than reduce equity.
     */
    private function drawingsClassifiedCheck(Company $company): array
    {
        $misclassified = Account::where('company_id', $company->id)
            ->where('is_active', true)
            ->where('type', 'expense')
            ->where(fn ($q) => $q->where('name', 'like', '%drawing%')->orWhere('name', 'like', '%owner withdrawal%'))
            ->get();

        return [
            'key' => 'drawings_classified',
            'label' => __("Owner's Drawings is classified as an equity deduction, not an expense"),
            'ok' => $misclassified->isEmpty(),
            'detail' => $misclassified->isEmpty()
                ? __('No drawings-style account is coded as an expense.')
                : __(':accounts is coded as an expense — a personal/owner withdrawal belongs in Equity, not Expenses.', ['accounts' => $misclassified->pluck('name')->implode(', ')]),
            'url' => route('app.accounts.index'),
        ];
    }

    /**
     * Reuses Company::zatcaReadinessChecklist() — the same VAT number/CR
     * number/National Address fields ZATCA requires on every tax invoice,
     * so a missing field here is exactly the kind of thing that blocks a
     * real audit regardless of ZATCA mode.
     */
    private function companyProfileSection(Company $company): array
    {
        $missing = collect($company->zatcaReadinessChecklist())
            ->reject(fn (array $check) => $check['ok'])
            ->map(fn (array $check) => ['label' => $check['label'], 'url' => route('app.settings.index')])
            ->values();

        return [
            'key' => 'company_profile',
            'label' => __('Company profile completeness'),
            'status' => $missing->isEmpty() ? 'ok' : 'warning',
            'summary' => $missing->isEmpty()
                ? __('All required company profile fields are complete.')
                : __(':count required company profile field(s) are missing.', ['count' => $missing->count()]),
            'items' => $missing,
        ];
    }
}
