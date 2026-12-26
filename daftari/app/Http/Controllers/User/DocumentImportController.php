<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\ImportBatch;
use App\Models\InvoicePayment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Services\Accounting\LedgerPostingService;
use App\Support\CsvImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Brings open documents over from another system: sales invoices, supplier
 * bills, and customer payments against imported or existing invoices.
 *
 * Two steps, so nothing is written until the user has seen the result: the
 * upload is fully checked and shown as a preview (what will import, what
 * will be skipped and why); "Confirm import" then posts the good documents,
 * each in its own transaction so one bad document can't take the rest down.
 *
 * Imported invoices are marked `is_imported` and never go to ZATCA — they
 * were already issued (and reported) in the previous system.
 */
class DocumentImportController extends Controller
{
    private const TYPES = ['invoices', 'bills', 'payments'];

    private const MAX_DOCS = 500;

    public function show(Request $request)
    {
        $type = $this->type($request->query('type', 'invoices'));

        return view('user.document-import.index', [
            'type' => $type, 'columns' => $this->columns($type),
            'batches' => ImportBatch::where('type', $type)->latest()->limit(10)->get(),
        ]);
    }

    public function template(string $type)
    {
        $type = $this->type($type);
        $csv = match ($type) {
            'invoices' => "invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nOLD-1001,Acme Trading,2026-01-10,2026-02-09,Consulting,2,1500,15\nOLD-1001,Acme Trading,2026-01-10,2026-02-09,Travel,1,300,15\nOLD-1002,C-0007,2026-01-15,,Supplies,10,45.50,15\n",
            'bills' => "bill_number,supplier,bill_date,due_date,description,quantity,unit_price,vat_rate,supplier_reference\nB-501,Gulf Supplies,2026-01-05,2026-02-04,Office chairs,4,320,15,INV-8841\n",
            'payments' => "invoice_number,paid_at,amount,method,reference,bank_account\nOLD-1001,2026-02-01,1000,bank_transfer,TRX-22,Main Bank\n",
        };

        return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="import-'.$type.'-template.csv"']);
    }

