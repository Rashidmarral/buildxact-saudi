<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesReportPeriod;
use App\Mail\StatementMail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Project;
use App\Services\MpdfRenderer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * "Statement of Account" / كشف حساب — a client's own running ledger
 * (every invoice billed, every payment received, every credit/debit
 * note, in order, with a running balance), exportable as a bilingual,
 * branded PDF. A paid module (see FeatureRegistry's 'client_statements'
 * entry): a company requests it from Admin > Modules, a Super Admin
 * approves it (the same CompanyOverride front door every other paid
 * module here uses — see ModuleRequestController).
 *
 * Deliberately a separate feature from ReportController::accountStatement()
 * (Reports > Account Statement), which stays as the simple, always-on,
 * single-currency-table report covering both customers and suppliers.
 * This one is customer-only, richer (separate invoice/payment tables,
 * VAT numbers, an optional project/PO tag, a branded summary), and
 * reachable per-client rather than buried in a report picker — the
 * document a company actually hands to a client chasing payment, not an
 * internal report.
 */
class ClientStatementController extends Controller
{
    use ResolvesReportPeriod;

    public function index()
    {
        return view('user.client-statements.index', [
            'clients' => Client::orderBy('name')->get(),
        ]);
    }

    public function show(Client $client, Request $request)
    {
        $client->load('collectionNotes.creator');
        $period = $this->resolvePeriod($request);
        $project = $request->filled('project_id') ? Project::find($request->integer('project_id')) : null;
        $company = Auth::user()->company;
        $currencies = $this->availableCurrencies($client, $company);
        $currency = $this->resolveCurrency($request, $currencies, $company);

        return view('user.client-statements.show', [
            'client' => $client,
            'period' => $period,
            'projects' => Project::whereHas('invoices', fn ($q) => $q->where('client_id', $client->id))->orderBy('name')->get(),
            'project' => $project,
            'poReference' => $request->query('po_reference'),
            'requisitionReference' => $request->query('requisition_reference'),
            'currencies' => $currencies,
            'currency' => $currency,
        ] + $this->buildStatement($client, $period, $project, $currency, $company));
    }

