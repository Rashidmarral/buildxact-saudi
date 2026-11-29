<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\Expense;
use App\Models\Income;
use App\Models\InvoicePayment;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use Illuminate\Support\Collection;

/**
 * The shared running-balance cash ledger behind both the Project Cash
 * Flow module (ProjectCashFlowController) and the ungated per-account
 * Bank Account Report (BankAccountReportController) — extracted out of
 * ProjectCashFlowController, which originally had the only copy, so the
 * two features read the exact same cash-movement logic (Receipt/Payment
 * Vouchers, directly-paid Expenses, bank-tagged InvoicePayments and
 * Income, and BankTransfers) instead of risking two copies drifting
 * apart. Logic and comments carried over unchanged from that original
 * buildLedger()/summarize() pair.
 */
class BankAccountLedgerService
{
    /**
     * Merges receipts/payments/transfers (plus directly-paid expenses,
     * invoice payments, and other income) into one chronological list
     * with an explicit in/out split, then walks it accumulating a
     * running balance.
     *
     * For a bank-account context, a transfer's direction is derived from
     * which side of from/to matches the account (mirrors
     * BankAccount::currentBalance()'s own transfer handling). For a
     * project-only context (no bank account given), a transfer tagged to
     * the project is always an outflow — see Project::cashTransferredOut().
     */
    public function build(?int $projectId, ?int $bankAccountId, ?string $from = null, ?string $to = null): array
    {
        // "why banks report negative values... shows accurate value in
        // the trial balance or balance sheet" — this account's own full
        // statement (no project filter narrowing it to a slice) has to
        // match those reports, which read every JournalEntryLine for the
        // account. The document-by-document reconstruction below only
        // knows about six specific document types, so anything posted
        // another way — a manual journal entry, payroll settlement, VAT
        // payment, POS/card settlement, customs duty, a cheque clearance
        // adjustment — silently never appears here, and the running
        // balance drifts away from the real one. A project-scoped view
        // (below) still needs the per-document reconstruction: GL lines
        // have no project_id to filter by.
        if ($bankAccountId !== null && $projectId === null) {
            $bankAccount = BankAccount::find($bankAccountId);

            if ($bankAccount?->account_id) {
                return $this->buildFromLedger($bankAccount, $from, $to);
            }
        }

        $receipts = ReceiptVoucher::with('bankAccount', 'project')
            ->where('status', 'issued')
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->when($bankAccountId, fn ($q) => $q->where('bank_account_id', $bankAccountId))
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->get()
            ->map(fn (ReceiptVoucher $v) => [
                'date' => $v->date,
                'created_at' => $v->created_at,
                'id' => 'receipt-'.$v->id,
                'type' => 'receipt',
                'number' => $v->voucher_number,
                'party' => $v->payer_name,
                'account' => $v->bankAccount?->name,
                'in_amount' => (float) $v->amount,
                'out_amount' => 0.0,
                'affects_balance' => true,
                'url' => route('app.receipt-vouchers.show', $v),
            ]);

        $payments = PaymentVoucher::with('bankAccount', 'project')
            ->where('status', 'issued')
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->when($bankAccountId, fn ($q) => $q->where('bank_account_id', $bankAccountId))
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->get()
            ->map(fn (PaymentVoucher $v) => [
                'date' => $v->date,
                'created_at' => $v->created_at,
                'id' => 'payment-'.$v->id,
                'type' => 'payment',
                'number' => $v->voucher_number,
                'party' => $v->payee_name,
                'account' => $v->bankAccount?->name,
                'in_amount' => 0.0,
                'out_amount' => (float) $v->amount,
                'affects_balance' => true,
                'url' => route('app.payment-vouchers.show', $v),
            ]);

        // Expenses paid directly out of an account (no Payment Voucher
        // involved at all — see BankAccount::currentBalance()) are just as
        // real a cash-out as a Payment Voucher. An unpaid Expense
        // (bank_account_id null) hasn't touched any account yet, and only
        // 'approved' ones have actually posted.
        $expenses = Expense::with('bankAccount', 'project', 'category')
            ->whereNotNull('bank_account_id')
            ->where('status', 'approved')
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->when($bankAccountId, fn ($q) => $q->where('bank_account_id', $bankAccountId))
            ->when($from, fn ($q) => $q->whereDate('expense_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('expense_date', '<=', $to))
            ->get()
            ->map(fn (Expense $e) => [
                'date' => $e->expense_date,
                'created_at' => $e->created_at,
                'id' => 'expense-'.$e->id,
                'type' => 'expense',
                'number' => $e->reference,
                'party' => $e->vendor_name ?: ($e->description ?: __('Expense')),
                'account' => $e->bankAccount?->name,
                'category' => $e->category?->name,
                'in_amount' => 0.0,
                'out_amount' => (float) $e->gross_amount,
                'affects_balance' => true,
                'url' => route('app.expenses.edit', $e),
            ]);

        // A client's invoice payment is just as real a cash-in as a
        // Receipt Voucher — only payments with a bank_account_id set
        // (InvoiceController::storePayment()) can appear here at all.
        $invoicePayments = InvoicePayment::whereNotNull('bank_account_id')
            ->with('bankAccount', 'invoice.client', 'invoice.project')
            ->whereHas('invoice', fn ($q) => $q->when($projectId, fn ($q2) => $q2->where('project_id', $projectId)))
            ->when($bankAccountId, fn ($q) => $q->where('bank_account_id', $bankAccountId))
            ->when($from, fn ($q) => $q->whereDate('paid_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('paid_at', '<=', $to))
            ->get()
            ->map(fn (InvoicePayment $p) => [
                'date' => $p->paid_at,
                'created_at' => $p->created_at,
                'id' => 'invoice_payment-'.$p->id,
                'type' => 'invoice_payment',
                'number' => $p->invoice->invoice_number,
                'party' => $p->invoice->client?->name,
                'account' => $p->bankAccount?->name,
                'in_amount' => (float) $p->amount,
                'out_amount' => 0.0,
                'affects_balance' => true,
                'url' => route('app.invoices.show', $p->invoice),
            ]);

        // General income not tied to an invoice — uses gross_amount, same
        // reasoning as $expenses above: the account actually received the
        // full amount including VAT collected.
        $incomes = Income::with('bankAccount', 'project')
            ->whereNotNull('bank_account_id')
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->when($bankAccountId, fn ($q) => $q->where('bank_account_id', $bankAccountId))
            ->when($from, fn ($q) => $q->whereDate('income_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('income_date', '<=', $to))
            ->get()
            ->map(fn (Income $i) => [
                'date' => $i->income_date,
                'created_at' => $i->created_at,
                'id' => 'income-'.$i->id,
                'type' => 'income',
                'number' => $i->reference,
                'party' => $i->payer_name ?: ($i->description ?: __('Income')),
                'account' => $i->bankAccount?->name,
                'in_amount' => (float) $i->gross_amount,
                'out_amount' => 0.0,
                'affects_balance' => true,
                'url' => route('app.incomes.edit', $i),
            ]);

        $transfers = BankTransfer::with('fromAccount', 'toAccount', 'project')
            ->where('status', 'issued')
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->when($bankAccountId, fn ($q) => $q->where(fn ($q2) => $q2->where('from_bank_account_id', $bankAccountId)->orWhere('to_bank_account_id', $bankAccountId)))
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->get()
            ->map(function (BankTransfer $t) use ($bankAccountId) {
                $isIncoming = $bankAccountId && (int) $t->to_bank_account_id === $bankAccountId;

                return [
                    'date' => $t->date,
                    'created_at' => $t->created_at,
                    'id' => 'transfer-'.$t->id,
                    // BankTransfer::kind() distinguishes a withdrawal
                    // (bank→cash) and a deposit (cash→bank) from a plain
                    // transfer — this only changes how the row reads on
                    // the statement, so a withdrawal is instantly
                    // recognizable from a plain account-to-account move.
                    'type' => $t->kind(),
                    'number' => null,
                    'party' => __(':from → :to', ['from' => $t->fromAccount->name, 'to' => $t->toAccount->name]),
                    'account' => $bankAccountId ? ($isIncoming ? $t->toAccount->name : $t->fromAccount->name) : null,
                    'in_amount' => $isIncoming ? (float) $t->amount : 0.0,
                    'out_amount' => $isIncoming ? 0.0 : (float) $t->amount,
                    // A transfer genuinely moves money into/out of the one
                    // account being viewed, so it must affect that
                    // account's own running balance. But viewed project-
                    // wide (no single account picked), it's just money
                    // relocating between two of the company's own
                    // accounts — not yet spent — so it must NOT also
                    // subtract from the project's total, or a withdrawal
                    // followed by an Expense/Payment Voucher paid out of
                    // the destination account would count as spent twice.
                    'affects_balance' => $bankAccountId !== null,
                    'url' => route('app.bank-transfers.show', $t),
                ];
            });

        // Sorting by date alone isn't enough: several rows sharing the
        // same date (very common — a same-day withdrawal followed by a
        // cash payment out of it) would otherwise fall back to this
        // collection's concatenation order (receipts, then payments, then
        // transfers) rather than the order they actually happened in,
        // which could show a payment before the withdrawal that funded
        // it — a nonsensical dip into negative balance on the statement.
        // created_at is a wall-clock tiebreaker across all record types,
        // but the created_at/updated_at columns only store whole-second
        // precision, so two rows saved within the same second still tie
        // there. A last tiebreaker settles that: an incoming amount sorts
        // before an outgoing one at the same instant, since money can't
        // fund a payment before it arrives.
        $rows = $receipts->concat($payments)->concat($expenses)->concat($invoicePayments)->concat($incomes)->concat($transfers)
            ->sortBy(fn (array $row) => $row['date']->format('Y-m-d').'-'.$row['created_at']->format('Y-m-d H:i:s').'-'.($row['in_amount'] > 0 ? '0' : '1'))
            ->values();

        $openingBalance = $bankAccountId ? (float) BankAccount::find($bankAccountId)?->opening_balance : 0.0;
        $balance = $openingBalance;

        $rows = $rows->map(function (array $row) use (&$balance) {
            // A transfer viewed project-wide (see the 'transfers' map
            // above) carries affects_balance=false: it's real money moving
            // between two of the company's own accounts, not spending, and
            // whatever is later paid out of the destination account is
            // already counted in its own row — letting this row also
            // subtract would count that same money as spent twice.
            if ($row['affects_balance'] ?? true) {
                $balance += $row['in_amount'] - $row['out_amount'];
            }
            $row['balance_after'] = $balance;

            return $row;
        });

        return [
            'rows' => $rows,
            'opening_balance' => $openingBalance,
            'closing_balance' => $balance,
        ];
    }

    /**
     * The GL-accurate statement for a single account: every
     * JournalEntryLine posted to it, in order, exactly like
     * BankAccount::currentBalance() (and the Trial Balance / Balance
     * Sheet) already compute that account's balance — so this page can
     * never again disagree with those.
     */
    private function buildFromLedger(BankAccount $bankAccount, ?string $from, ?string $to): array
    {
        // Without a $from, there is no "before the period" slice at all —
        // the main query below already covers the account's entire
        // history, so the opening balance is just the account's own
        // opening_balance. Without this guard, an unfiltered "prior
        // lines" query would sum every line ever posted and double-count
        // all of it against the very same lines counted again below.
        $openingBalance = (float) $bankAccount->opening_balance;

        if ($from) {
            $priorLines = fn () => JournalEntryLine::where('account_id', $bankAccount->account_id)
                ->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $from));

            $openingBalance += (float) $priorLines()->sum('debit') - (float) $priorLines()->sum('credit');
        }

        $lines = JournalEntryLine::with('journalEntry')
            ->where('account_id', $bankAccount->account_id)
            ->whereHas('journalEntry', fn ($q) => $q
                ->when($from, fn ($q2) => $q2->whereDate('entry_date', '>=', $from))
                ->when($to, fn ($q2) => $q2->whereDate('entry_date', '<=', $to)))
            ->get()
            ->sortBy(fn (JournalEntryLine $line) => $line->journalEntry->entry_date->format('Y-m-d').'-'.$line->journalEntry->created_at->format('Y-m-d H:i:s').'-'.($line->debit > 0 ? '0' : '1').'-'.$line->id)
            ->values();

        $contexts = $this->sourceContexts($lines->pluck('journalEntry')->unique('id'));
        $balance = $openingBalance;

        $rows = $lines->map(function (JournalEntryLine $line) use (&$balance, $bankAccount, $contexts) {
            /** @var JournalEntry $entry */
            $entry = $line->journalEntry;
            $in = (float) $line->debit;
            $out = (float) $line->credit;
            $balance += $in - $out;
            $documentLink = $entry->sourceDocumentLink();
            $context = $contexts[$entry->source_type.':'.$entry->source_id] ?? null;

            return [
                'date' => $entry->entry_date,
                'created_at' => $entry->created_at,
                'id' => 'journal-'.$line->id,
                'type' => $context['type'] ?? $this->summaryBucketFor($entry->source_type, $in),
                'number' => $context['number'] ?? $entry->entry_number,
                'party' => $context['party'] ?? ($line->memo ?: $entry->description),
                'account' => $bankAccount->name,
                'category' => $context['category'] ?? null,
                'in_amount' => $in,
                'out_amount' => $out,
                'affects_balance' => true,
                // A document-generated entry links straight to that
                // document, exactly like journals/show.blade.php does;
                // anything else (manual entries, payroll, VAT netting,
                // cheque clearances, ...) falls back to the one page
                // every journal entry has, rather than needing its own
                // entry in a source_type lookup table.
                'url' => $documentLink['url'] ?? route('app.journals.show', $entry),
                'balance_after' => $balance,
            ];
        })->values();

        return [
            'rows' => $rows,
            'opening_balance' => $openingBalance,
            'closing_balance' => $balance,
        ];
    }

    /**
     * Bulk-loads the one well-known source document behind each of the
     * six document types the old reconstruction understood, so a GL row
     * generated by one of them reads exactly like it always did — the
     * real party name (not just the journal entry's own description),
     * the document's own number, an expense's category, and a bank
     * transfer's withdrawal/deposit/transfer label — instead of only
     * ever falling back to the entry's raw description. A source_type
     * outside this list (manual entries, payroll, VAT settlement, POS,
     * cheque clearances, ...) simply has no entry here, and the caller's
     * own fallback (entry description, direction-based type) applies —
     * this never holds up a row from appearing, only how it's labeled.
     */
    private function sourceContexts(Collection $entries): array
    {
        $idsFor = fn (string $type) => $entries->where('source_type', $type)->pluck('source_id')->filter()->unique()->all();
        $contexts = [];

        foreach (ReceiptVoucher::whereIn('id', $idsFor('receipt_voucher'))->get() as $v) {
            $contexts['receipt_voucher:'.$v->id] = ['type' => 'receipt', 'number' => $v->voucher_number, 'party' => $v->payer_name];
        }

        foreach (PaymentVoucher::whereIn('id', $idsFor('payment_voucher'))->get() as $v) {
            $contexts['payment_voucher:'.$v->id] = ['type' => 'payment', 'number' => $v->voucher_number, 'party' => $v->payee_name];
        }

        foreach (Expense::with('category')->whereIn('id', $idsFor('expense'))->get() as $e) {
            $contexts['expense:'.$e->id] = ['type' => 'expense', 'number' => $e->reference, 'party' => $e->vendor_name ?: ($e->description ?: __('Expense')), 'category' => $e->category?->name];
        }

        foreach (Income::whereIn('id', $idsFor('income'))->get() as $i) {
            $contexts['income:'.$i->id] = ['type' => 'income', 'number' => $i->reference, 'party' => $i->payer_name ?: ($i->description ?: __('Income'))];
        }

        foreach (InvoicePayment::with('invoice.client')->whereIn('id', $idsFor('invoice_payment'))->get() as $p) {
            $contexts['invoice_payment:'.$p->id] = ['type' => 'invoice_payment', 'number' => $p->invoice?->invoice_number, 'party' => $p->invoice?->client?->name];
        }

        foreach (BankTransfer::with('fromAccount', 'toAccount')->whereIn('id', $idsFor('bank_transfer'))->get() as $t) {
            $contexts['bank_transfer:'.$t->id] = [
                'type' => $t->kind(),
                'party' => __(':from → :to', ['from' => $t->fromAccount->name, 'to' => $t->toAccount->name]),
            ];
        }

        return $contexts;
    }

    /**
     * summarize() below buckets rows by the exact type strings the
     * document-based reconstruction produces ('receipt', 'payment',
     * 'expense', 'income', 'invoice_payment', 'transfer'/'withdrawal'/
     * 'deposit'). A GL line's source_type uses different vocabulary, and
     * plenty of posting paths (payroll, VAT settlement, POS, cheque
     * clearance, manual entries) use no particular document at all — so
     * map the ones with a direct equivalent, and for everything else
     * bucket by cash direction instead of re-enumerating every possible
     * source_type by name (the same kind of incomplete list that made
     * this statement go missing money in the first place).
     */
    private function summaryBucketFor(?string $sourceType, float $inAmount): string
    {
        return match ($sourceType) {
            'receipt_voucher' => 'receipt',
            'payment_voucher' => 'payment',
            'expense' => 'expense',
            'income' => 'income',
            'invoice_payment' => 'invoice_payment',
            'bank_transfer' => 'transfer',
            default => $inAmount > 0 ? 'income' : 'expense',
        };
    }

    /**
     * "i am unable to calculate the expenses" — summary tiles derived
     * from the same filtered $rows the table itself shows, rather than
     * all-time totals that ignore whatever account/date filter narrowed
     * the ledger.
     */
    public function summarize(Collection $rows): array
    {
        $received = (float) $rows->whereIn('type', ['receipt', 'invoice_payment', 'income'])->sum('in_amount');
        $paidVouchers = (float) $rows->where('type', 'payment')->sum('out_amount');
        $expensesTotal = (float) $rows->where('type', 'expense')->sum('out_amount');
        $transferred = (float) $rows->whereIn('type', ['withdrawal', 'deposit', 'transfer'])->sum('out_amount');

        $byType = $rows->groupBy('type')->map(fn ($group, $type) => [
            'type' => $type,
            'count' => $group->count(),
            'in' => (float) $group->sum('in_amount'),
            'out' => (float) $group->sum('out_amount'),
        ])->values();

        $expenseByCategory = $rows->where('type', 'expense')
            ->groupBy(fn (array $row) => $row['category'] ?: __('Uncategorized'))
            ->map(fn ($group, $category) => [
                'category' => $category,
                'count' => $group->count(),
                'total' => (float) $group->sum('out_amount'),
            ])
            ->sortByDesc('total')
            ->values();

        return [
            'received' => $received,
            'paid' => $paidVouchers + $expensesTotal,
            'paid_vouchers' => $paidVouchers,
            'expenses' => $expensesTotal,
            'transferred' => $transferred,
            'net' => $received - ($paidVouchers + $expensesTotal),
            'by_type' => $byType,
            'expense_by_category' => $expenseByCategory,
        ];
    }
}