    /** Step 1: parse and validate everything, write nothing. */
    public function preview(Request $request)
    {
        $data = $request->validate(['type' => ['required', 'in:'.implode(',', self::TYPES)], 'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);
        $this->type($data['type']);
        $company = Auth::user()->company;
        $rows = CsvImporter::parse($request->file('file'));

        [$docs, $errors] = match ($data['type']) {
            'invoices' => $this->planInvoices($rows, $company),
            'bills' => $this->planBills($rows, $company),
            'payments' => $this->planPayments($rows, $company),
        };

        if (count($docs) > self::MAX_DOCS) {
            return back()->withErrors(['file' => __('A file can hold at most :max documents. Split it and import in parts.', ['max' => self::MAX_DOCS])]);
        }

        $token = Str::random(32);
        Cache::put($this->cacheKey($token), ['type' => $data['type'], 'company_id' => $company->id, 'user_id' => Auth::id(), 'docs' => $docs], now()->addMinutes(30));

        return view('user.document-import.preview', ['type' => $data['type'], 'token' => $token, 'docs' => $docs, 'problems' => $errors]);
    }

    /** Step 2: post what the preview showed. */
    public function commit(Request $request, LedgerPostingService $ledger)
    {
        $token = (string) $request->validate(['token' => ['required', 'string', 'size:32']])['token'];
        $plan = Cache::get($this->cacheKey($token));
        $company = Auth::user()->company;

        if (! $plan || $plan['company_id'] !== $company->id || $plan['user_id'] !== Auth::id()) {
            return redirect()->route('app.document-import.show')->withErrors(['file' => __('This preview has expired. Upload the file again.')]);
        }

        $this->type($plan['type']);
        Cache::forget($this->cacheKey($token));
        $done = 0;
        $failed = [];
        $batch = ImportBatch::create(['company_id' => $company->id, 'user_id' => Auth::id(), 'type' => $plan['type']]);

        foreach ($plan['docs'] as $doc) {
            try {
                DB::transaction(fn () => match ($plan['type']) {
                    'invoices' => $this->postInvoice($doc, $company, $ledger, $batch),
                    'bills' => $this->postBill($doc, $company, $ledger, $batch),
                    'payments' => $this->postPayment($doc, $ledger, $batch),
                });
                $done++;
            } catch (PeriodLockedException $e) {
                $failed[] = $doc['key'].': '.__('falls in a locked accounting period.');
            } catch (\Throwable $e) {
                $failed[] = $doc['key'].': '.$e->getMessage();
            }
        }

        if ($done === 0) {
            $batch->delete();
        } else {
            $batch->update(['documents_count' => $done]);
        }

        AuditLog::record('document_import', null, __('Imported :count :type from CSV', ['count' => $done, 'type' => $plan['type']]));

        return redirect()->route('app.document-import.show', ['type' => $plan['type']])
            ->with('status', __(':count imported.', ['count' => $done]).($failed ? ' '.__(':n skipped at posting time — see below.', ['n' => count($failed)]) : ''))
            ->with('import_failures', $failed);
    }

    /**
     * Take back an import. Payments come out first (ledger posting removed),
     * invoices and bills are cancelled/voided with a reversing entry. Anything
     * that has since moved on — an invoice that now has a payment, a bill that
     * has been paid, a locked period — is left alone and reported.
     */
    public function undo(ImportBatch $batch, LedgerPostingService $ledger)
    {
        $this->type($batch->type);
        abort_if($batch->undone_at, 404);
        $company = Auth::user()->company;
        $skipped = [];
        $undone = 0;

        if ($batch->type === 'payments') {
            foreach (InvoicePayment::where('import_batch_id', $batch->id)->get() as $payment) {
                $invoice = Invoice::find($payment->invoice_id);
                try {
                    DB::transaction(function () use ($payment, $invoice, $ledger, $company) {
                        $ledger->deletePosting($company, 'invoice_payment', $payment->id);
                        $payment->delete();
                        if ($invoice) {
                            $invoice->amount_paid = $invoice->invoicePayments()->sum('amount');
                            $invoice->status = $invoice->isFullyPaid() ? 'paid' : ($invoice->amount_paid > 0 ? 'partially_paid' : 'sent');
                            $invoice->save();
                        }
                    });
                    $undone++;
                } catch (\Throwable $e) {
                    $skipped[] = ($invoice?->invoice_number ?? '#'.$payment->id).': '.($e instanceof PeriodLockedException ? __('falls in a locked accounting period.') : $e->getMessage());
                }
            }
        } elseif ($batch->type === 'invoices') {
            foreach (Invoice::where('import_batch_id', $batch->id)->where('status', '!=', 'cancelled')->get() as $invoice) {
                if ($invoice->invoicePayments()->exists() || (float) $invoice->amount_paid > 0) {
                    $skipped[] = $invoice->invoice_number.': '.__('has payments — remove them first.');

                    continue;
                }
                try {
                    DB::transaction(function () use ($invoice, $ledger) {
                        $invoice->status = 'cancelled';
                        $invoice->save();
                        $ledger->reverse($invoice->company, 'invoice', $invoice->id, __('Invoice :number cancelled', ['number' => $invoice->invoice_number]));
                    });
                    $undone++;
                } catch (\Throwable $e) {
                    $skipped[] = $invoice->invoice_number.': '.($e instanceof PeriodLockedException ? __('falls in a locked accounting period.') : $e->getMessage());
                }
            }
        } else {
            foreach (Bill::where('import_batch_id', $batch->id)->where('status', '!=', 'void')->get() as $bill) {
                if ($bill->billPayments()->exists() || (float) $bill->amount_paid > 0) {
                    $skipped[] = $bill->bill_number.': '.__('has payments — remove them first.');

                    continue;
                }
                try {
                    DB::transaction(function () use ($bill, $ledger) {
                        $bill->status = 'void';
                        $bill->save();
                        $ledger->reverse($bill->company, 'bill', $bill->id, __('Bill :number voided', ['number' => $bill->bill_number]));
                    });
                    $undone++;
                } catch (\Throwable $e) {
                    $skipped[] = $bill->bill_number.': '.($e instanceof PeriodLockedException ? __('falls in a locked accounting period.') : $e->getMessage());
                }
            }
        }

        $batch->update(['undone_count' => $batch->undone_count + $undone, 'undone_at' => $skipped ? null : now()]);
        AuditLog::record('document_import.undo', null, __('Undid an import of :type: :count removed, :skipped left in place', ['type' => $batch->type, 'count' => $undone, 'skipped' => count($skipped)]));

        return redirect()->route('app.document-import.show', ['type' => $batch->type])
            ->with('status', __(':count removed from the books.', ['count' => $undone]).($skipped ? ' '.__(':n could not be undone — see below.', ['n' => count($skipped)]) : ''))
            ->with('import_failures', $skipped);
    }

    // ---------------------------------------------------------------- planning

    private function planInvoices(array $rows, $company): array
    {
        return $this->planGrouped($rows, 'invoice_number', 'issue_date', function (string $key, array $group) use ($company) {
            $client = $this->findParty(Client::class, $group[0]['client'] ?? '', 'client_code');
            if (! $client) {
                return ['error' => __('client ":name" not found (match by client code or exact name).', ['name' => $group[0]['client'] ?? ''])];
            }
            if (Invoice::where('company_id', $company->id)->where('invoice_number', $key)->exists()) {
                return ['error' => __('an invoice with this number already exists.')];
            }

            return $this->buildDoc($key, $group, $company, 'issue_date', $client->id, 'client_id', (int) ($client->payment_terms_days ?? 30), $client->name);
        });
    }

    private function planBills(array $rows, $company): array
    {
        return $this->planGrouped($rows, 'bill_number', 'bill_date', function (string $key, array $group) use ($company) {
            $supplier = $this->findParty(Supplier::class, $group[0]['supplier'] ?? '', 'supplier_code');
            if (! $supplier) {
                return ['error' => __('supplier ":name" not found (match by supplier code or exact name).', ['name' => $group[0]['supplier'] ?? ''])];
            }
            if (Bill::where('company_id', $company->id)->where('bill_number', $key)->exists()) {
                return ['error' => __('a bill with this number already exists.')];
            }

            $doc = $this->buildDoc($key, $group, $company, 'bill_date', $supplier->id, 'supplier_id', 30, $supplier->name);
            if (isset($doc['doc'])) {
                $doc['doc']['supplier_reference'] = trim($group[0]['supplier_reference'] ?? '') ?: null;
            }

            return $doc;
        });
    }

    private function planPayments(array $rows, $company): array
    {
        $docs = [];
        $errors = [];
        $remaining = [];
        $banks = BankAccount::where('company_id', $company->id)->get()->keyBy(fn ($b) => mb_strtolower($b->name));

        foreach ($rows as $i => $row) {
            $line = $i + 2;
            $number = trim($row['invoice_number'] ?? '');
            $invoice = $number !== '' ? Invoice::where('company_id', $company->id)->where('invoice_number', $number)->first() : null;
            $amount = round((float) ($row['amount'] ?? 0), 2);
            $date = $this->date($row['paid_at'] ?? '');

            $problem = match (true) {
                ! $invoice => __('invoice ":n" not found.', ['n' => $number]),
                in_array($invoice->status, ['draft', 'cancelled', 'pending_approval'], true) => __('invoice is :s and cannot take a payment.', ['s' => $invoice->status]),
                $amount <= 0 => __('amount must be more than zero.'),
                ! $date => __('paid_at is not a valid date.'),
                default => null,
            };

            $bank = null;
            if (! $problem && trim($row['bank_account'] ?? '') !== '') {
                $bank = $banks->get(mb_strtolower(trim($row['bank_account'])));
                $problem = $bank ? null : __('bank account ":n" not found.', ['n' => $row['bank_account']]);
            }

            if (! $problem) {
                $remaining[$invoice->id] ??= round($invoice->balanceDue(), 2);
                if ($amount > $remaining[$invoice->id] + 0.01) {
                    $problem = __('amount :a is more than the :b still due on the invoice.', ['a' => number_format($amount, 2), 'b' => number_format($remaining[$invoice->id], 2)]);
                } else {
                    $remaining[$invoice->id] = round($remaining[$invoice->id] - $amount, 2);
                }
            }

            if ($problem) {
                $errors[] = __('Row :line: :problem', ['line' => $line, 'problem' => $problem]);

                continue;
            }

            $docs[] = ['key' => $number.' · '.$date->toDateString(), 'label' => $invoice->client?->name, 'total' => $amount, 'lines' => 1, 'date' => $date->toDateString(),
                'doc' => ['invoice_id' => $invoice->id, 'amount' => $amount, 'paid_at' => $date->toDateString(), 'method' => trim($row['method'] ?? '') ?: 'bank_transfer', 'reference' => trim($row['reference'] ?? '') ?: null, 'bank_account_id' => $bank?->id]];
        }

        return [$docs, $errors];
    }

    /** Groups rows by document number and runs $build on each group. */
    private function planGrouped(array $rows, string $numberColumn, string $dateColumn, \Closure $build): array
    {
        $groups = [];
        $errors = [];

        foreach ($rows as $i => $row) {
            $number = trim($row[$numberColumn] ?? '');
            if ($number === '') {
                $errors[] = __('Row :line: skipped — no :col.', ['line' => $i + 2, 'col' => $numberColumn]);

                continue;
            }
            $groups[$number][] = $row + ['_line' => $i + 2];
        }

        $docs = [];
        foreach ($groups as $key => $group) {
            $result = $build((string) $key, $group);
            if (isset($result['error'])) {
                $errors[] = __(':key: :problem', ['key' => $key, 'problem' => $result['error']]);

                continue;
            }
            $docs[] = $result;
        }

        return [$docs, $errors];
    }

    private function buildDoc(string $key, array $group, $company, string $dateColumn, int $partyId, string $partyColumn, int $termsDays, string $partyName): array
    {
        $date = $this->date($group[0][$dateColumn] ?? '');
        if (! $date) {
            return ['error' => __(':col is missing or not a valid date (use YYYY-MM-DD).', ['col' => $dateColumn])];
        }

        $due = $this->date($group[0]['due_date'] ?? '') ?? $date->copy()->addDays($termsDays);
        if ($due->lt($date)) {
            return ['error' => __('due_date is before the document date.')];
        }

        $defaultVat = TaxRate::defaultRate($company->id);
        $lines = [];
        $total = 0.0;

        foreach ($group as $row) {
            $desc = trim($row['description'] ?? '');
            $qty = (float) ($row['quantity'] ?? 0);
            $price = (float) ($row['unit_price'] ?? -1);
            $vat = trim((string) ($row['vat_rate'] ?? '')) === '' ? (float) $defaultVat : (float) $row['vat_rate'];

            if ($desc === '' || $qty <= 0 || $price < 0 || $vat < 0 || $vat > 100) {
                return ['error' => __('row :line has a missing description, a quantity of 0 or less, or an invalid price or VAT rate.', ['line' => $row['_line']])];
            }

            $lines[] = ['description' => mb_substr($desc, 0, 255), 'quantity' => $qty, 'unit_price' => $price, 'vat_rate' => $vat];
            $total += round($qty * $price * (1 + $vat / 100), 2);
        }

        return ['key' => $key, 'label' => $partyName, 'total' => round($total, 2), 'lines' => count($lines), 'date' => $date->toDateString(),
            'doc' => [$partyColumn => $partyId, 'date' => $date->toDateString(), 'due_date' => $due->toDateString(), 'items' => $lines]];
    }

    // ----------------------------------------------------------------- posting

    private function postInvoice(array $plan, $company, LedgerPostingService $ledger, ImportBatch $batch): void
    {
        $d = $plan['doc'];

        if (Invoice::where('company_id', $company->id)->where('invoice_number', $plan['key'])->exists()) {
            throw new \RuntimeException(__('already imported.'));
        }

        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $d['client_id'], 'branch_id' => $company->default_branch_id, 'created_by' => Auth::id(),
            'invoice_number' => $plan['key'], 'type' => 'standard', 'status' => 'draft', 'issue_date' => $d['date'], 'due_date' => $d['due_date'],
            'currency' => $company->currency, 'discount_type' => 'fixed', 'discount_value' => 0, 'is_imported' => true, 'import_batch_id' => $batch->id,
            'notes' => __('Imported from another system.'),
        ]);

        foreach ($d['items'] as $sort => $row) {
            $line = new InvoiceItem($row + ['invoice_id' => $invoice->id, 'sort_order' => $sort]);
            $line->recalculate();
            $line->save();
        }

        $invoice->refresh()->recalculateTotals();
        $invoice->update(['status' => 'sent']);
        $invoice->capturePartySnapshot();
        $ledger->postInvoiceIssued($invoice);
    }