    public function pdf(Client $client, Request $request, MpdfRenderer $renderer)
    {
        $period = $this->resolvePeriod($request);
        $project = $request->filled('project_id') ? Project::find($request->integer('project_id')) : null;
        $company = Auth::user()->company;
        $currency = $this->resolveCurrency($request, $this->availableCurrencies($client, $company), $company);

        $data = $this->buildStatement($client, $period, $project, $currency, $company);

        $pdf = $renderer->render('documents.print.client-statement-pdf', [
            'company' => $company,
            'client' => $client,
            'period' => $period,
            'project' => $project,
            'poReference' => $request->query('po_reference'),
            'requisitionReference' => $request->query('requisition_reference'),
            'currency' => $currency,
            'template' => $company->defaultTemplateFor('client_statement'),
        ] + $data);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.Str::slug($client->name).'-statement-of-account.pdf"',
        ]);
    }

    /**
     * The PDF + closing balance a statement email carries. Shared by the
     * manual "email statement" button and the scheduled monthly send so
     * both always produce the identical document.
     *
     * @return array{pdf: string, closingBalance: float, currency: string}
     */
    public function buildEmailPayload(Client $client, \App\Models\Company $company, Request $request, MpdfRenderer $renderer): array
    {
        $period = $this->resolvePeriod($request);
        $project = $request->filled('project_id') ? Project::find($request->integer('project_id')) : null;
        $currency = $this->resolveCurrency($request, $this->availableCurrencies($client, $company), $company);
        $data = $this->buildStatement($client, $period, $project, $currency, $company);

        $pdf = $renderer->render('documents.print.client-statement-pdf', [
            'company' => $company,
            'client' => $client,
            'period' => $period,
            'project' => $project,
            'poReference' => $request->query('po_reference'),
            'requisitionReference' => $request->query('requisition_reference'),
            'currency' => $currency,
            'template' => $company->defaultTemplateFor('client_statement'),
        ] + $data);

        return ['pdf' => $pdf, 'closingBalance' => (float) $data['closingBalance'], 'currency' => $currency];
    }

    /**
     * "the document a company actually hands to a client chasing
     * payment" was download-only until now — this mirrors
     * InvoiceController::emailInvoice() exactly: same PDF, same mailable
     * shape, same missing-email guard.
     */
    public function email(Client $client, Request $request, MpdfRenderer $renderer, \App\Services\CompanyMailService $mailService)
    {
        $recipient = $client->email;

        if (! $recipient) {
            return back()->withErrors(['client' => __('This client has no email address on file. Add one on the client record first.')]);
        }

        $company = Auth::user()->company;
        ['pdf' => $pdf, 'closingBalance' => $closingBalance, 'currency' => $currency] = $this->buildEmailPayload($client, $company, $request, $renderer);

        $mailService->applyFor($company);
        Mail::to($recipient)->send(new StatementMail($client, $company, $closingBalance, $pdf, $currency));

        return back()->with('status', __('Statement emailed to :email.', ['email' => $recipient]));
    }

    /**
     * Every invoice/payment/credit-debit-note total below is folded
     * straight into one running balance with no currency conversion — a
     * client billed in more than one currency previously got a statement
     * that silently summed, say, SAR totals and USD totals together into
     * one meaningless number (and displayed every row with the base
     * currency's symbol regardless, via Money::format()'s own default).
     * This now builds the statement for exactly one currency at a time —
     * the only presentation that's ever meaningful for a document a
     * company hands a client to justify a balance, matching how a bank
     * statement never blends currencies into one total either.
     *
     * @return array{openingBalance: float, closingBalance: float, totalInvoiced: float, totalReceived: float, totalCredited: float, totalDebited: float, invoiceRows: \Illuminate\Support\Collection, paymentRows: \Illuminate\Support\Collection, ledgerRows: \Illuminate\Support\Collection}
     */
    private function buildStatement(Client $client, array $period, ?Project $project, string $currency, \App\Models\Company $company): array
    {
        $invoices = $client->invoices()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->where('currency', $currency)
            ->when($project, fn ($q) => $q->where('project_id', $project->id))
            ->with(['items', 'invoicePayments', 'creditNotes' => fn ($q) => $q->where('status', 'issued'), 'debitNotes' => fn ($q) => $q->where('status', 'issued')])
            ->orderBy('issue_date')
            ->get();

        // A standing adjustment carried on the client's own record (e.g.
        // migrating an existing business relationship into the system) —
        // real money owed regardless of which period is being viewed, so
        // it always seeds the opening balance rather than only applying
        // when the period happens to start "at the beginning". It carries
        // no currency of its own, so it only ever applies to the
        // company's own base-currency view of the statement.
        $openingBalance = $currency === $company->currency ? (float) $client->initial_balance : 0.0;
        $invoiceRows = collect();
        $paymentRows = collect();
        $ledgerRows = collect();
        $totalCredited = 0.0;
        $totalDebited = 0.0;

        // Receipts that paid down the carried-forward opening balance
        // (rather than an invoice) belong on the statement too, or the
        // closing balance would never come down.
        if ($currency === $company->currency) {
            $openingReceipts = \App\Models\ReceiptVoucher::where('client_id', $client->id)
                ->where(fn ($q) => $q->where('settles_opening_balance', true)->orWhere('is_customer_deposit', true))
                ->where('status', 'issued')->orderBy('date')->get();

            foreach ($openingReceipts as $voucher) {
                $this->foldLine($voucher->date, 0.0, (float) $voucher->amount, $period, $openingBalance, $ledgerRows, [
                    'reference' => $voucher->voucher_number,
                    'description' => $voucher->is_customer_deposit ? __('Customer deposit received') : __('Payment received against opening balance'),
                ]);

                if ($voucher->date->gte($period['from']) && $voucher->date->lte($period['to'])) {
                    $paymentRows->push([
                        'reference' => $voucher->voucher_number,
                        'date' => $voucher->date,
                        'method' => $voucher->method,
                        'invoice_number' => $voucher->is_customer_deposit ? __('Deposit') : __('Opening balance'),
                        'amount' => (float) $voucher->amount,
                    ]);
                }
            }
        }

        // Money we paid back to the customer (a refund) raises what they owe.
        if ($currency === $company->currency && ! $project) {
            foreach (\App\Models\PaymentVoucher::where('client_id', $client->id)->where('is_customer_refund', true)->where('status', 'issued')->orderBy('date')->get() as $voucher) {
                $this->foldLine($voucher->date, (float) $voucher->amount, 0.0, $period, $openingBalance, $ledgerRows, [
                    'reference' => $voucher->voucher_number,
                    'description' => __('Refund paid'),
                ]);
            }
        }

        foreach ($invoices as $invoice) {
            $this->foldLine($invoice->issue_date, $invoice->total, 0.0, $period, $openingBalance, $ledgerRows, [
                'reference' => $invoice->invoice_number,
                'description' => __('Invoice :number', ['number' => $invoice->invoice_number]),
            ]);

            if ($invoice->issue_date->gte($period['from']) && $invoice->issue_date->lte($period['to'])) {
                $invoiceRows->push([
                    'number' => $invoice->invoice_number,
                    'date' => $invoice->issue_date,
                    'description' => $invoice->notes ? Str::limit(explode("\n", $invoice->notes)[0], 60) : ($invoice->items->first()?->description ?? ''),
                    'status' => $invoice->status,
                    'status_label' => $this->statusLabel($invoice),
                    'total' => (float) $invoice->total,
                ]);
            }

            foreach ($invoice->invoicePayments as $payment) {
                $this->foldLine($payment->paid_at, 0.0, (float) $payment->amount, $period, $openingBalance, $ledgerRows, [
                    'reference' => $payment->reference ?: '—',
                    'description' => __('Payment received'),
                ]);

                if ($payment->paid_at->gte($period['from']) && $payment->paid_at->lte($period['to'])) {
                    $paymentRows->push([
                        'reference' => $payment->reference,
                        'date' => $payment->paid_at,
                        'method' => $payment->method,
                        'invoice_number' => $invoice->invoice_number,
                        'amount' => (float) $payment->amount,
                    ]);
                }
            }

            foreach ($invoice->creditNotes as $creditNote) {
                $this->foldLine($creditNote->issue_date, 0.0, (float) $creditNote->total, $period, $openingBalance, $ledgerRows, [
                    'reference' => $creditNote->credit_note_number,
                    'description' => __('Credit note :number', ['number' => $creditNote->credit_note_number]),
                ]);

                if ($creditNote->issue_date->gte($period['from']) && $creditNote->issue_date->lte($period['to'])) {
                    $totalCredited += (float) $creditNote->total;
                }
            }

            foreach ($invoice->debitNotes as $debitNote) {
                $this->foldLine($debitNote->issue_date, (float) $debitNote->total, 0.0, $period, $openingBalance, $ledgerRows, [
                    'reference' => $debitNote->debit_note_number,
                    'description' => __('Debit note :number', ['number' => $debitNote->debit_note_number]),
                ]);

                if ($debitNote->issue_date->gte($period['from']) && $debitNote->issue_date->lte($period['to'])) {
                    $totalDebited += (float) $debitNote->total;
                }
            }
        }

        $balance = $openingBalance;
        $ledgerRows = $ledgerRows
            ->sortBy(fn (array $row) => $row['date']->format('Y-m-d').'-'.($row['invoiced'] > 0 ? '0' : '1'))
            ->values()
            ->map(function (array $row) use (&$balance) {
                $balance += $row['invoiced'] - $row['paid'];
                $row['balance'] = $balance;

                return $row;
            });

        return [
            // Ageing is measured to today at the latest — a statement whose period runs
            // to a future year end must not make every invoice look overdue.
            'ageing' => $this->ageing($invoices, $period['to']->lte(now()) ? $period['to'] : now(), $balance),
            'openingBalance' => $openingBalance,
            'closingBalance' => $balance,
            'totalInvoiced' => (float) $invoiceRows->sum('total'),
            'totalReceived' => (float) $paymentRows->sum('amount'),
            'totalCredited' => $totalCredited,
            'totalDebited' => $totalDebited,
            'invoiceRows' => $invoiceRows,
            'paymentRows' => $paymentRows,
            'ledgerRows' => $ledgerRows,
        ];
    }

    /**
     * What is still unpaid on each invoice as of the statement's end date,
     * grouped by how long past its due date it is. Anything in the closing
     * balance that isn't an invoice (a carried-forward opening balance,
     * deposits, refunds) is shown separately so the buckets always add up.
     *
     * @return array{buckets: array<string,float>, other: float}|null
     */
    private function ageing($invoices, Carbon $asOf, float $closingBalance): ?array
    {
        $asOf = $asOf->copy()->endOfDay();
        $buckets = ['current' => 0.0, '1_30' => 0.0, '31_60' => 0.0, '61_90' => 0.0, 'over_90' => 0.0];

        foreach ($invoices as $invoice) {
            if ($invoice->issue_date->gt($asOf)) {
                continue;
            }

            $open = (float) $invoice->total
                + (float) $invoice->debitNotes->filter(fn ($n) => $n->issue_date->lte($asOf))->sum('total')
                - (float) $invoice->invoicePayments->filter(fn ($p) => $p->paid_at->lte($asOf))->sum('amount')
                - (float) $invoice->creditNotes->filter(fn ($n) => $n->issue_date->lte($asOf))->sum('total');

            if ($open <= 0.004) {
                continue;
            }

            $due = ($invoice->due_date ?? $invoice->issue_date)->copy()->endOfDay();
            $late = $due->gte($asOf) ? 0 : (int) $due->diffInDays($asOf);
            $key = match (true) {
                $late <= 0 => 'current',
                $late <= 30 => '1_30',
                $late <= 60 => '31_60',
                $late <= 90 => '61_90',
                default => 'over_90',
            };
            $buckets[$key] += $open;
        }

        if (array_sum($buckets) <= 0.004) {
            return null;
        }

        return ['buckets' => $buckets, 'other' => round($closingBalance - array_sum($buckets), 2)];
    }

    /**
     * One ledger event (an invoice, payment, credit note, or debit
     * note): before the period, it only ever adjusts the opening
     * balance; inside the period, it becomes a visible ledger row.
     * $invoiced/$paid follow the Account Ledger's own column meaning
     * (not literal debit/credit) — a credit note is passed as a $paid
     * amount since it reduces the balance exactly like a payment does.
     */
    private function foldLine(Carbon $date, float $invoiced, float $paid, array $period, float &$openingBalance, \Illuminate\Support\Collection $ledgerRows, array $meta): void
    {
        if ($date->lt($period['from'])) {
            $openingBalance += $invoiced - $paid;

            return;
        }

        if ($date->gt($period['to'])) {
            return;
        }

        $ledgerRows->push($meta + ['date' => $date, 'invoiced' => $invoiced, 'paid' => $paid]);
    }

    private function statusLabel(Invoice $invoice): string
    {
        if ($invoice->isOverdue()) {
            return __('Overdue');
        }

        return match ($invoice->status) {
            'paid' => __('Paid'),
            'partially_paid' => __('Partially paid'),
            default => __('Unpaid'),
        };
    }

    /**
     * Every currency this client has actually been invoiced in, plus the
     * company's own base currency even if this client has no invoices
     * yet at all — that's always a valid, selectable option.
     */
    private function availableCurrencies(Client $client, \App\Models\Company $company): array
    {
        $used = $client->invoices()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->distinct()
            ->pluck('currency')
            ->filter()
            ->values()
            ->all();

        return collect([$company->currency, ...$used])->unique()->sort()->values()->all();
    }

    private function resolveCurrency(Request $request, array $availableCurrencies, \App\Models\Company $company): string
    {
        $requested = $request->query('currency');

        return $requested && in_array($requested, $availableCurrencies, true) ? $requested : $company->currency;
    }
}
