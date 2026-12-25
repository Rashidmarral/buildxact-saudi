<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Command-line twin of Expenses → New for a batch of payments that were already
 * made in cash and are only now being written up from paper payment vouchers.
 * Each row becomes a real expense — numbered, categorised, paid from the chosen
 * cash or bank account and posted to the ledger on the date of the voucher —
 * through the same model and the same ledger posting as the screen, so the
 * accounting lock date, the entry description and the audit log behave exactly
 * as if the expense had been typed in, which raw database inserts would not do.
 *
 * Re-running is safe: a row that is already recorded (same account, date, payee,
 * amount and description) is skipped, which also lets a row whose date was not
 * known yet be added later without touching the others.
 *
 * The expenses are recorded as approved — the money has already been paid — so
 * they do not go through the approval step that an expense typed in over the
 * threshold would.
 */
class RecordCashExpenses extends Command
{
    protected $signature = 'expenses:record-cash
        {company : Company id, slug or exact name}
        {--cash-account= : Name (or id) of the cash or bank account the money was paid from}
        {--category= : Name of the expense category (default: Salaries & Wages)}
        {--tax=exempt : Tax category of each expense: exempt, zero_rated or standard_15}
        {--row=* : One payment as "YYYY-MM-DD;paid to;amount;description". Leave the date empty if it is not known yet; that row is skipped}
        {--apply : Record the expenses (default is a preview)}';

    protected $description = 'Record a batch of already-paid cash expenses (for example salary vouchers) on their voucher dates';

