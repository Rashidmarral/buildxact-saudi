<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\PaymentGateway;
use App\Services\MpdfRenderer;
use App\Services\Payments\PaymentCheckoutService;

class PublicInvoiceController extends Controller
{
    /**
     * A shareable, no-login-required link a company can send a client
     * directly ("View & pay this invoice") instead of only a PDF
     * attachment. Looked up by id + a random public_token — not the
     * regular {invoice} route-model-binding, since that goes through
     * BelongsToCompany's global scope, which needs an authenticated
     * user's company_id and would always 404 here.
     */
    public function show(int $id, string $token)
    {
        $invoice = Invoice::withoutGlobalScopes()->with('items.item', 'items.taxRate', 'client', 'bankAccount', 'company', 'installments')->findOrFail($id);

        abort_unless(hash_equals($invoice->public_token, $token), 404);
        abort_if(in_array($invoice->status, ['draft', 'pending_approval'], true), 404);
        // QA audit finding: an onboarded Phase 2 production company's
        // uncleared standard (B2B) invoice reached this public, no-login
        // page — see Invoice::requiresZatcaClearanceBeforeDelivery().
        abort_if($invoice->requiresZatcaClearanceBeforeDelivery(), 403);

        $invoice->recordCustomerView(request());

        $doc = $this->buildDoc($invoice);
        $template = $invoice->company->templateFor('invoice', $invoice->client);

        $enabledProviders = PaymentGateway::where('company_id', $invoice->company_id)
            ->where('is_enabled', true)
            ->whereIn('provider', PaymentGateway::whereNull('company_id')->where('is_enabled', true)->pluck('provider'))
            ->pluck('provider')
            ->all();

        // Bank-transfer instructions on invoices don't need a company-level
        // PaymentGateway row (the company's existing BankAccount already
        // supplies the details shown below) — just the platform-wide kill
        // switch, so an admin can turn the whole feature off everywhere.
        $showBankTransfer = PaymentGateway::whereNull('company_id')
            ->where('provider', PaymentGateway::BANK_TRANSFER)
            ->where('is_enabled', true)
            ->exists();

        return view('public.invoice-show', [
            'invoice' => $invoice,
            'company' => $invoice->sellerForDocument(),
            'doc' => $doc,
            'template' => $template,
            'enabledProviders' => $enabledProviders,
            'showBankTransfer' => $showBankTransfer,
        ]);
    }

    public function pay(int $id, string $token, string $provider, PaymentCheckoutService $checkout)
    {
        $invoice = Invoice::withoutGlobalScopes()->with('client', 'company')->findOrFail($id);

        abort_unless(hash_equals($invoice->public_token, $token), 404);
        abort_if(in_array($invoice->status, ['draft', 'pending_approval'], true), 404);
        abort_if($invoice->requiresZatcaClearanceBeforeDelivery(), 403);
        abort_if($invoice->balanceDue() <= 0.01, 404);

        $gateway = PaymentGateway::where('company_id', $invoice->company_id)
            ->where('provider', $provider)
            ->where('is_enabled', true)
            ->first();

        $platformAllowsProvider = PaymentGateway::whereNull('company_id')->where('provider', $provider)->where('is_enabled', true)->exists();

        abort_unless($gateway && $platformAllowsProvider, 404);

        $transaction = $checkout->start(
            $gateway,
            $invoice,
            $invoice->balanceDue(),
            $invoice->currency,
            __('Invoice :number', ['number' => $invoice->invoice_number]),
            [
                'name' => $invoice->client?->name ?? '',
                'email' => $invoice->client?->email ?? '',
                'phone' => $invoice->client?->phone ?? '',
            ],
            route('public.invoices.show', ['id' => $invoice->id, 'token' => $invoice->public_token])
        );

        return redirect()->away($transaction->checkout_url);
    }

    public function downloadPdf(int $id, string $token, MpdfRenderer $renderer)
    {
        $invoice = Invoice::withoutGlobalScopes()->with('items.item', 'items.taxRate', 'client', 'bankAccount', 'company')->findOrFail($id);

        abort_unless(hash_equals($invoice->public_token, $token), 404);
        abort_if(in_array($invoice->status, ['draft', 'pending_approval'], true), 404);
        abort_if($invoice->requiresZatcaClearanceBeforeDelivery(), 403);

        $pdf = $renderer->render('documents.print.pdf', [
            'doc' => $this->buildDoc($invoice),
            'company' => $invoice->sellerForDocument(),
            'template' => $invoice->company->templateFor('invoice', $invoice->client),
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoice->invoice_number.'.pdf"',
        ]);
    }

    private function buildDoc(Invoice $invoice): array
    {
        $bankAccount = $invoice->bankAccount ?? $invoice->company->defaultBankAccount();

        return [
            'type_label' => $invoice->type === 'simplified' ? __('Simplified tax invoice') : __('Standard tax invoice'),
            'type_label_ar' => $invoice->type === 'simplified' ? 'فاتورة ضريبية مبسّطة' : 'فاتورة ضريبية عادية',
            'number' => $invoice->invoice_number,
            'date_label' => __('Issued'),
            'date' => $invoice->issue_date,
            // Same instant ZatcaXmlGenerator uses for cbc:IssueTime — the
            // buyer can cross-check this against the QR code right on
            // this page, so it has to actually be shown here.
            'issue_time' => $invoice->created_at,
            'date2_label' => __('Due'),
            'date2_label_ar' => 'الاستحقاق',
            'date2' => $invoice->due_date,
            'party_label' => __('Bill to'),
            'party_label_ar' => 'العميل',
            'party' => $invoice->partyForDocument(),
            'qr_code' => $invoice->qr_code,
            'zatca_status' => $invoice->zatcaInvoiceLogs()->whereIn('status', ['cleared', 'reported'])->latest('id')->value('status'),
            'payment_status' => $invoice->status,
            'payment_method' => \App\Models\InvoicePayment::methodLabel($invoice->invoicePayments()->latest('id')->value('method')),
            'lines' => $invoice->items,
            'subtotal' => $invoice->subtotal,
            'discount_total' => $invoice->discount_total,
            'discount_percent' => $invoice->discount_type === 'percentage' ? $invoice->discount_value : null,
            'line_discount_total' => round((float) $invoice->items->sum(fn ($item) => $item->lineDiscountTotal()), 2),
            'vat_total' => $invoice->vat_total,
            'total' => $invoice->total,
            'extra_rows' => array_values(array_filter([
                $invoice->retention_amount > 0 ? [
                    'label' => __('Retention held').' ('.rtrim(rtrim(number_format($invoice->retention_rate, 2), '0'), '.').'%)',
                    'value' => $invoice->retention_amount,
                ] : null,
                ['label' => __('Paid'), 'value' => $invoice->amount_paid],
                \App\Support\Money::balanceRow($invoice->balanceDue()),
            ])),
            'bank_account' => $bankAccount,
            'salesperson' => $invoice->salesperson,
            'notes' => $invoice->notesForPrint(),
        ];
    }
}
