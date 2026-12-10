<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\JournalEntry;
use App\Models\PendingManualJournalEntry;
use App\Services\Accounting\LedgerPostingService;
use App\Support\CsvImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Bulk-load manual journal entries from a CSV (opening balances, migrated
 * history, month-end batches). One CSV row is one journal line; rows sharing
 * a `reference` form one entry. Each entry is all-or-nothing: it must balance,
 * use active accounts (by code), and fall outside any locked period, or it is
 * skipped and reported while the others still import. Entries at/above the
 * company's manual-journal approval threshold go to the same approval queue as
 * the form — importing is not a way around that control.
 */
class JournalImportController extends Controller
{
    public function show()
    {
        return view('user.journals.import');
    }

    public function template()
    {
        $csv = "reference,date,description,account_code,debit,credit,memo\n"
            ."OB-1,2026-01-01,Opening balances,1000,50000,,Cash on hand\n"
            ."OB-1,2026-01-01,Opening balances,3000,,50000,Owner's capital\n"
            ."ACC-7,2026-01-31,January rent accrual,5200,2500,,\n"
            ."ACC-7,2026-01-31,January rent accrual,2000,,2500,\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="journal-entries-template.csv"',
        ]);
    }

    public function import(Request $request, LedgerPostingService $ledger)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt']]);

        $company = Auth::user()->company;
        $accounts = Account::where('company_id', $company->id)->where('is_active', true)->get()->keyBy('code');
        $groups = [];
        $errors = [];

        foreach (CsvImporter::parse($request->file('file')) as $index => $row) {
            $line = $index + 2;
            $reference = trim($row['reference'] ?? '');
            if ($reference === '') {
                $errors[] = __('Row :line: skipped — no reference (rows with the same reference form one entry).', ['line' => $line]);

                continue;
            }
            $groups[$reference][] = $row + ['_line' => $line];
        }

        $imported = 0;
        $pending = 0;

        foreach ($groups as $reference => $rows) {
            try {
                [$date, $description, $lines] = $this->buildEntry($reference, $rows, $accounts);
                $total = round(array_sum(array_column($lines, 'debit')), 2);
                $tag = '['.$reference.'] '.$description;

                if (JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->where('description', $tag)->whereDate('entry_date', $date)->exists()) {
                    throw new InvalidArgumentException(__('already imported (an entry with this reference, date and description exists).'));
                }

                if ($company->manualJournalRequiresApproval($total)) {
                    PendingManualJournalEntry::create([
                        'company_id' => $company->id, 'entry_date' => $date, 'description' => $tag, 'lines' => $lines,
                        'total' => $total, 'status' => 'pending_approval', 'created_by' => Auth::id(),
                    ]);
                    $pending++;
                } else {
                    DB::transaction(fn () => $ledger->postManual($company, $tag, Carbon::parse($date), $lines));
                }
                $imported++;
            } catch (PeriodLockedException|InvalidArgumentException $e) {
                $errors[] = __('Entry :ref: :error', ['ref' => $reference, 'error' => $e->getMessage()]);
            }
        }

        if ($pending > 0) {
            $errors[] = __(':count entr(ies) were at or above your approval threshold and were sent to Pending approvals instead of being posted.', ['count' => $pending]);
        }

        AuditLog::record('journal_entry.import', null, __(':count journal entr(ies) imported via CSV', ['count' => $imported]));

        return redirect()->route('app.journals.import')->with('import_result', [
            'imported' => $imported, 'total' => count($groups), 'errors' => $errors, 'label' => __('entr(ies)'),
        ]);
    }

    /**
     * @return array{0: string, 1: string, 2: array<int, array<string, mixed>>}
     */
    private function buildEntry(string $reference, array $rows, $accounts): array
    {
        $date = null;
        $description = null;
        $lines = [];

        foreach ($rows as $row) {
            $n = $row['_line'];

            try {
                $rowDate = Carbon::parse($row['date'] ?? '')->toDateString();
            } catch (\Throwable) {
                throw new InvalidArgumentException(__('row :line has no valid date.', ['line' => $n]));
            }
            $date ??= $rowDate;
            if ($rowDate !== $date) {
                throw new InvalidArgumentException(__('row :line has a different date from the rest of the entry.', ['line' => $n]));
            }
            $description ??= trim($row['description'] ?? '');

            $account = $accounts->get(trim($row['account_code'] ?? ''));
            if (! $account) {
                throw new InvalidArgumentException(__('row :line: account ":code" was not found or is inactive.', ['line' => $n, 'code' => $row['account_code'] ?? '']));
            }

            $debit = $this->amount($row['debit'] ?? '', $n);
            $credit = $this->amount($row['credit'] ?? '', $n);
            if ($debit > 0 && $credit > 0) {
                throw new InvalidArgumentException(__('row :line has both a debit and a credit.', ['line' => $n]));
            }
            if ($debit == 0 && $credit == 0) {
                continue;
            }

            $lines[] = ['account_id' => $account->id, 'debit' => $debit, 'credit' => $credit, 'memo' => ($row['memo'] ?? '') !== '' ? mb_substr($row['memo'], 0, 255) : null];
        }

        if ($description === null || $description === '') {
            throw new InvalidArgumentException(__('it has no description.'));
        }
        if (count($lines) < 2) {
            throw new InvalidArgumentException(__('it needs at least two lines with an amount.'));
        }

        $debit = round(array_sum(array_column($lines, 'debit')), 2);
        $credit = round(array_sum(array_column($lines, 'credit')), 2);
        if (abs($debit - $credit) > 0.01) {
            throw new InvalidArgumentException(__('debits (:debit) do not equal credits (:credit).', ['debit' => number_format($debit, 2), 'credit' => number_format($credit, 2)]));
        }

        return [$date, mb_substr($description, 0, 480), $lines];
    }

    private function amount(string $value, int $line): float
    {
        $value = str_replace(',', '', trim($value));
        if ($value === '') {
            return 0.0;
        }
        if (! is_numeric($value) || (float) $value < 0) {
            throw new InvalidArgumentException(__('row :line has an invalid amount ":value".', ['line' => $line, 'value' => $value]));
        }

        return round((float) $value, 2);
    }
}
