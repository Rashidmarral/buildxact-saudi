<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ImportsCsv;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\BankTransfer;
use App\Models\Expense;
use App\Models\Income;
use App\Models\InvoicePayment;
use App\Models\JournalEntryLine;
use App\Models\PaymentVoucher;
use App\Models\PayrollRun;
use App\Models\ReceiptVoucher;
use App\Support\BankStatementPdfParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BankReconciliationController extends Controller
{
    use ImportsCsv;

    private const PER_PAGE_OPTIONS = [15, 25, 50, 100];

    public function index(BankAccount $bankAccount)
    {
        return view('user.bank-accounts.reconciliations.index', [
            'bankAccount' => $bankAccount,
            'reconciliations' => $bankAccount->reconciliations()->latest('statement_date')->latest('id')->get(),
        ]);
    }

    public function create(BankAccount $bankAccount)
    {
        return view('user.bank-accounts.reconciliations.create', ['bankAccount' => $bankAccount]);
    }

    public function store(Request $request, BankAccount $bankAccount)
    {
        $data = $request->validate([
            'statement_date' => ['required', 'date'],
            'statement_ending_balance' => ['required', 'numeric'],
        ]);

        $reconciliation = BankReconciliation::create($data + [
            'bank_account_id' => $bankAccount->id,
            'created_by' => Auth::id(),
            'status' => 'in_progress',
        ]);

        AuditLog::record('bank_reconciliation.create', $reconciliation, __('Started reconciliation for :account, statement date :date', ['account' => $bankAccount->name, 'date' => $reconciliation->statement_date->format('Y-m-d')]));

        return redirect()->route('app.bank-reconciliations.show', $reconciliation)->with('status', __('Reconciliation started.'));
    }

    public function show(Request $request, BankReconciliation $bankReconciliation)
    {
        $bankReconciliation->load('bankAccount');

        $perPage = (int) $request->query('per_page', 15);
        $perPage = in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : 15;

        // A real bank statement import can easily run into the hundreds
        // of lines, so the table is paginated rather than rendered in
        // full — but the "still need matching" count and the completion
        // check below must stay correct across every page, not just the
        // one currently showing, hence the separate whereNull() count
        // rather than reading it off the paginated page itself.
        return view('user.bank-accounts.reconciliations.show', [
            'reconciliation' => $bankReconciliation,
            'lines' => $bankReconciliation->lines()->paginate($perPage)->withQueryString(),
            'perPage' => $perPage,
            'unmatchedCount' => $bankReconciliation->lines()->whereNull('matched_type')->count(),
            'candidates' => $this->unmatchedBookTransactions($bankReconciliation),
        ]);
    }

    public function import(Request $request, BankReconciliation $bankReconciliation)
    {
        abort_if($bankReconciliation->status !== 'in_progress', 422, __('This reconciliation is already completed.'));

        $request->validate(['file' => ['required', 'file', 'extensions:csv,txt,pdf,xlsx,xls,sta,mt940,swi,ofx,qfx', 'max:5120']]);

        $file = $request->file('file');
        $mapRow = function (array $row) use ($bankReconciliation) {
            if (empty($row['date']) || empty($row['amount'])) {
                throw ValidationException::withMessages(['row' => __('Date and amount are required.')]);
            }

            $data = [
                'date' => $row['date'],
                'description' => $row['description'] ?? '',
                'reference' => $row['reference'] ?? null,
                'amount' => (float) str_replace(',', '', (string) $row['amount']),
            ];

            // "what happened if i import the bank statement again what
            // happened to already imported statement lines" — re-importing
            // the same file (or re-uploading the same date range by habit)
            // must never silently duplicate a line already on file for
            // THIS reconciliation; skipped and reported exactly like any
            // other unusable row, rather than inflating the unmatched
            // count with a second copy of a line already there. Scoped to
            // this reconciliation only — a line genuinely repeated across
            // two different statements (two real transfers of the same
            // amount on the same day, say) is still its own reconciliation
            // each time and must still import normally.
            $isDuplicate = $bankReconciliation->lines()
                ->whereDate('date', $data['date'])->where('amount', $data['amount'])->where('description', $data['description'])
                ->exists();

            if ($isDuplicate) {
                throw ValidationException::withMessages(['row' => __('Already imported — skipped as a duplicate.')]);
            }

            return $data;
        };
        $createRow = fn (array $data) => $bankReconciliation->lines()->create($data);

        // A PDF statement has no standard layout to parse reliably (see
        // BankStatementPdfParser's own docblock) — every row it produces
        // is best-effort, so each imported line stays individually
        // removable (destroyLine()) for the user to clean up, unlike a
        // clean CSV's rows which are trusted as-is.
        // Excel / MT940 / OFX statements are structured, so their rows are
        // trusted like a CSV's; a file that parses to nothing is reported
        // rather than silently importing zero lines.
        if (\App\Support\BankStatementParsers::handles($file)) {
            try {
                $parsed = \App\Support\BankStatementParsers::parse($file);
            } catch (\Throwable $e) {
                return back()->withErrors(['file' => __('That statement file could not be read. Check that it is a valid Excel, MT940 or OFX statement.')]);
            }
            if (empty($parsed)) {
                return back()->withErrors(['file' => __('No transactions were found in that file. An Excel statement needs a header row with a Date column and an Amount (or Debit and Credit) column.')]);
            }
            $result = $this->runRowImport($parsed, $mapRow, $createRow);
        } else {
            $result = $file->getClientOriginalExtension() === 'pdf' || $file->getMimeType() === 'application/pdf'
                ? $this->runRowImport(BankStatementPdfParser::parse($file), $mapRow, $createRow)
                : $this->runCsvImport($file, $mapRow, $createRow);
        }

        $this->autoMatch($bankReconciliation);
        app(\App\Services\Accounting\BankRuleApplier::class)->apply($bankReconciliation, autoOnly: true);

        return back()->with('status', __(':imported of :total statement lines imported.', ['imported' => $result['imported'], 'total' => $result['total']]))
            ->with('import_errors', $result['errors']);
    }

    public function destroyLine(BankStatementLine $bankStatementLine)
    {
        abort_if($bankStatementLine->reconciliation->status !== 'in_progress', 422, __('This reconciliation is already completed.'));

        $bankStatementLine->delete();

        return back()->with('status', __('Statement line removed.'));
    }

    /**
     * "add select option to remove multiple lines at a time" — one
     * imported statement commonly needs several bad/duplicate rows
     * cleared at once (a PDF misread several lines the same way, say);
     * removing them one click at a time was the only option before this.
     * Scoped to lines that actually belong to this reconciliation, so a
     * tampered id list can never reach another one.
     */
    public function destroyLines(Request $request, BankReconciliation $bankReconciliation)
    {
        abort_if($bankReconciliation->status !== 'in_progress', 422, __('This reconciliation is already completed.'));

        $data = $request->validate(['line_ids' => ['required', 'array', 'min:1'], 'line_ids.*' => ['integer']]);

        $deleted = $bankReconciliation->lines()->whereIn('id', $data['line_ids'])->delete();

        return back()->with('status', __(':count statement line(s) removed.', ['count' => $deleted]));
    }

    public function match(Request $request, BankStatementLine $bankStatementLine)
    {
        abort_if($bankStatementLine->reconciliation->status !== 'in_progress', 422, __('This reconciliation is already completed.'));

        $data = $request->validate([
            'matched_type' => ['required', Rule::in(array_keys(BankStatementLine::MATCHABLE_TYPES))],
            'matched_id' => ['required', 'integer'],
        ]);
        $matchedId = (int) $data['matched_id'];

        // The request only carried a bare type+id pair with nothing tying
        // it to this reconciliation's own bank account or company — two of
        // the seven MATCHABLE_TYPES (InvoicePayment, JournalEntryLine) have
        // no company_id/BelongsToCompany scoping of their own at all, so a
        // crafted id here could silently match this line to another
        // company's record. Requiring the pair to actually be one of this
        // reconciliation's own candidates (same source the match dropdown
        // is built from) closes that, and also stops a user from manually
        // matching two different statement lines to the same real voucher.
        $isValidCandidate = $this->unmatchedBookTransactions($bankStatementLine->reconciliation)
            ->contains(fn ($c) => $c['type'] === $data['matched_type'] && $c['id'] === $matchedId);

        abort_unless($isValidCandidate, 422, __('That transaction is not a valid, unmatched candidate for this bank account.'));

        $bankStatementLine->update(['matched_type' => $data['matched_type'], 'matched_id' => $matchedId]);

        return back()->with('status', __('Line matched.'));
    }

    public function unmatch(BankStatementLine $bankStatementLine)
    {
        // Every sibling mutation on a line (match(), destroyLine(),
        // destroyLines(), import()) already refuses once the parent
        // reconciliation is completed — this one didn't, so a line on an
        // already-completed reconciliation could be unmatched with no way
        // to re-match it (match() blocks on completed) or reopen the
        // reconciliation to redo it properly, leaving it stuck unmatched.
        abort_if($bankStatementLine->reconciliation->status !== 'in_progress', 422, __('This reconciliation is already completed.'));

        $bankStatementLine->update(['matched_type' => null, 'matched_id' => null]);

        return back()->with('status', __('Match removed.'));
    }

    public function complete(BankReconciliation $bankReconciliation)
    {
        $bankReconciliation->update(['status' => 'completed', 'completed_at' => now()]);

        AuditLog::record('bank_reconciliation.complete', $bankReconciliation, __('Completed reconciliation for :account, statement date :date', ['account' => $bankReconciliation->bankAccount->name, 'date' => $bankReconciliation->statement_date->format('Y-m-d')]));

        return redirect()->route('app.bank-reconciliations.index', $bankReconciliation->bank_account_id)->with('status', __('Reconciliation completed.'));
    }

    /**
     * Completing a reconciliation used to be permanent — a reconciliation
     * completed by mistake, or one where a wrong match is discovered
     * afterward, had no way back short of leaving it wrong forever (there
     * is no retroactive rewrite here to begin with: statement lines and
     * their matches stay exactly as they were, this only reopens the
     * reconciliation itself for further matching/unmatching).
     */
    public function reopen(BankReconciliation $bankReconciliation)
    {
        abort_if($bankReconciliation->status !== 'completed', 422, __('Only a completed reconciliation can be reopened.'));

        $bankReconciliation->update(['status' => 'in_progress', 'completed_at' => null]);

        AuditLog::record('bank_reconciliation.reopen', $bankReconciliation, __('Reopened reconciliation for :account, statement date :date', ['account' => $bankReconciliation->bankAccount->name, 'date' => $bankReconciliation->statement_date->format('Y-m-d')]));

        return redirect()->route('app.bank-reconciliations.show', $bankReconciliation)->with('status', __('Reconciliation reopened.'));
    }

    public function destroy(BankReconciliation $bankReconciliation)
    {
        abort_if($bankReconciliation->status !== 'in_progress', 422, __('Only an in-progress reconciliation can be discarded.'));

        $bankAccountId = $bankReconciliation->bank_account_id;
        $statementDate = $bankReconciliation->statement_date->format('Y-m-d');
        $accountName = $bankReconciliation->bankAccount->name;
        $bankReconciliation->delete();

        AuditLog::record('bank_reconciliation.delete', null, __('Discarded reconciliation for :account, statement date :date', ['account' => $accountName, 'date' => $statementDate]));

        return redirect()->route('app.bank-reconciliations.index', $bankAccountId)->with('status', __('Reconciliation discarded.'));
    }

    /**
     * Matches each freshly-imported, still-unmatched line to a candidate
     * book transaction of the same sign, same amount, and the closest
     * date within a 5-day window — narrow enough to avoid false positives
     * between genuinely different transactions, generous enough to absorb
     * ordinary bank clearing delay. Anything left over waits for a manual
     * match.
     */
    private function autoMatch(BankReconciliation $reconciliation): void
    {
        $candidates = $this->unmatchedBookTransactions($reconciliation);

        foreach ($reconciliation->lines()->whereNull('matched_type')->get() as $line) {
            $match = $candidates
                ->where('amount', (float) $line->amount)
                ->filter(fn ($c) => abs($c['date']->diffInDays($line->date)) <= 5)
                ->sortBy(fn ($c) => abs($c['date']->diffInDays($line->date)))
                ->first();

            if (! $match) {
                continue;
            }

            $line->update(['matched_type' => $match['type'], 'matched_id' => $match['id']]);
            $candidates = $candidates->reject(fn ($c) => $c['type'] === $match['type'] && $c['id'] === $match['id']);
        }
    }

    /**
     * Every receipt voucher, payment voucher, bank transfer, directly-paid
     * expense, income, and payroll disbursement that moved through this
     * bank account and isn't already matched to a statement line in ANY
     * reconciliation (each one represents one real bank movement — it can
     * only ever be reconciled once). Amount sign is normalized to how it
     * would read on a statement: receipts and incoming transfers positive,
     * payments, outgoing transfers, and expenses negative.
     *
     * Expenses paid straight from this account (bank_account_id set, no
     * Payment Voucher involved — e.g. an online purchase or a direct debit)
     * never showed up here before, even though they're a real, unmatched
     * bank movement just like a payment voucher is; an owner-paid expense
     * (paid_by_owner) never touches a bank account at all, so it's
     * correctly excluded by the same bank_account_id filter.
     *
     * "my account balance in bank and in pp exactly matches ... i don't
     * know how this is working" — this used to only ever enumerate six
     * specific document types, the exact same incomplete-list bug already
     * fixed once for this account's own statement
     * (BankAccountLedgerService::build()'s own docblock calls it out by
     * name). A real second bank account commonly carries movements none
     * of those six cover at all: a bank-initiated internal transfer or
     * SADAD payment entered as a manual journal entry, a bank fee/VAT
     * charge, a cheque clearance, a payroll settlement — each one a real
     * movement that balances the account overall but had no reconcilable
     * counterpart on this screen, which is exactly why the two totals
     * agreed while almost every line still showed unmatched. The trailing
     * $otherLedgerMovements below closes that gap generically: every
     * remaining JournalEntryLine actually posted to this account's own GL
     * line, for any source_type not already covered by name above.
     */
    private function unmatchedBookTransactions(BankReconciliation $reconciliation)
    {
        $accountId = $reconciliation->bank_account_id;

        $alreadyMatched = fn (string $type) => BankStatementLine::where('matched_type', $type)->pluck('matched_id')->all();

        $receipts = ReceiptVoucher::where('bank_account_id', $accountId)
            ->where('status', 'issued')
            ->whereNotIn('id', $alreadyMatched('receipt_voucher'))
            ->get()
            ->map(fn ($v) => ['type' => 'receipt_voucher', 'id' => $v->id, 'date' => $v->date, 'amount' => (float) $v->amount, 'label' => __('Receipt :number — :party', ['number' => $v->voucher_number, 'party' => $v->payer_name])]);

        $payments = PaymentVoucher::with('lines')
            ->where('bank_account_id', $accountId)
            ->where('status', 'issued')
            ->whereNotIn('id', $alreadyMatched('payment_voucher'))
            ->get()
            // totalAmount(), not amount: a voucher with extra lines (bank
            // charges, VAT on them, ...) shows on the real bank statement
            // as one combined figure — this is what has to match it.
            ->map(fn ($v) => ['type' => 'payment_voucher', 'id' => $v->id, 'date' => $v->date, 'amount' => -$v->totalAmount(), 'label' => __('Payment :number — :party', ['number' => $v->voucher_number, 'party' => $v->payee_name])]);

        $transfersOut = BankTransfer::where('from_bank_account_id', $accountId)
            ->where('status', 'issued')
            ->whereNotIn('id', $alreadyMatched('bank_transfer'))
            ->get()
            ->map(fn ($t) => ['type' => 'bank_transfer', 'id' => $t->id, 'date' => $t->date, 'amount' => -(float) $t->amount, 'label' => __('Transfer to :account', ['account' => $t->toAccount->name])]);

        $transfersIn = BankTransfer::where('to_bank_account_id', $accountId)
            ->where('status', 'issued')
            ->whereNotIn('id', $alreadyMatched('bank_transfer'))
            ->get()
            ->map(fn ($t) => ['type' => 'bank_transfer', 'id' => $t->id, 'date' => $t->date, 'amount' => (float) $t->amount, 'label' => __('Transfer from :account', ['account' => $t->fromAccount->name])]);

        $expenses = Expense::where('bank_account_id', $accountId)
            ->where('status', 'approved')
            ->whereNotIn('id', $alreadyMatched('expense'))
            ->get()
            ->map(fn (Expense $e) => ['type' => 'expense', 'id' => $e->id, 'date' => $e->expense_date, 'amount' => -(float) ($e->gross_amount ?? ($e->amount + $e->vat_amount)), 'label' => __('Expense — :vendor', ['vendor' => $e->vendor_name ?: $e->description])]);

        // "that 1 halala difference is coming with my bank sheet" — a
        // client's invoice payment tagged to this account is just as
        // real a bank movement as a Receipt Voucher, but was never a
        // reconcilable candidate at all before this, regardless of
        // whether its amount happened to match the statement line
        // exactly.
        $invoicePayments = InvoicePayment::with('invoice.client')
            ->where('bank_account_id', $accountId)
            ->whereNotIn('id', $alreadyMatched('invoice_payment'))
            ->get()
            ->map(fn (InvoicePayment $p) => ['type' => 'invoice_payment', 'id' => $p->id, 'date' => $p->paid_at, 'amount' => (float) $p->amount, 'label' => __('Invoice payment :number — :client', ['number' => $p->invoice->invoice_number, 'client' => $p->invoice->client?->name ?: __('Client')])]);

        // General income not tied to an invoice (IncomeController) — a
        // voucher-free way real cash arrives, just like a directly-paid
        // Expense is a voucher-free way it leaves. Uses gross_amount, same
        // reasoning as $expenses: the account actually received the full
        // amount including VAT collected.
        $incomes = Income::where('bank_account_id', $accountId)
            ->whereNotIn('id', $alreadyMatched('income'))
            ->get()
            ->map(fn (Income $i) => ['type' => 'income', 'id' => $i->id, 'date' => $i->income_date, 'amount' => (float) ($i->gross_amount ?? $i->amount), 'label' => __('Income — :party', ['party' => $i->payer_name ?: ($i->description ?: __('Income'))])]);

        // A payroll run's net salaries, once actually paid out of this
        // account (PayrollRunController::markPaid() /
        // LedgerPostingService::postPayrollRunSettlement()) — a real,
        // one-time bank outflow distinct from the Salaries Payable accrual
        // posted when the run was first approved.
        $payrollDisbursements = PayrollRun::where('bank_account_id', $accountId)
            ->where('status', 'paid')
            ->whereNotIn('id', $alreadyMatched('payroll_run'))
            ->get()
            ->map(fn (PayrollRun $p) => ['type' => 'payroll_run', 'id' => $p->id, 'date' => $p->paid_at, 'amount' => -(float) $p->total_net, 'label' => __('Payroll :number — salaries paid', ['number' => $p->run_number])]);

        $knownSourceTypes = [
            'receipt_voucher', 'payment_voucher', 'bank_transfer', 'expense', 'invoice_payment', 'income',
            'payroll_run_settlement', 'opening_balance',
        ];

        // Everything else that actually posted to this account's own GL
        // line — a manual journal entry, a VAT SADAD payment, a bank fee,
        // a cheque clearance, customs duty, an end-of-service settlement,
        // and anything else no document-specific candidate above already
        // covers. Reads account_id directly rather than glAccount()
        // (which creates the ledger line on first use) — viewing this
        // screen must never have the side effect of writing a new Account
        // row, same reasoning as BankAccount::currentBalance().
        $glAccountId = $reconciliation->bankAccount->account_id;

        $otherLedgerMovements = $glAccountId
            ? JournalEntryLine::with('journalEntry')
                ->where('account_id', $glAccountId)
                ->whereHas('journalEntry', fn ($q) => $q->whereNotIn('source_type', $knownSourceTypes))
                ->whereNotIn('id', $alreadyMatched('journal_entry_line'))
                ->get()
                ->map(fn (JournalEntryLine $line) => [
                    'type' => 'journal_entry_line',
                    'id' => $line->id,
                    'date' => $line->journalEntry->entry_date,
                    'amount' => (float) $line->debit - (float) $line->credit,
                    'label' => __('Journal entry :number — :description', ['number' => $line->journalEntry->entry_number, 'description' => $line->memo ?: $line->journalEntry->description]),
                ])
            : collect();

        return $receipts->concat($payments)->concat($transfersOut)->concat($transfersIn)->concat($expenses)
            ->concat($invoicePayments)->concat($incomes)->concat($payrollDisbursements)->concat($otherLedgerMovements)->values();
    }
}