    public function handle(LedgerPostingService $ledger): int
    {
        $reference = trim((string) $this->argument('company'));
        $matches = Company::query()
            ->where(fn ($q) => $q->where('slug', $reference)->orWhereRaw('lower(name) = ?', [mb_strtolower($reference)])
                ->when(ctype_digit($reference), fn ($q) => $q->orWhere('id', (int) $reference)))
            ->get();

        if ($matches->isEmpty()) {
            return $this->refuse("No company found for \"{$reference}\".");
        }
        if ($matches->count() > 1) {
            return $this->refuse("More than one company matches \"{$reference}\" ({$matches->map(fn ($c) => "#{$c->id} {$c->name}")->implode(', ')}). Use the company id instead.");
        }
        $company = $matches->first();

        $cash = $this->cashAccount($company, trim((string) $this->option('cash-account')));
        if (! $cash) {
            return self::FAILURE;
        }

        $category = $this->category($company, trim((string) $this->option('category')) ?: 'Salaries & Wages');
        if (! $category) {
            return self::FAILURE;
        }

        $tax = (string) $this->option('tax');
        if (! in_array($tax, Expense::TAX_CATEGORIES, true)) {
            return $this->refuse('--tax must be one of: '.implode(', ', Expense::TAX_CATEGORIES).'.');
        }

        $rows = $this->parseRows((array) $this->option('row'));
        if ($rows === null) {
            return self::FAILURE;
        }

        $this->info("{$company->name} — paid from {$cash->name} ({$cash->type}), category {$category->name}".($category->linkedAccount ? ", posts to {$category->linkedAccount->code} {$category->linkedAccount->name}" : ', no linked account so it posts to the default operating-expenses account').', tax: '.$tax.'.');

        $table = [];
        $todo = [];
        $locked = [];
        $total = 0.0;
        foreach ($rows as $i => $row) {
            $status = 'will record';
            if ($row['date'] === null) {
                $status = 'no date yet — skipped';
            } elseif ($existing = $this->existing($company, $cash, $row)) {
                $status = "already recorded ({$existing->expense_number}) — skipped";
            } elseif ($company->accounting_lock_date && Carbon::parse($row['date'])->startOfDay()->lte($company->accounting_lock_date)) {
                $status = 'books locked through '.Carbon::parse($company->accounting_lock_date)->toDateString().' — will be refused';
                $locked[$i] = $row;
            } else {
                $todo[$i] = $row;
                $total += $row['amount'];
            }
            $table[] = [$i + 1, $row['date'] ?? '—', $row['payee'], number_format($row['amount'], 2), $row['description'], $status];
        }
        $this->table(['#', 'Date', 'Paid to', 'Amount', 'Description', 'Result'], $table);
        $this->line(sprintf('  To record now: %d payment(s), %s in total.', count($todo), number_format($total, 2)));

        $balance = $cash->currentBalance();
        $this->line(sprintf('  %s balance today: %s; after these: %s.', $cash->name, number_format($balance, 2), number_format($balance - $total, 2)));
        if ($balance - $total < -0.005) {
            $this->warn("Check: {$cash->name} would go negative. Is the cash you paid from recorded in it (for example the bank-to-cash transfer)?");
        }

        if (! $this->option('apply')) {
            $this->warn('Preview only — nothing was written. Take a database backup, then re-run with --apply.');

            return self::SUCCESS;
        }

        $recorded = 0;
        $failed = [];
        foreach ($todo as $i => $row) {
            try {
                $expense = DB::transaction(function () use ($company, $cash, $category, $tax, $row, $ledger) {
                    // Same arithmetic as the Expenses screen: only a 15% expense has VAT inside the amount.
                    $rate = Expense::taxRateFor($tax);
                    $vat = round($row['amount'] * $rate / (100 + $rate), 2);

                    $expense = Expense::create([
                        'company_id' => $company->id,
                        'expense_category_id' => $category->id,
                        'bank_account_id' => $cash->id,
                        'vendor_name' => $row['payee'],
                        'description' => $row['description'],
                        'gross_amount' => $row['amount'],
                        'amount' => round($row['amount'] - $vat, 2),
                        'vat_amount' => $vat,
                        'tax_category' => $tax,
                        'expense_date' => $row['date'],
                        'status' => 'approved',
                        'approved_at' => now(),
                    ]);

                    $ledger->postExpense($expense);

                    return $expense;
                });

                AuditLog::record('expense.create', $expense, __('Recorded cash expense :number for :payee (:amount)', [
                    'number' => $expense->expense_number, 'payee' => $row['payee'], 'amount' => number_format($row['amount'], 2),
                ]), null, null, null, $company->id);

                $recorded++;
            } catch (\Throwable $e) {
                // The row's transaction rolled back, so nothing half-recorded is left behind.
                $failed[] = 'row '.($i + 1)." ({$row['date']}, {$row['payee']}, ".number_format($row['amount'], 2)."): {$e->getMessage()}";
            }
        }

        // A row dated inside the locked period is never attempted; say so loudly rather than leave it
        // to be noticed in the table above, and exit with a failure so a script or a skim cannot miss it.
        foreach ($locked as $i => $row) {
            $failed[] = 'row '.($i + 1)." ({$row['date']}, {$row['payee']}, ".number_format($row['amount'], 2).'): the books are locked through '.Carbon::parse($company->accounting_lock_date)->toDateString().'.';
        }

        $this->info("Recorded {$recorded} expense(s).");
        foreach ($failed as $line) {
            $this->error("Not recorded — {$line}");
        }
        if ($failed) {
            $this->warn('Fix the cause (for example move the accounting lock date) and run the same command again; rows that are already recorded are skipped.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<int, array{date: ?string, payee: string, amount: float, description: string}>|null */
    private function parseRows(array $raw): ?array
    {
        if ($raw === []) {
            $this->error('Give at least one --row="YYYY-MM-DD;paid to;amount;description".');

            return null;
        }

        $rows = [];
        $seen = [];
        foreach (array_values($raw) as $n => $line) {
            $parts = array_map('trim', explode(';', (string) $line));
            if (count($parts) !== 4) {
                $this->error('Row '.($n + 1).': expected 4 parts separated by ";" (date;paid to;amount;description), got '.count($parts).".");

                return null;
            }
            [$date, $payee, $amount, $description] = $parts;

            if ($date !== '') {
                try {
                    $parsed = Carbon::createFromFormat('!Y-m-d', $date);
                } catch (\Throwable) {
                    $parsed = false;
                }
                if (! $parsed || $parsed->format('Y-m-d') !== $date) {
                    $this->error('Row '.($n + 1).": the date \"{$date}\" is not a real date in the form YYYY-MM-DD (for example 2026-02-28).");

                    return null;
                }
            }
            if ($payee === '' || $description === '') {
                $this->error('Row '.($n + 1).': "paid to" and the description cannot be empty.');

                return null;
            }
            if (! is_numeric($amount) || (float) $amount < 0.01 || (float) $amount > 999999999) {
                $this->error('Row '.($n + 1).": the amount \"{$amount}\" must be a positive number.");

                return null;
            }

            $key = implode('|', [$date, mb_strtolower($payee), round((float) $amount, 2), mb_strtolower($description)]);
            if (isset($seen[$key])) {
                $this->error('Row '.($n + 1).' is the same as row '.$seen[$key].' (same date, payee, amount and description). Remove one, or make the description different if it really is a second payment.');

                return null;
            }
            $seen[$key] = $n + 1;

            $rows[] = ['date' => $date === '' ? null : $date, 'payee' => $payee, 'amount' => round((float) $amount, 2), 'description' => $description];
        }

        return $rows;
    }

    private function existing(Company $company, BankAccount $cash, array $row): ?Expense
    {
        return Expense::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('bank_account_id', $cash->id)
            ->whereDate('expense_date', $row['date'])->where('vendor_name', $row['payee'])->where('description', $row['description'])
            ->where('gross_amount', $row['amount'])->where('status', '!=', 'rejected')
            ->first();
    }

    private function cashAccount(Company $company, string $name): ?BankAccount
    {
        if ($name === '') {
            $this->error('--cash-account is required: the name (or id) of the cash or bank account the money was paid from.');

            return null;
        }

        $accounts = BankAccount::withoutGlobalScopes()->where('company_id', $company->id)
            ->where(fn ($q) => $q->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when(ctype_digit($name), fn ($q) => $q->orWhere('id', (int) $name)))
            ->get();

        if ($accounts->isEmpty()) {
            $this->error("No cash or bank account named \"{$name}\" in {$company->name}. Available: ".(BankAccount::withoutGlobalScopes()->where('company_id', $company->id)->pluck('name')->implode(', ') ?: 'none').'.');

            return null;
        }
        if ($accounts->count() > 1) {
            $this->error("More than one account matches \"{$name}\" ({$accounts->map(fn ($a) => "#{$a->id} {$a->name}")->implode(', ')}). Use the id instead.");

            return null;
        }
        $account = $accounts->first();
        if (! $account->is_active) {
            $this->error("{$account->name} is not active.");

            return null;
        }
        return $account;
    }

    private function category(Company $company, string $name): ?ExpenseCategory
    {
        $categories = ExpenseCategory::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])->where('is_active', true)->get();

        if ($categories->isEmpty()) {
            $this->error("No active expense category named \"{$name}\" in {$company->name}. Available: ".(ExpenseCategory::withoutGlobalScopes()->where('company_id', $company->id)->where('is_active', true)->pluck('name')->implode(', ') ?: 'none').'.');

            return null;
        }
        if ($categories->count() > 1) {
            $this->error("More than one active category is named \"{$name}\".");

            return null;
        }

        return $categories->first()->load('linkedAccount');
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