    private function postBill(array $plan, $company, LedgerPostingService $ledger, ImportBatch $batch): void
    {
        $d = $plan['doc'];

        if (Bill::where('company_id', $company->id)->where('bill_number', $plan['key'])->exists()) {
            throw new \RuntimeException(__('already imported.'));
        }

        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $d['supplier_id'], 'branch_id' => $company->default_branch_id, 'created_by' => Auth::id(),
            'bill_number' => $plan['key'], 'supplier_reference' => $d['supplier_reference'] ?? null, 'import_batch_id' => $batch->id, 'status' => 'draft',
            'bill_date' => $d['date'], 'due_date' => $d['due_date'], 'currency' => $company->currency, 'discount_type' => 'fixed', 'discount_value' => 0,
            'notes' => __('Imported from another system.'),
        ]);

        foreach ($d['items'] as $sort => $row) {
            $line = new BillItem($row + ['bill_id' => $bill->id, 'sort_order' => $sort]);
            $line->recalculate();
            $line->save();
        }

        $bill->refresh()->recalculateTotals();
        $bill->update(['status' => 'posted']);
        $ledger->postBillPosted($bill);
    }

    private function postPayment(array $plan, LedgerPostingService $ledger, ImportBatch $batch): void
    {
        $d = $plan['doc'];
        $invoice = Invoice::whereKey($d['invoice_id'])->lockForUpdate()->firstOrFail();

        if ((float) $d['amount'] > max($invoice->balanceDue(), 0.0) + 0.01) {
            throw new \RuntimeException(__('more than the invoice balance now due.'));
        }

        $payment = $invoice->invoicePayments()->create([
            'amount' => $d['amount'], 'paid_at' => $d['paid_at'], 'method' => $d['method'], 'reference' => $d['reference'], 'bank_account_id' => $d['bank_account_id'], 'import_batch_id' => $batch->id,
        ]);
        $invoice->amount_paid = $invoice->invoicePayments()->sum('amount');
        $invoice->status = $invoice->isFullyPaid() ? 'paid' : 'partially_paid';
        $invoice->save();
        $ledger->postInvoicePayment($payment);
    }

    // ----------------------------------------------------------------- helpers

    private function findParty(string $model, string $value, string $codeColumn)
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return $model::whereRaw('lower('.$codeColumn.') = ?', [mb_strtolower($value)])->first()
            ?? $model::whereRaw('lower(name) = ?', [mb_strtolower($value)])->first();
    }

    private function date(?string $value): ?Carbon
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function columns(string $type): array
    {
        return match ($type) {
            'invoices' => [['invoice_number', __('Invoice number (groups lines)'), true], ['client', __('Client code or exact name'), true], ['issue_date', __('Issue date (YYYY-MM-DD)'), true], ['due_date', __('Due date (defaults to client terms)'), false], ['description', __('Line description'), true], ['quantity', __('Quantity'), true], ['unit_price', __('Unit price'), true], ['vat_rate', __('VAT % (defaults to your standard rate)'), false]],
            'bills' => [['bill_number', __('Bill number (groups lines)'), true], ['supplier', __('Supplier code or exact name'), true], ['bill_date', __('Bill date (YYYY-MM-DD)'), true], ['due_date', __('Due date'), false], ['description', __('Line description'), true], ['quantity', __('Quantity'), true], ['unit_price', __('Unit price'), true], ['vat_rate', __('VAT %'), false], ['supplier_reference', __('Supplier invoice reference'), false]],
            'payments' => [['invoice_number', __('Invoice number'), true], ['paid_at', __('Payment date'), true], ['amount', __('Amount'), true], ['method', __('Method (e.g. bank_transfer, cash)'), false], ['reference', __('Reference'), false], ['bank_account', __('Bank account name'), false]],
        };
    }

    private function type(?string $type): string
    {
        abort_unless(in_array($type, self::TYPES, true), 404);
        // Bills belong to purchasing; invoices and their payments to sales.
        abort_unless(Auth::user()->hasPermission($type === 'bills' ? 'purchases' : 'invoices'), 403);

        return $type;
    }

    private function cacheKey(string $token): string
    {
        return 'document-import:'.$token;
    }
}
