<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Attachment;
use App\Models\JournalEntry;
use App\Support\ListSearch;
use App\Services\MpdfRenderer;
use App\Support\RecordRetentionPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class JournalController extends Controller
{
    use EnforcesStorageQuota, ExportsCsv, ResolvesPerPage;

    /**
     * Columns a user can actually sort the journal by — not just the
     * default newest-first order — so a specific entry (or the biggest/
     * smallest, or everything from one source) is easy to find instead of
     * paging through everything in date order.
     */
    private const SORTABLE_COLUMNS = ['entry_number', 'entry_date', 'source_type', 'total_debit'];

    public function index(Request $request)
    {
        $company = Auth::user()->company;

        $sort = in_array($request->query('sort'), self::SORTABLE_COLUMNS, true) ? $request->query('sort') : 'entry_date';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';

        $filtered = $company->journalEntries()
            ->withSum('lines as total_debit', 'debit')
            ->withSum('lines as total_credit', 'credit')
            ->when($request->filled('source_type'), fn ($q) => $q->where('source_type', $request->query('source_type')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('entry_date', '>=', $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('entry_date', '<=', $request->query('to')))
            ->tap(fn ($q) => $this->applySearch($q, (string) $request->query('search', '')))
            ->orderBy($sort, $direction)
            ->orderByDesc('id');

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('journal-entries.csv',
                [__('Entry'), __('Date'), __('Description'), __('Source'), __('Debit'), __('Credit')],
                $filtered->get()->map(fn (JournalEntry $entry) => [
                    $entry->entry_number, $entry->entry_date->format('Y-m-d'), $entry->description,
                    $entry->source_type, number_format((float) $entry->total_debit, 2, '.', ''), number_format((float) $entry->total_credit, 2, '.', ''),
                ]));
        }

        if ($request->query('export') === 'pdf') {
            $entries = $filtered->get();
            $pdf = app(MpdfRenderer::class)->render('user.journals.pdf.index', [
                'company' => $company, 'entries' => $entries,
                'from' => $request->query('from'), 'to' => $request->query('to'),
                'totalDebit' => (float) $entries->sum('total_debit'), 'totalCredit' => (float) $entries->sum('total_credit'),
                'template' => $company->defaultTemplateFor('journal_entries'),
            ]);

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="journal-entries.pdf"']);
        }

        $entries = $filtered->paginate($this->resolvePerPage($request, 25))->withQueryString();
        $sourceTypes = $company->journalEntries()->distinct()->pluck('source_type');

        return view('user.journals.index', compact('entries', 'sourceTypes'));
    }

    /**
     * Free-text search over the whole journal (not just the visible page):
     * entry number, description, source, any line's memo, any line's
     * account code/name, or an exact debit/credit amount. Every word must
     * match something, so a pasted full description works.
     */
    private function applySearch($query, string $term): void
    {
        $term = trim(preg_replace('/\s+/u', ' ', $term));

        if ($term === '') {
            return;
        }

        foreach (explode(' ', $term) as $word) {
            $like = ListSearch::likePattern($word);
            $amount = is_numeric(str_replace(',', '', $word)) ? (float) str_replace(',', '', $word) : null;

            $query->where(function ($q) use ($like, $amount) {
                foreach (['entry_number', 'description', 'source_type'] as $column) {
                    ListSearch::orLike($q, $column, $like);
                }
                $q->orWhereHas('lines', function ($lq) use ($like, $amount) {
                    $lq->where(function ($inner) use ($like, $amount) {
                        ListSearch::orLike($inner, 'memo', $like);
                        $inner->orWhereHas('account', function ($aq) use ($like) {
                            $aq->where(function ($ainner) use ($like) {
                                foreach (['code', 'name', 'name_ar'] as $column) {
                                    ListSearch::orLike($ainner, $column, $like);
                                }
                            });
                        });
                        if ($amount !== null) {
                            $inner->orWhere('debit', $amount)->orWhere('credit', $amount);
                        }
                    });
                });
            });
        }
    }

    public function show(JournalEntry $journalEntry)
    {
        $journalEntry->load('lines.account', 'lines.costCenter', 'creator', 'attachments');

        $alreadyReversed = $journalEntry->source_type === 'manual' && JournalEntry::where('company_id', $journalEntry->company_id)
            ->where('source_type', 'manual_reversal')
            ->where('source_id', $journalEntry->source_id)
            ->exists();

        return view('user.journals.show', compact('journalEntry', 'alreadyReversed'));
    }

    /**
     * "No attachments on Manual Journal Entries" — see
     * JournalEntry::attachments()'s own docblock. Mirrors
     * ExpenseController::storeAttachment()/destroyAttachment(), including
     * the same 6-year record-retention protection (Saudi VAT Implementing
     * Regulations Article 66) once the entry is past the window a correcting
     * reversal could still plausibly need its evidence for.
     */
    public function storeAttachment(Request $request, JournalEntry $journalEntry)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($journalEntry->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');
        $journalEntry->attachments()->create([
            'company_id' => $journalEntry->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('journal-entry-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(JournalEntry $journalEntry, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === JournalEntry::class && $attachment->attachable_id === $journalEntry->id, 404);

        if (RecordRetentionPolicy::isWithinRetentionWindow($journalEntry->entry_date)) {
            return back()->withErrors(['attachment' => __('This entry is within the :years-year record retention period required by Saudi VAT law — its attachments cannot be removed.', ['years' => RecordRetentionPolicy::RETENTION_YEARS])]);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }

    public function ledger(Request $request)
    {
        $company = Auth::user()->company;
        $accounts = $company->accounts()->orderBy('code')->get();
        $account = null;
        $lines = collect();
        $openingBalance = 0.0;

        if ($request->filled('account_id')) {
            $account = $accounts->firstWhere('id', (int) $request->query('account_id'));
        }
        $account ??= $accounts->first();

        // "the account ledger... gets progressively slower" — browsing
        // the one account most likely to carry real history (a main bank
        // account, the AR/AP control account) with no date filter at all
        // used to load every line ever posted to it in a single query,
        // sorted in PHP — exactly the busiest account in the company, and
        // exactly the page a user lands on with no filter chosen yet.
        // Defaulting to the current fiscal year when neither from/to is
        // given keeps that default view bounded without changing what an
        // explicit date range already does (including widening it back
        // to "everything" with an old enough from date).
        $usingDefaultRange = ! $request->filled('from') && ! $request->filled('to');
        $from = $request->query('from') ?: ($usingDefaultRange ? $company->fiscalYearStartFor(now())->toDateString() : null);
        $to = $request->query('to') ?: ($usingDefaultRange ? now()->toDateString() : null);

        if ($account) {
            $query = $account->journalEntryLines()->with('journalEntry');

            if ($from) {
                $openingDebit = (clone $query)->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $from))->sum('debit');
                $openingCredit = (clone $query)->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $from))->sum('credit');
                $openingBalance = $account->normal_balance === 'debit' ? $openingDebit - $openingCredit : $openingCredit - $openingDebit;
                $query->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '>=', $from));
            }

            if ($to) {
                $query->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $to));
            }

            $lines = $query->get()->sortBy(fn ($l) => $l->journalEntry->entry_date.'-'.$l->id);

            $running = $openingBalance;
            $lines = $lines->map(function ($line) use (&$running, $account) {
                $running += $account->normal_balance === 'debit' ? ($line->debit - $line->credit) : ($line->credit - $line->debit);
                $line->running_balance = $running;

                return $line;
            });
        }

        $closingBalance = $lines->isNotEmpty() ? $lines->last()->running_balance : $openingBalance;

        if ($request->query('export') === 'csv' && $account) {
            $rows = $lines->map(fn ($line) => [
                $line->journalEntry->entry_date->format('Y-m-d'), $line->journalEntry->entry_number, $line->journalEntry->description,
                $line->debit > 0 ? number_format($line->debit, 2, '.', '') : '', $line->credit > 0 ? number_format($line->credit, 2, '.', '') : '',
                number_format($line->running_balance, 2, '.', ''),
            ]);
            $rows->prepend([__('Opening balance'), '', '', '', '', number_format($openingBalance, 2, '.', '')]);

            return $this->csvResponse('account-ledger-'.$account->code.'.csv',
                [__('Date'), __('Entry'), __('Description'), __('Debit'), __('Credit'), __('Balance')], $rows);
        }

        if ($request->query('export') === 'pdf' && $account) {
            $pdf = app(MpdfRenderer::class)->render('user.journals.pdf.ledger', [
                'company' => $company, 'account' => $account, 'lines' => $lines,
                'openingBalance' => $openingBalance, 'closingBalance' => $closingBalance,
                'from' => $request->query('from'), 'to' => $request->query('to'),
                'template' => $company->defaultTemplateFor('account_ledger'),
            ]);

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="account-ledger-'.$account->code.'.pdf"']);
        }

        return view('user.journals.ledger', compact('company', 'accounts', 'account', 'lines', 'openingBalance', 'usingDefaultRange', 'from', 'to'));
    }
}
