<?php

namespace App\Services\Zatca;

use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\DebitNote;
use App\Models\DebitNoteItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PrepaymentInvoice;
use App\Models\TaxRate;
use App\Support\Zatca\VatExemptionReason;
use DOMDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the UBL 2.1 XML representation of an invoice per ZATCA's
 * e-invoicing implementation standard: standard tax invoices (B2B) use
 * InvoiceTypeCode name "0100000" (cleared before delivery to the buyer),
 * simplified invoices (B2C) use "0200000" (reported after delivery).
 */
class ZatcaXmlGenerator
{
    /**
     * $appliedPrepayment covers the simple case (one 386 advance, applied
     * once, in full, via invoices.applies_prepayment_invoice_id).
     * $prepaymentApplications additionally covers PrepaymentInvoiceApplication
     * rows — a single advance drawn down in parts across several final
     * invoices (see the create_prepayment_invoice_applications_table
     * migration). Both can be non-empty on the same invoice; every
     * distinct 386 document referenced gets its own document reference,
     * and PrepaidAmount is their combined total.
     */
    public function generate(Invoice $invoice, string $invoiceTypeName, ?string $previousInvoiceHash, string $uuid, int $icv = 1, ?PrepaymentInvoice $appliedPrepayment = null, ?Collection $prepaymentApplications = null): string
    {
        $prepaymentApplications = $prepaymentApplications ?? collect();
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', 'Invoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $doc->appendChild($root);

        // QA follow-up finding: this read the live Company/Client records
        // directly, so a client or company profile edit made after an
        // invoice was issued could make the generated XML disagree with
        // that same invoice's already-issued PDF (frozen via
        // Invoice::capturePartySnapshot()) — going through the same
        // snapshot accessors keeps both documents in permanent agreement
        // for one issued invoice, whichever is (re)generated later.
        $company = $invoice->sellerForDocument();
        $client = $invoice->partyForDocument();

        $this->append($doc, $root, 'cbc:ProfileID', 'reporting:1.0');
        $this->append($doc, $root, 'cbc:ID', $invoice->invoice_number);
        $this->append($doc, $root, 'cbc:UUID', $uuid);
        $this->append($doc, $root, 'cbc:IssueDate', $invoice->issue_date->format('Y-m-d'));
        $this->append($doc, $root, 'cbc:IssueTime', $invoice->created_at?->format('H:i:s') ?? now('UTC')->format('H:i:s'));

        // Always 388 (tax invoice) — a cancelled invoice never reaches
        // this generator at all (see ZatcaSyncService::rejectUnsubmittable()).
        // 381 is a credit note's own document type and requires a
        // BillingReference back to the original invoice, which this method
        // has no way to produce; voiding an already-cleared/reported
        // invoice must go through a real CreditNote instead.
        $typeCode = $this->append($doc, $root, 'cbc:InvoiceTypeCode', '388');
        $typeCode->setAttribute('name', $invoiceTypeName);

        $this->append($doc, $root, 'cbc:DocumentCurrencyCode', $invoice->currency ?: 'SAR');
        $this->append($doc, $root, 'cbc:TaxCurrencyCode', 'SAR');

        // The customer's own purchase-order number, when the company uses
        // that field. UBL's sequence puts cac:OrderReference after the
        // currency codes and before BillingReference / the
        // AdditionalDocumentReference elements ICV and PIH use.
        if ($invoice->company->customer_po_enabled && filled($invoice->customer_po)) {
            $orderReference = $doc->createElement('cac:OrderReference');
            $this->append($doc, $orderReference, 'cbc:ID', trim((string) $invoice->customer_po));
            $root->appendChild($orderReference);
        }

        $root->appendChild($this->icvReference($doc, $icv));

        if ($previousInvoiceHash) {
            $root->appendChild($this->pihReference($doc, $previousInvoiceHash));
        }

        // BR-KSA-73/80: once this invoice settles a prior advance, it
        // must reference that 386 prepayment invoice's own number/date —
        // see the PrepaidAmount handling below and the
        // add_applies_prepayment_invoice_id_to_invoices_table migration.
        // One reference per distinct 386 document, however it was applied.
        $referencedPrepayments = collect([$appliedPrepayment])
            ->merge($prepaymentApplications->map(fn ($application) => $application->prepaymentInvoice))
            ->filter()
            ->unique('id');

        foreach ($referencedPrepayments as $referencedPrepayment) {
            $root->appendChild($this->prepaymentReference($doc, $referencedPrepayment));
        }

        $root->appendChild($this->party($doc, 'cac:AccountingSupplierParty', [
            'name' => $company->name_ar ?: $company->name,
            'vat_number' => $company->vat_number,
            'id_scheme' => 'CRN',
            'id_value' => $company->cr_number,
            'street' => $company->street_name ?: $company->address,
            'building_number' => $company->building_number,
            'district' => $company->district,
            'city' => $company->city,
            'postal_code' => $company->postal_code,
        ]));

        $root->appendChild($this->party($doc, 'cac:AccountingCustomerParty', [
            'name' => $client->name_ar ?: $client->name,
            'vat_number' => $client->vat_number,
            'id_scheme' => $this->buyerAdditionalIdScheme($client->additional_id_type),
            'id_value' => $client->additional_id_number,
            'street' => $client->street_name,
            'building_number' => $client->building_number,
            'district' => $client->district,
            'city' => $client->city,
            'postal_code' => $client->postal_code,
        ]));

        // KSA-5 "supply date" — ZATCA requires standard tax invoices to
        // state the actual delivery/supply date (BR-KSA-15).
        $delivery = $doc->createElement('cac:Delivery');
        $this->append($doc, $delivery, 'cbc:ActualDeliveryDate', $invoice->issue_date->format('Y-m-d'));
        $root->appendChild($delivery);

        // BT-81 reflects how the invoice was paid at the moment it is signed
        // (the signed XML can't change afterwards). No payment on record yet
        // keeps the neutral "1".
        $paymentMeans = $doc->createElement('cac:PaymentMeans');
        $this->append($doc, $paymentMeans, 'cbc:PaymentMeansCode', \App\Support\Zatca\PaymentMeansCode::forMethod(
            $invoice->invoicePayments()->latest('id')->value('method')
        ));
        $root->appendChild($paymentMeans);

        $docCurrency = $invoice->currency ?: 'SAR';

        // Always present (even at 0.00 with no header discount) — confirmed
        // against a real ZATCA-cleared invoice, which carries this element
        // unconditionally rather than only when a discount applies.
        foreach ($this->documentAllowanceCharges($doc, (float) $invoice->discount_total, $invoice->items, fn ($item) => round($item->quantity * $item->unit_price, 2), $docCurrency) as $allowanceEl) {
            $root->appendChild($allowanceEl);
        }

        $this->appendDualTaxTotal($doc, $root, (float) $invoice->vat_total, $invoice->items, fn ($item) => round($item->quantity * $item->unit_price, 2), (float) $invoice->discount_total);

        // ZATCA's PrepaidAmount (BT-113) is narrower than "the client has
        // already paid us something" — per the spec's own section 9.5, it
        // specifically means an advance settled against a formal, separate
        // prepayment TAX INVOICE (type code 386). It's only ever non-zero
        // here when $appliedPrepayment and/or $prepaymentApplications is
        // set (PrepaymentInvoice — see generateForPrepayment()), in which
        // case it's the combined tax-inclusive total actually drawn down
        // against this invoice, and PayableAmount is reduced by the same,
        // so ZATCA doesn't see the VAT on that advance counted twice. Never
        // derived from ordinary InvoicePayment rows (e.g. a deposit
        // collected before invoicing with no 386 invoice behind it) — that
        // would set BT-113 without the required document reference
        // (BR-KSA-73/BR-KSA-80) and risk clearance rejection. CreditNote/
        // DebitNote's own PrepaidAmount stays hardcoded zero below —
        // neither document type can settle an advance.
        $prepaidAmount = ($appliedPrepayment ? (float) $appliedPrepayment->total : 0.0) + (float) $prepaymentApplications->sum('total');
        $monetaryTotal = $doc->createElement('cac:LegalMonetaryTotal');
        $this->appendAmount($doc, $monetaryTotal, 'cbc:LineExtensionAmount', $invoice->subtotal, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxExclusiveAmount', $invoice->subtotal - $invoice->discount_total, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxInclusiveAmount', $invoice->total, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:AllowanceTotalAmount', $invoice->discount_total, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PrepaidAmount', $prepaidAmount, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PayableAmount', (float) $invoice->total - $prepaidAmount, $docCurrency);
        $root->appendChild($monetaryTotal);

        foreach ($invoice->items as $index => $item) {
            $line = $doc->createElement('cac:InvoiceLine');
            $this->append($doc, $line, 'cbc:ID', (string) ($index + 1));
            $qty = $this->append($doc, $line, 'cbc:InvoicedQuantity', number_format((float) $item->quantity, 2, '.', ''));
            $qty->setAttribute('unitCode', \App\Support\Zatca\UnitCode::normalize($item->unit?->code ?: ($item->item?->unit_code ?: 'PCE')));
            $lineNet = round($item->quantity * $item->unit_price, 2);
            $this->appendAmount($doc, $line, 'cbc:LineExtensionAmount', $lineNet, $docCurrency);

            // KSA-11 (line VAT amount) and KSA-12 (line amount with VAT,
            // i.e. net + VAT) — BR-KSA-51 requires both on every line.
            $lineTax = $doc->createElement('cac:TaxTotal');
            $this->appendAmount($doc, $lineTax, 'cbc:TaxAmount', (float) $item->vat_amount, $docCurrency);
            $this->appendAmount($doc, $lineTax, 'cbc:RoundingAmount', $lineNet + (float) $item->vat_amount, $docCurrency);
            $line->appendChild($lineTax);

            $itemEl = $doc->createElement('cac:Item');
            $this->append($doc, $itemEl, 'cbc:Name', $item->description);
            $taxCategory = $doc->createElement('cac:ClassifiedTaxCategory');
            $this->append($doc, $taxCategory, 'cbc:ID', $this->taxCategoryCode($item));
            $this->append($doc, $taxCategory, 'cbc:Percent', number_format((float) $item->vat_rate, 2, '.', ''));
            $lineTaxScheme = $doc->createElement('cac:TaxScheme');
            $this->append($doc, $lineTaxScheme, 'cbc:ID', 'VAT');
            $taxCategory->appendChild($lineTaxScheme);
            $itemEl->appendChild($taxCategory);
            $line->appendChild($itemEl);

            $price = $doc->createElement('cac:Price');
            $this->appendAmount($doc, $price, 'cbc:PriceAmount', $item->unit_price, $docCurrency);
            // A per-line discount: PriceAmount stays the NET price actually
            // charged (so LineExtensionAmount = quantity x PriceAmount holds
            // exactly) and the discount is disclosed as BT-147 (Amount)
            // against the gross price BT-148 (BaseAmount), so that
            // BT-146 = BT-148 - BT-147 holds by construction.
            $lineDiscount = $this->lineDiscountAmounts($item);
            $price->appendChild($this->lineAllowanceCharge($doc, $docCurrency, $lineDiscount['discount'] ?? 0.0, $lineDiscount['base'] ?? null));
            $line->appendChild($price);

            $root->appendChild($line);
        }

        return $doc->saveXML();
    }

    /**
     * A prepayment ("advance") tax invoice — InvoiceTypeCode 386. Same
     * UBL Invoice-2 schema and ICV/PIH chain as a regular tax invoice,
     * but with a single pseudo-line for the advance amount rather than
     * a real item breakdown (see PrepaymentInvoice/the
     * create_prepayment_invoices_table migration for why), no
     * BillingReference (it's issued standalone, before the final
     * invoice — the final invoice is what references THIS document,
     * not the other way around), and PrepaidAmount/PayableAmount both
     * equal to its own total (an advance invoice can't itself have
     * been settled by an earlier advance).
     */
    public function generateForPrepayment(PrepaymentInvoice $prepayment, string $invoiceTypeName, ?string $previousInvoiceHash, string $uuid, int $icv = 1): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', 'Invoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $doc->appendChild($root);

        $company = $prepayment->company;
        $client = $prepayment->client;

        $this->append($doc, $root, 'cbc:ProfileID', 'reporting:1.0');
        $this->append($doc, $root, 'cbc:ID', $prepayment->prepayment_number);
        $this->append($doc, $root, 'cbc:UUID', $uuid);
        $this->append($doc, $root, 'cbc:IssueDate', $prepayment->issue_date->format('Y-m-d'));
        $this->append($doc, $root, 'cbc:IssueTime', $prepayment->created_at?->format('H:i:s') ?? now('UTC')->format('H:i:s'));

        $typeCode = $this->append($doc, $root, 'cbc:InvoiceTypeCode', '386');
        $typeCode->setAttribute('name', $invoiceTypeName);

        $docCurrency = $prepayment->currency ?: 'SAR';
        $this->append($doc, $root, 'cbc:DocumentCurrencyCode', $docCurrency);
        $this->append($doc, $root, 'cbc:TaxCurrencyCode', 'SAR');

        $root->appendChild($this->icvReference($doc, $icv));

        if ($previousInvoiceHash) {
            $root->appendChild($this->pihReference($doc, $previousInvoiceHash));
        }

        $root->appendChild($this->party($doc, 'cac:AccountingSupplierParty', [
            'name' => $company->name_ar ?: $company->name,
            'vat_number' => $company->vat_number,
            'id_scheme' => 'CRN',
            'id_value' => $company->cr_number,
            'street' => $company->street_name ?: $company->address,
            'building_number' => $company->building_number,
            'district' => $company->district,
            'city' => $company->city,
            'postal_code' => $company->postal_code,
        ]));

        $root->appendChild($this->party($doc, 'cac:AccountingCustomerParty', [
            'name' => $client->name_ar ?: $client->name,
            'vat_number' => $client->vat_number,
            'id_scheme' => $this->buyerAdditionalIdScheme($client->additional_id_type),
            'id_value' => $client->additional_id_number,
            'street' => $client->street_name,
            'building_number' => $client->building_number,
            'district' => $client->district,
            'city' => $client->city,
            'postal_code' => $client->postal_code,
        ]));

        $paymentMeans = $doc->createElement('cac:PaymentMeans');
        $this->append($doc, $paymentMeans, 'cbc:PaymentMeansCode', '1');
        $root->appendChild($paymentMeans);

        // One pseudo-line standing in for the advance amount — every
        // helper below that normally walks real line-item models
        // (InvoiceItem/CreditNoteItem/DebitNoteItem) also accepts a bare
        // stdClass for exactly this case (see taxCategoryCode()).
        $pseudoLine = (object) [
            'description' => $prepayment->description ?: __('Advance payment'),
            'quantity' => 1,
            'unit_price' => (float) $prepayment->amount,
            'vat_rate' => (float) $prepayment->vat_rate,
            'vat_amount' => (float) $prepayment->vat_amount,
            'taxRate' => $prepayment->taxRate,
            'unit' => null,
            'item' => null,
        ];

        $root->appendChild($this->documentAllowanceCharge($doc, 0.0, [$pseudoLine], $docCurrency));

        $this->appendDualTaxTotal($doc, $root, (float) $prepayment->vat_amount, [$pseudoLine], fn ($line) => round($line->quantity * $line->unit_price, 2));

        $monetaryTotal = $doc->createElement('cac:LegalMonetaryTotal');
        $this->appendAmount($doc, $monetaryTotal, 'cbc:LineExtensionAmount', (float) $prepayment->amount, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxExclusiveAmount', (float) $prepayment->amount, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxInclusiveAmount', (float) $prepayment->total, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:AllowanceTotalAmount', 0.0, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PrepaidAmount', 0.0, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PayableAmount', (float) $prepayment->total, $docCurrency);
        $root->appendChild($monetaryTotal);

        $line = $doc->createElement('cac:InvoiceLine');
        $this->append($doc, $line, 'cbc:ID', '1');
        $qty = $this->append($doc, $line, 'cbc:InvoicedQuantity', '1.00');
        $qty->setAttribute('unitCode', 'PCE');
        $this->appendAmount($doc, $line, 'cbc:LineExtensionAmount', (float) $prepayment->amount, $docCurrency);

        $lineTax = $doc->createElement('cac:TaxTotal');
        $this->appendAmount($doc, $lineTax, 'cbc:TaxAmount', (float) $prepayment->vat_amount, $docCurrency);
        $this->appendAmount($doc, $lineTax, 'cbc:RoundingAmount', (float) $prepayment->amount + (float) $prepayment->vat_amount, $docCurrency);
        $line->appendChild($lineTax);

        $itemEl = $doc->createElement('cac:Item');
        $this->append($doc, $itemEl, 'cbc:Name', $pseudoLine->description);
        $taxCategory = $doc->createElement('cac:ClassifiedTaxCategory');
        $this->append($doc, $taxCategory, 'cbc:ID', $this->taxCategoryCode($pseudoLine));
        $this->append($doc, $taxCategory, 'cbc:Percent', number_format((float) $prepayment->vat_rate, 2, '.', ''));
        $lineTaxScheme = $doc->createElement('cac:TaxScheme');
        $this->append($doc, $lineTaxScheme, 'cbc:ID', 'VAT');
        $taxCategory->appendChild($lineTaxScheme);
        $itemEl->appendChild($taxCategory);
        $line->appendChild($itemEl);

        $price = $doc->createElement('cac:Price');
        $this->appendAmount($doc, $price, 'cbc:PriceAmount', (float) $prepayment->amount, $docCurrency);
        $price->appendChild($this->lineAllowanceCharge($doc, $docCurrency));
        $line->appendChild($price);

        $root->appendChild($line);

        return $doc->saveXML();
    }

    /**
     * Credit notes use the same UBL Invoice-2 schema as tax invoices — they
     * are differentiated only by InvoiceTypeCode 381 and by carrying a
     * BillingReference back to the invoice they correct, plus a KSA-10
     * InstructionNote reason. They are never issued standalone: they must
     * continue the same Previous Invoice Hash chain as regular invoices.
     */
    public function generateForCreditNote(CreditNote $creditNote, string $invoiceTypeName, ?string $previousInvoiceHash, string $uuid, int $icv = 1): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', 'Invoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $doc->appendChild($root);

        $company = $creditNote->company;
        $client = $creditNote->client;
        $invoice = $creditNote->invoice;

        $this->append($doc, $root, 'cbc:ProfileID', 'reporting:1.0');
        $this->append($doc, $root, 'cbc:ID', $creditNote->credit_note_number);
        $this->append($doc, $root, 'cbc:UUID', $uuid);
        $this->append($doc, $root, 'cbc:IssueDate', $creditNote->issue_date->format('Y-m-d'));
        $this->append($doc, $root, 'cbc:IssueTime', $creditNote->created_at?->format('H:i:s') ?? now('UTC')->format('H:i:s'));

        $typeCode = $this->append($doc, $root, 'cbc:InvoiceTypeCode', '381');
        $typeCode->setAttribute('name', $invoiceTypeName);

        $this->append($doc, $root, 'cbc:DocumentCurrencyCode', $creditNote->currency ?: 'SAR');
        $this->append($doc, $root, 'cbc:TaxCurrencyCode', 'SAR');

        // UBL's InvoiceType sequence places cac:BillingReference before
        // cac:AdditionalDocumentReference (which ICV/PIH use) — emitting
        // it afterward, as this previously did, violates element order
        // once any AdditionalDocumentReference is present.
        $originalLog = $invoice->zatcaInvoiceLogs()->whereIn('status', ['cleared', 'reported'])->latest('id')->first();

        $billingReference = $doc->createElement('cac:BillingReference');
        $docRef = $doc->createElement('cac:InvoiceDocumentReference');
        $this->append($doc, $docRef, 'cbc:ID', $invoice->invoice_number);
        if ($originalLog?->request_uuid) {
            $this->append($doc, $docRef, 'cbc:UUID', (string) $originalLog->request_uuid);
        }
        $billingReference->appendChild($docRef);
        $root->appendChild($billingReference);

        $root->appendChild($this->icvReference($doc, $icv));

        if ($previousInvoiceHash) {
            $root->appendChild($this->pihReference($doc, $previousInvoiceHash));
        }

        $root->appendChild($this->party($doc, 'cac:AccountingSupplierParty', [
            'name' => $company->name_ar ?: $company->name,
            'vat_number' => $company->vat_number,
            'id_scheme' => 'CRN',
            'id_value' => $company->cr_number,
            'street' => $company->street_name ?: $company->address,
            'building_number' => $company->building_number,
            'district' => $company->district,
            'city' => $company->city,
            'postal_code' => $company->postal_code,
        ]));

        $root->appendChild($this->party($doc, 'cac:AccountingCustomerParty', [
            'name' => $client->name_ar ?: $client->name,
            'vat_number' => $client->vat_number,
            'id_scheme' => $this->buyerAdditionalIdScheme($client->additional_id_type),
            'id_value' => $client->additional_id_number,
            'street' => $client->street_name,
            'building_number' => $client->building_number,
            'district' => $client->district,
            'city' => $client->city,
            'postal_code' => $client->postal_code,
        ]));

        $delivery = $doc->createElement('cac:Delivery');
        $this->append($doc, $delivery, 'cbc:ActualDeliveryDate', $creditNote->issue_date->format('Y-m-d'));
        $root->appendChild($delivery);

        // KSA-10 "Reason for issuing a Credit/Debit Note" (BR-KSA-17) is
        // cbc:InstructionNote nested under cac:PaymentMeans — a sibling of
        // PaymentMeansCode, per UBL's PaymentMeansType — not a top-level
        // Invoice-document child. Placing it at the document root (as this
        // previously did) is itself an XSD schema violation, on top of the
        // reason not actually being recognised where ZATCA expects it.
        $paymentMeans = $doc->createElement('cac:PaymentMeans');
        $this->append($doc, $paymentMeans, 'cbc:PaymentMeansCode', \App\Support\Zatca\PaymentMeansCode::forMethod(
            $creditNote->invoice?->invoicePayments()->latest('id')->value('method')
        ));
        $this->append($doc, $paymentMeans, 'cbc:InstructionNote', $creditNote->reason ?: 'Sales return / correction');
        $root->appendChild($paymentMeans);

        $this->appendDualTaxTotal($doc, $root, (float) $creditNote->vat_total, $creditNote->items, fn ($item) => round($item->quantity * $item->unit_price, 2));

        $docCurrency = $creditNote->currency ?: 'SAR';

        $monetaryTotal = $doc->createElement('cac:LegalMonetaryTotal');
        $this->appendAmount($doc, $monetaryTotal, 'cbc:LineExtensionAmount', $creditNote->subtotal, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxExclusiveAmount', $creditNote->subtotal, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxInclusiveAmount', $creditNote->total, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:AllowanceTotalAmount', 0.0, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PrepaidAmount', 0.0, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PayableAmount', $creditNote->total, $docCurrency);
        $root->appendChild($monetaryTotal);

        foreach ($creditNote->items as $index => $item) {
            $line = $doc->createElement('cac:InvoiceLine');
            $this->append($doc, $line, 'cbc:ID', (string) ($index + 1));
            $qty = $this->append($doc, $line, 'cbc:InvoicedQuantity', number_format((float) $item->quantity, 2, '.', ''));
            $qty->setAttribute('unitCode', \App\Support\Zatca\UnitCode::normalize($item->unit?->code ?: ($item->invoiceItem?->item?->unit_code ?: 'PCE')));
            $lineNet = round($item->quantity * $item->unit_price, 2);
            $this->appendAmount($doc, $line, 'cbc:LineExtensionAmount', $lineNet, $docCurrency);

            $lineTax = $doc->createElement('cac:TaxTotal');
            $this->appendAmount($doc, $lineTax, 'cbc:TaxAmount', (float) $item->vat_amount, $docCurrency);
            $this->appendAmount($doc, $lineTax, 'cbc:RoundingAmount', $lineNet + (float) $item->vat_amount, $docCurrency);
            $line->appendChild($lineTax);

            $itemEl = $doc->createElement('cac:Item');
            $this->append($doc, $itemEl, 'cbc:Name', $item->description);
            $taxCategory = $doc->createElement('cac:ClassifiedTaxCategory');
            $this->append($doc, $taxCategory, 'cbc:ID', $this->taxCategoryCode($item));
            $this->append($doc, $taxCategory, 'cbc:Percent', number_format((float) $item->vat_rate, 2, '.', ''));
            $lineTaxScheme = $doc->createElement('cac:TaxScheme');
            $this->append($doc, $lineTaxScheme, 'cbc:ID', 'VAT');
            $taxCategory->appendChild($lineTaxScheme);
            $itemEl->appendChild($taxCategory);
            $line->appendChild($itemEl);

            $price = $doc->createElement('cac:Price');
            $this->appendAmount($doc, $price, 'cbc:PriceAmount', $item->unit_price, $docCurrency);
            $price->appendChild($this->lineAllowanceCharge($doc, $docCurrency));
            $line->appendChild($price);

            $root->appendChild($line);
        }

        return $doc->saveXML();
    }

    /**
     * Debit notes use the same UBL Invoice-2 schema as credit notes — only
     * InvoiceTypeCode differs (383 instead of 381). They raise what the
     * customer owes rather than reducing it, so the amounts here are
     * additive on top of the original invoice rather than corrections
     * against it, but they still carry the same mandatory BillingReference
     * back to that invoice (BR-KSA-56) and continue the same Previous
     * Invoice Hash chain.
     */
    public function generateForDebitNote(DebitNote $debitNote, string $invoiceTypeName, ?string $previousInvoiceHash, string $uuid, int $icv = 1): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', 'Invoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $doc->appendChild($root);

        $company = $debitNote->company;
        $client = $debitNote->client;
        $invoice = $debitNote->invoice;

        $this->append($doc, $root, 'cbc:ProfileID', 'reporting:1.0');
        $this->append($doc, $root, 'cbc:ID', $debitNote->debit_note_number);
        $this->append($doc, $root, 'cbc:UUID', $uuid);
        $this->append($doc, $root, 'cbc:IssueDate', $debitNote->issue_date->format('Y-m-d'));
        $this->append($doc, $root, 'cbc:IssueTime', $debitNote->created_at?->format('H:i:s') ?? now('UTC')->format('H:i:s'));

        $typeCode = $this->append($doc, $root, 'cbc:InvoiceTypeCode', '383');
        $typeCode->setAttribute('name', $invoiceTypeName);

        $this->append($doc, $root, 'cbc:DocumentCurrencyCode', $debitNote->currency ?: 'SAR');
        $this->append($doc, $root, 'cbc:TaxCurrencyCode', 'SAR');

        $originalLog = $invoice->zatcaInvoiceLogs()->whereIn('status', ['cleared', 'reported'])->latest('id')->first();

        $billingReference = $doc->createElement('cac:BillingReference');
        $docRef = $doc->createElement('cac:InvoiceDocumentReference');
        $this->append($doc, $docRef, 'cbc:ID', $invoice->invoice_number);
        if ($originalLog?->request_uuid) {
            $this->append($doc, $docRef, 'cbc:UUID', (string) $originalLog->request_uuid);
        }
        $billingReference->appendChild($docRef);
        $root->appendChild($billingReference);

        $root->appendChild($this->icvReference($doc, $icv));

        if ($previousInvoiceHash) {
            $root->appendChild($this->pihReference($doc, $previousInvoiceHash));
        }

        $root->appendChild($this->party($doc, 'cac:AccountingSupplierParty', [
            'name' => $company->name_ar ?: $company->name,
            'vat_number' => $company->vat_number,
            'id_scheme' => 'CRN',
            'id_value' => $company->cr_number,
            'street' => $company->street_name ?: $company->address,
            'building_number' => $company->building_number,
            'district' => $company->district,
            'city' => $company->city,
            'postal_code' => $company->postal_code,
        ]));

        $root->appendChild($this->party($doc, 'cac:AccountingCustomerParty', [
            'name' => $client->name_ar ?: $client->name,
            'vat_number' => $client->vat_number,
            'id_scheme' => $this->buyerAdditionalIdScheme($client->additional_id_type),
            'id_value' => $client->additional_id_number,
            'street' => $client->street_name,
            'building_number' => $client->building_number,
            'district' => $client->district,
            'city' => $client->city,
            'postal_code' => $client->postal_code,
        ]));

        $delivery = $doc->createElement('cac:Delivery');
        $this->append($doc, $delivery, 'cbc:ActualDeliveryDate', $debitNote->issue_date->format('Y-m-d'));
        $root->appendChild($delivery);

        // KSA-10 "Reason for issuing a Credit/Debit Note" (BR-KSA-17).
        $paymentMeans = $doc->createElement('cac:PaymentMeans');
        $this->append($doc, $paymentMeans, 'cbc:PaymentMeansCode', \App\Support\Zatca\PaymentMeansCode::forMethod(
            $debitNote->invoice?->invoicePayments()->latest('id')->value('method')
        ));
        $this->append($doc, $paymentMeans, 'cbc:InstructionNote', $debitNote->reason ?: 'Additional charge / correction');
        $root->appendChild($paymentMeans);

        $this->appendDualTaxTotal($doc, $root, (float) $debitNote->vat_total, $debitNote->items, fn ($item) => round($item->quantity * $item->unit_price, 2));

        $docCurrency = $debitNote->currency ?: 'SAR';

        $monetaryTotal = $doc->createElement('cac:LegalMonetaryTotal');
        $this->appendAmount($doc, $monetaryTotal, 'cbc:LineExtensionAmount', $debitNote->subtotal, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxExclusiveAmount', $debitNote->subtotal, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxInclusiveAmount', $debitNote->total, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:AllowanceTotalAmount', 0.0, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PrepaidAmount', 0.0, $docCurrency);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PayableAmount', $debitNote->total, $docCurrency);
        $root->appendChild($monetaryTotal);

        foreach ($debitNote->items as $index => $item) {
            $line = $doc->createElement('cac:InvoiceLine');
            $this->append($doc, $line, 'cbc:ID', (string) ($index + 1));
            $qty = $this->append($doc, $line, 'cbc:InvoicedQuantity', number_format((float) $item->quantity, 2, '.', ''));
            $qty->setAttribute('unitCode', \App\Support\Zatca\UnitCode::normalize($item->unit?->code));
            $lineNet = round($item->quantity * $item->unit_price, 2);
            $this->appendAmount($doc, $line, 'cbc:LineExtensionAmount', $lineNet, $docCurrency);

            $lineTax = $doc->createElement('cac:TaxTotal');
            $this->appendAmount($doc, $lineTax, 'cbc:TaxAmount', (float) $item->vat_amount, $docCurrency);
            $this->appendAmount($doc, $lineTax, 'cbc:RoundingAmount', $lineNet + (float) $item->vat_amount, $docCurrency);
            $line->appendChild($lineTax);

            $itemEl = $doc->createElement('cac:Item');
            $this->append($doc, $itemEl, 'cbc:Name', $item->description);
            $taxCategory = $doc->createElement('cac:ClassifiedTaxCategory');
            $this->append($doc, $taxCategory, 'cbc:ID', $this->taxCategoryCode($item));
            $this->append($doc, $taxCategory, 'cbc:Percent', number_format((float) $item->vat_rate, 2, '.', ''));
            $lineTaxScheme = $doc->createElement('cac:TaxScheme');
            $this->append($doc, $lineTaxScheme, 'cbc:ID', 'VAT');
            $taxCategory->appendChild($lineTaxScheme);
            $itemEl->appendChild($taxCategory);
            $line->appendChild($itemEl);

            $price = $doc->createElement('cac:Price');
            $this->appendAmount($doc, $price, 'cbc:PriceAmount', $item->unit_price, $docCurrency);
            $price->appendChild($this->lineAllowanceCharge($doc, $docCurrency));
            $line->appendChild($price);

            $root->appendChild($line);
        }

        return $doc->saveXML();
    }

    /**
     * Before issuing a production CSID, ZATCA requires proof the EGS can
     * generate every one of 6 document type/profile combinations — tax
     * invoice (388), credit note (381), and debit note (383), each in
     * both standard/B2B (0100000) and simplified/B2C (0200000) profiles —
     * not just the one real invoice type a company happens to have sent
     * so far. Rejects with "Missing-ComplianceSteps" naming exactly which
     * combinations are still outstanding otherwise.
     *
     * Uses the company's real seller identity (so BR-KSA-08/39 etc. still
     * hold) with a synthetic buyer/line — there is no real "sales debit
     * note" feature in Daftari (nor any requirement for one; ZATCA's own
     * reference implementations use fixed sample data for this exact
     * step too), and reusing one real invoice for all 6 would only work
     * for whichever single combination it happens to already be.
     */
    /**
     * $issuedAt must be the exact same instant the caller later passes to
     * ZatcaSyncService::buildSignedPayload() as its $issueDate — ZATCA
     * checks the QR code's own timestamp (KSA-25) against this document's
     * IssueDate/IssueTime, and a caller using separate now() calls for
     * each risks drift (canonicalization + signing both take real time)
     * that fails that check.
     */
    public function generateComplianceSample(\App\Models\Company $company, string $documentTypeCode, string $invoiceTypeName, ?string $previousInvoiceHash, string $uuid, int $icv, \DateTimeInterface $issuedAt): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', 'Invoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $doc->appendChild($root);

        $this->append($doc, $root, 'cbc:ProfileID', 'reporting:1.0');
        $this->append($doc, $root, 'cbc:ID', 'COMPLIANCE-'.$icv);
        $this->append($doc, $root, 'cbc:UUID', $uuid);
        // Must be the exact same instant passed to buildSignedPayload() as
        // its $issueDate — the QR code's own timestamp (KSA-25) is checked
        // against this IssueDate/IssueTime, so a mismatch here (e.g. a
        // second, independent now() call) fails that check.
        $this->append($doc, $root, 'cbc:IssueDate', $issuedAt->format('Y-m-d'));
        $this->append($doc, $root, 'cbc:IssueTime', $issuedAt->format('H:i:s'));


        $typeCode = $this->append($doc, $root, 'cbc:InvoiceTypeCode', $documentTypeCode);
        $typeCode->setAttribute('name', $invoiceTypeName);

        $this->append($doc, $root, 'cbc:DocumentCurrencyCode', 'SAR');
        $this->append($doc, $root, 'cbc:TaxCurrencyCode', 'SAR');

        // UBL's InvoiceType sequence places cac:BillingReference before
        // cac:AdditionalDocumentReference (ICV/PIH use the latter) —
        // omitting BillingReference entirely is fine (it's optional), but
        // once any AdditionalDocumentReference has been emitted, the
        // sequence position for BillingReference has already passed and
        // can't be emitted after it without violating element order.
        //
        // BR-KSA-56: a billing reference is mandatory for credit (381) and
        // debit (383) notes — the compliance sample doesn't correct a real
        // document, so this just needs to be present and well-formed.
        if ($documentTypeCode !== '388') {
            $billingReference = $doc->createElement('cac:BillingReference');
            $docRef = $doc->createElement('cac:InvoiceDocumentReference');
            $this->append($doc, $docRef, 'cbc:ID', 'COMPLIANCE-SAMPLE-SOURCE');
            $billingReference->appendChild($docRef);
            $root->appendChild($billingReference);
        }

        $root->appendChild($this->icvReference($doc, $icv));

        if ($previousInvoiceHash) {
            $root->appendChild($this->pihReference($doc, $previousInvoiceHash));
        }

        $root->appendChild($this->party($doc, 'cac:AccountingSupplierParty', [
            'name' => $company->name_ar ?: $company->name,
            'vat_number' => $company->vat_number,
            'id_scheme' => 'CRN',
            'id_value' => $company->cr_number,
            'street' => $company->street_name ?: $company->address,
            'building_number' => $company->building_number,
            'district' => $company->district,
            'city' => $company->city,
            'postal_code' => $company->postal_code,
        ]));

        $root->appendChild($this->party($doc, 'cac:AccountingCustomerParty', [
            'name' => 'ZATCA Compliance Test Buyer',
            'vat_number' => '300000000000003',
            'id_scheme' => 'CRN',
            'id_value' => '1000000000',
            'street' => 'King Fahd Road',
            'building_number' => '1111',
            'district' => 'Al Olaya',
            'city' => 'Riyadh',
            'postal_code' => '12222',
        ]));

        $delivery = $doc->createElement('cac:Delivery');
        $this->append($doc, $delivery, 'cbc:ActualDeliveryDate', $issuedAt->format('Y-m-d'));
        $root->appendChild($delivery);

        $paymentMeans = $doc->createElement('cac:PaymentMeans');
        $this->append($doc, $paymentMeans, 'cbc:PaymentMeansCode', '1');
        if ($documentTypeCode !== '388') {
            // KSA-10 (BR-KSA-17): the reason for issuing a credit/debit
            // note — nested under cac:PaymentMeans per UBL's
            // PaymentMeansType, not a top-level Invoice-document child.
            $this->append($doc, $paymentMeans, 'cbc:InstructionNote', 'ZATCA compliance sample');
        }
        $root->appendChild($paymentMeans);

        $sampleItem = (object) ['vat_rate' => 15.0, 'vat_amount' => 0.60, 'taxRate' => null];
        $this->appendDualTaxTotal($doc, $root, 0.60, [$sampleItem], fn () => 4.00);

        $monetaryTotal = $doc->createElement('cac:LegalMonetaryTotal');
        $this->appendAmount($doc, $monetaryTotal, 'cbc:LineExtensionAmount', 4.00);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxExclusiveAmount', 4.00);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:TaxInclusiveAmount', 4.60);
        $this->appendAmount($doc, $monetaryTotal, 'cbc:PayableAmount', 4.60);
        $root->appendChild($monetaryTotal);

        $line = $doc->createElement('cac:InvoiceLine');
        $this->append($doc, $line, 'cbc:ID', '1');
        $qty = $this->append($doc, $line, 'cbc:InvoicedQuantity', '2.00');
        $qty->setAttribute('unitCode', 'PCE');
        $this->appendAmount($doc, $line, 'cbc:LineExtensionAmount', 4.00);

        $lineTax = $doc->createElement('cac:TaxTotal');
        $this->appendAmount($doc, $lineTax, 'cbc:TaxAmount', 0.60);
        $this->appendAmount($doc, $lineTax, 'cbc:RoundingAmount', 4.60);
        $line->appendChild($lineTax);

        $itemEl = $doc->createElement('cac:Item');
        $this->append($doc, $itemEl, 'cbc:Name', 'Compliance Test Item');
        $taxCategory = $doc->createElement('cac:ClassifiedTaxCategory');
        $this->append($doc, $taxCategory, 'cbc:ID', 'S');
        $this->append($doc, $taxCategory, 'cbc:Percent', '15.00');
        $lineTaxScheme = $doc->createElement('cac:TaxScheme');
        $this->append($doc, $lineTaxScheme, 'cbc:ID', 'VAT');
        $taxCategory->appendChild($lineTaxScheme);
        $itemEl->appendChild($taxCategory);
        $line->appendChild($itemEl);

        $price = $doc->createElement('cac:Price');
        $this->appendAmount($doc, $price, 'cbc:PriceAmount', 2.00);
        $line->appendChild($price);

        $root->appendChild($line);

        return $doc->saveXML();
    }

    public function newUuid(): string
    {
        return (string) Str::uuid();
    }

    /**
     * $data['name'] feeds cac:PartyLegalEntity/cbc:RegistrationName —
     * UBL allows exactly one value here, no separate English/Arabic
     * slots, so every caller passes $company->name_ar ?: $company->name
     * (or the client/supplier equivalent): the Arabic name as registered
     * on the Commercial Registration when one is on file, since that's
     * the name ZATCA's own backend is most likely to cross-check against,
     * falling back to English only when no Arabic name was ever entered.
     */
    private function party(DOMDocument $doc, string $wrapperTag, array $data): \DOMElement
    {
        $wrapper = $doc->createElement($wrapperTag);
        $party = $doc->createElement('cac:Party');

        // UBL PartyType element order matters: PartyIdentification, then
        // PostalAddress, then PartyTaxScheme, then PartyLegalEntity — ZATCA's
        // validator (BR-KSA-08) rejects the seller party without a
        // PartyIdentification carrying a recognised scheme (CRN, MOM, MLS,
        // SAG, OTH, 700) and alphanumeric-only ID.
        if (! empty($data['id_value']) && ! empty($data['id_scheme'])) {
            $identification = $doc->createElement('cac:PartyIdentification');
            $id = $this->append($doc, $identification, 'cbc:ID', preg_replace('/[^A-Za-z0-9]/', '', (string) $data['id_value']));
            $id->setAttribute('schemeID', $data['id_scheme']);
            $party->appendChild($identification);
        }

        $hasAddress = ! empty($data['street']) || ! empty($data['city']) || ! empty($data['building_number']) || ! empty($data['district']) || ! empty($data['postal_code']);

        if ($hasAddress) {
            // UBL's PostalAddressType requires StreetName before
            // BuildingName/BuildingNumber — ZATCA's XSD validation rejects
            // the reverse order outright (and, since a schema violation
            // aborts deeper validation, was also the real cause behind
            // otherwise-inexplicable "missing ICV"/"missing seller VAT"
            // business-rule errors reported alongside it).
            $address = $doc->createElement('cac:PostalAddress');
            if (! empty($data['street'])) {
                $this->append($doc, $address, 'cbc:StreetName', $data['street']);
            }
            if (! empty($data['building_number'])) {
                $this->append($doc, $address, 'cbc:BuildingNumber', $data['building_number']);
            }
            if (! empty($data['district'])) {
                $this->append($doc, $address, 'cbc:CitySubdivisionName', $data['district']);
            }
            if (! empty($data['city'])) {
                $this->append($doc, $address, 'cbc:CityName', $data['city']);
            }
            if (! empty($data['postal_code'])) {
                $this->append($doc, $address, 'cbc:PostalZone', $data['postal_code']);
            }
            $country = $doc->createElement('cac:Country');
            $this->append($doc, $country, 'cbc:IdentificationCode', 'SA');
            $address->appendChild($country);
            $party->appendChild($address);
        }

        if (! empty($data['vat_number'])) {
            // UBL's PartyTaxSchemeType ends its sequence with a mandatory
            // (not optional) cac:TaxScheme — omitting it, as we previously
            // did, is itself an XSD violation, and since it sits inside
            // the same AccountingSupplierParty subtree as the seller's
            // CompanyID, this was also the real cause of the "missing
            // seller VAT number" (BR-KSA-39) error reported alongside it.
            $taxScheme = $doc->createElement('cac:PartyTaxScheme');
            $this->append($doc, $taxScheme, 'cbc:CompanyID', str_pad(preg_replace('/[^0-9]/', '', (string) $data['vat_number']), 15, '0', STR_PAD_LEFT));
            $scheme = $doc->createElement('cac:TaxScheme');
            $this->append($doc, $scheme, 'cbc:ID', 'VAT');
            $taxScheme->appendChild($scheme);
            $party->appendChild($taxScheme);
        }

        $legalEntity = $doc->createElement('cac:PartyLegalEntity');
        $this->append($doc, $legalEntity, 'cbc:RegistrationName', $data['name'] ?: '');
        $party->appendChild($legalEntity);

        $wrapper->appendChild($party);

        return $wrapper;
    }

    /**
     * ZATCA's dual-currency EN16931 profile requires exactly two document
     * level cac:TaxTotal (BG-22) elements even though DocumentCurrencyCode
     * and TaxCurrencyCode are both always SAR here: one bare (TaxAmount
     * only — BR-KSA-EN16931-09) and one carrying the BG-23 VAT breakdown
     * as cac:TaxSubtotal, one per distinct VAT rate/category
     * (BR-KSA-EN16931-08). Confirmed against a working reference ZATCA
     * integration — both rules fire unless both TaxTotal elements exist.
     */
    /**
     * QA follow-up finding: $netAmount and each line's own vat_amount are
     * both computed pre-discount, so with a header-level discount this
     * breakdown's TaxSubtotal entries summed to the pre-discount VAT —
     * disagreeing with both the bare TaxTotal above (built from the
     * already-discounted $vatTotal) and with TaxExclusiveAmount in
     * LegalMonetaryTotal (built from the already-discounted subtotal,
     * see documentAllowanceCharge()'s caller). $discountTotal lets every
     * group's taxable/tax be scaled down by the same post-discount share
     * of the subtotal that ComputesDiscount::discountedVatTotal() already
     * applies at the header level — the standard "discount allocated
     * proportionally across tax categories" UBL treatment, and the only
     * way the three disagreeing totals above can ever reconcile. Callers
     * with nothing that discounts (prepayment/credit note/debit note/
     * compliance sample) simply never pass it, leaving this a no-op.
     */
    private function appendDualTaxTotal(DOMDocument $doc, \DOMElement $root, float $vatTotal, iterable $items, \Closure $netAmount, float $discountTotal = 0.0): void
    {
        $bare = $doc->createElement('cac:TaxTotal');
        $this->appendAmount($doc, $bare, 'cbc:TaxAmount', $vatTotal);
        $root->appendChild($bare);

        $withBreakdown = $doc->createElement('cac:TaxTotal');
        $this->appendAmount($doc, $withBreakdown, 'cbc:TaxAmount', $vatTotal);

        // One breakdown row per (tax category, rate, exemption reason) — see
        // taxGroups(): a zero-rated and an exempt line can share 0% but are
        // different legal categories, and different VATEX reasons must not
        // be merged into one row.
        $groups = $this->taxGroups($items, $netAmount);

        $preDiscountTaxable = array_sum(array_column($groups, 'taxable'));
        $discountRatio = $preDiscountTaxable > 0.0 ? ($preDiscountTaxable - $discountTotal) / $preDiscountTaxable : 1.0;
        // The same per-group allowances documentAllowanceCharges() emitted,
        // so each row's taxable amount is exactly its lines' net minus its
        // allowance (BR-S-08 and the Z/E/O equivalents).
        $allowances = $discountTotal > 0.0 ? $this->allocateDiscount($groups, $discountTotal) : [];

        foreach ($groups as $key => $group) {
            $subtotal = $doc->createElement('cac:TaxSubtotal');
            $this->appendAmount($doc, $subtotal, 'cbc:TaxableAmount', $discountTotal > 0.0
                ? round(round((float) $group['taxable'], 2) - $allowances[$key], 2)
                : round((float) $group['taxable'] * $discountRatio, 2));
            $this->appendAmount($doc, $subtotal, 'cbc:TaxAmount', round((float) $group['tax'] * $discountRatio, 2));

            $category = $doc->createElement('cac:TaxCategory');
            $this->append($doc, $category, 'cbc:ID', $group['code']);
            $this->append($doc, $category, 'cbc:Percent', $group['rate']);

            // BR-KSA-23/24/69/78, BR-KSA-83: Exempt (E), Zero-rated (Z) and
            // Not-subject-to-VAT (O) breakdowns must carry a VATEX-SA-*
            // reason code and text; BR-S-10 forbids either element on a
            // Standard (S) breakdown, so this only fires for E/Z/O and
            // only once the rate carries one.
            if (in_array($group['code'], ['E', 'Z', 'O'], true) && $group['reason_code']) {
                $this->append($doc, $category, 'cbc:TaxExemptionReasonCode', $group['reason_code']);
                $reasonText = $group['code'] === 'O' ? $group['reason_text'] : VatExemptionReason::text($group['reason_code']);
                if ($reasonText) {
                    $this->append($doc, $category, 'cbc:TaxExemptionReason', $reasonText);
                }
            }

            $scheme = $doc->createElement('cac:TaxScheme');
            $this->append($doc, $scheme, 'cbc:ID', 'VAT');
            $category->appendChild($scheme);
            $subtotal->appendChild($category);

            $withBreakdown->appendChild($subtotal);
        }

        $root->appendChild($withBreakdown);
    }

    /**
     * KSA's mandatory Invoice Counter Value — a company-wide, ever
     * incrementing sequence across every document (invoice or credit note)
     * ever submitted, distinct from the invoice's own business-facing
     * number and from the PIH hash chain.
     */
    private function icvReference(DOMDocument $doc, int $icv): \DOMElement
    {
        $ref = $doc->createElement('cac:AdditionalDocumentReference');
        $this->append($doc, $ref, 'cbc:ID', 'ICV');
        $this->append($doc, $ref, 'cbc:UUID', (string) $icv);

        return $ref;
    }

    private function pihReference(DOMDocument $doc, string $previousInvoiceHash): \DOMElement
    {
        $pih = $doc->createElement('cac:AdditionalDocumentReference');
        $this->append($doc, $pih, 'cbc:ID', 'PIH');
        $attachment = $doc->createElement('cac:Attachment');
        $binary = $doc->createElement('cbc:EmbeddedDocumentBinaryObject', $previousInvoiceHash);
        $binary->setAttribute('mimeCode', 'text/plain');
        $attachment->appendChild($binary);
        $pih->appendChild($attachment);

        return $pih;
    }

    /**
     * BR-KSA-73/80: a final invoice that settles an earlier advance must
     * reference that prepayment (386) invoice's own number/date/time —
     * same AdditionalDocumentReference family ICV/PIH already use above,
     * just carrying the 386 document's identity instead of a chain
     * value.
     */
    private function prepaymentReference(DOMDocument $doc, PrepaymentInvoice $prepayment): \DOMElement
    {
        $ref = $doc->createElement('cac:AdditionalDocumentReference');
        $this->append($doc, $ref, 'cbc:ID', $prepayment->prepayment_number);
        $this->append($doc, $ref, 'cbc:IssueDate', $prepayment->issue_date->format('Y-m-d'));
        $this->append($doc, $ref, 'cbc:IssueTime', $prepayment->created_at?->format('H:i:s') ?? now('UTC')->format('H:i:s'));
        $this->append($doc, $ref, 'cbc:DocumentTypeCode', '386');

        return $ref;
    }

    /**
     * A single document-level discount, expressed as the UBL
     * cac:AllowanceCharge ZATCA expects to back up LegalMonetaryTotal's
     * AllowanceTotalAmount (BR-CO-11: their sum must match). Our invoices
     * only track one header-level discount rather than a per-line one, so
     * this uses the dominant VAT rate among the invoice's lines as the
     * category/percentage context.
     */
    private function documentAllowanceCharge(DOMDocument $doc, float $discountTotal, iterable $items, string $currency = 'SAR'): \DOMElement
    {
        $rate = 0.0;
        foreach ($items as $item) {
            $rate = (float) $item->vat_rate;
            break;
        }

        $allowance = $doc->createElement('cac:AllowanceCharge');
        $this->append($doc, $allowance, 'cbc:ID', '1');
        $this->append($doc, $allowance, 'cbc:ChargeIndicator', 'false');
        $this->append($doc, $allowance, 'cbc:AllowanceChargeReason', 'discount');
        $this->appendAmount($doc, $allowance, 'cbc:Amount', $discountTotal, $currency);

        $category = $doc->createElement('cac:TaxCategory');
        $id = $this->append($doc, $category, 'cbc:ID', $rate > 0 ? 'S' : 'Z');
        $id->setAttribute('schemeAgencyID', '6');
        $id->setAttribute('schemeID', 'UN/ECE 5305');
        $this->append($doc, $category, 'cbc:Percent', number_format($rate, 2, '.', ''));
        $scheme = $doc->createElement('cac:TaxScheme');
        $schemeId = $this->append($doc, $scheme, 'cbc:ID', 'VAT');
        $schemeId->setAttribute('schemeAgencyID', '6');
        $schemeId->setAttribute('schemeID', 'UN/ECE 5153');
        $category->appendChild($scheme);
        $allowance->appendChild($category);

        return $allowance;
    }

    /**
     * The document-level allowance(s). With no discount this is the single
     * always-present zero allowance (see documentAllowanceCharge()). With a
     * header discount there is one allowance per VAT category/rate present
     * on the invoice, each carrying that category's proportional share, so
     * that per category: taxable amount = sum of line nets - allowances
     * (BR-S-08, BR-Z-08, BR-E-08, BR-O-08). A single allowance tagged with
     * one line's category cannot satisfy that on a mixed-rate invoice.
     *
     * @return list<\DOMElement>
     */
    private function documentAllowanceCharges(DOMDocument $doc, float $discountTotal, iterable $items, \Closure $netAmount, string $currency = 'SAR'): array
    {
        if ($discountTotal <= 0.0) {
            return [$this->documentAllowanceCharge($doc, $discountTotal, $items, $currency)];
        }

        $groups = $this->taxGroups($items, $netAmount);
        $allowances = $this->allocateDiscount($groups, $discountTotal);

        $out = [];
        $n = 0;
        foreach ($groups as $key => $group) {
            $n++;
            $allowance = $doc->createElement('cac:AllowanceCharge');
            $this->append($doc, $allowance, 'cbc:ID', (string) $n);
            $this->append($doc, $allowance, 'cbc:ChargeIndicator', 'false');
            $this->append($doc, $allowance, 'cbc:AllowanceChargeReason', 'discount');
            $this->appendAmount($doc, $allowance, 'cbc:Amount', $allowances[$key], $currency);

            $category = $doc->createElement('cac:TaxCategory');
            $id = $this->append($doc, $category, 'cbc:ID', $group['code']);
            $id->setAttribute('schemeAgencyID', '6');
            $id->setAttribute('schemeID', 'UN/ECE 5305');
            $this->append($doc, $category, 'cbc:Percent', $group['rate']);
            $scheme = $doc->createElement('cac:TaxScheme');
            $schemeId = $this->append($doc, $scheme, 'cbc:ID', 'VAT');
            $schemeId->setAttribute('schemeAgencyID', '6');
            $schemeId->setAttribute('schemeID', 'UN/ECE 5153');
            $category->appendChild($scheme);
            $allowance->appendChild($category);

            $out[] = $allowance;
        }

        return $out;
    }

    /**
     * Splits a header discount across the VAT groups in proportion to each
     * group's net, rounded to 2 dp, the last group absorbing the rounding
     * remainder so the allowances always sum to exactly the discount.
     *
     * @param  array<string, array{taxable: float}>  $groups
     * @return array<string, float>
     */
    private function allocateDiscount(array $groups, float $discountTotal): array
    {
        $pre = array_sum(array_column($groups, 'taxable'));
        $out = [];
        $allocated = 0.0;
        $last = array_key_last($groups);
        foreach ($groups as $key => $group) {
            if ($key === $last) {
                $out[$key] = round($discountTotal - $allocated, 2);
            } else {
                $out[$key] = $pre > 0.0 ? round($discountTotal * (float) $group['taxable'] / $pre, 2) : 0.0;
                $allocated += $out[$key];
            }
        }

        return $out;
    }

    /**
     * Lines grouped by (tax category, rate, exemption reason) — one entry
     * per VAT breakdown row.
     *
     * @return array<string, array<string, mixed>>
     */
    private function taxGroups(iterable $items, \Closure $netAmount): array
    {
        $groups = [];
        foreach ($items as $item) {
            $rate = number_format((float) $item->vat_rate, 2, '.', '');
            $code = $this->taxCategoryCode($item);
            $reasonCode = $item->taxRate?->exemption_reason_code;
            $reasonText = $code === 'O' ? $item->taxRate?->exemption_reason_text : null;
            $key = $code.'|'.$rate.'|'.$reasonCode.'|'.$reasonText;
            $groups[$key]['code'] = $code;
            $groups[$key]['rate'] = $rate;
            $groups[$key]['reason_code'] = $reasonCode;
            $groups[$key]['reason_text'] = $reasonText;
            $groups[$key]['taxable'] = ($groups[$key]['taxable'] ?? 0) + $netAmount($item);
            $groups[$key]['tax'] = ($groups[$key]['tax'] ?? 0) + (float) $item->vat_amount;
        }

        return $groups;
    }

    /**
     * The line-level counterpart to documentAllowanceCharge() above, nested
     * under cac:Price per UBL's PriceType — confirmed present (Amount
     * 0.00, no per-line discount tracked here) on a real ZATCA-cleared
     * invoice, so every line carries one unconditionally rather than only
     * when a per-line discount exists.
     */
    private function lineAllowanceCharge(DOMDocument $doc, string $currency, float $discount = 0.0, ?float $baseAmount = null): \DOMElement
    {
        $allowance = $doc->createElement('cac:AllowanceCharge');
        $this->append($doc, $allowance, 'cbc:ChargeIndicator', 'false');
        $this->append($doc, $allowance, 'cbc:AllowanceChargeReason', 'Applied Discount');
        $this->appendAmount($doc, $allowance, 'cbc:Amount', $discount, $currency);
        if ($baseAmount !== null && $discount > 0.0) {
            $this->appendAmount($doc, $allowance, 'cbc:BaseAmount', $baseAmount, $currency);
        }

        return $allowance;
    }

    /**
     * The per-unit discount and gross (list) price of a discounted invoice
     * line, or [] when the line has none. The discount is derived as
     * list - net (both to 2 dp) rather than recomputed from the percent, so
     * the XML always satisfies BT-146 = BT-148 - BT-147 to the cent.
     */
    private function lineDiscountAmounts(object $item): array
    {
        if (! isset($item->list_price) || $item->list_price === null || empty($item->discount_type)) {
            return [];
        }

        $base = round((float) $item->list_price, 2);
        $discount = round($base - round((float) $item->unit_price, 2), 2);

        return $discount > 0.0 ? ['base' => $base, 'discount' => $discount] : [];
    }

    /**
     * ZATCA's Buyer Additional ID (KSA-25) — identifies a buyer who has no
     * VAT number via another approved scheme instead. Mirrors the values
     * Client::additional_id_type accepts (see ClientController).
     */
    private function buyerAdditionalIdScheme(?string $type): ?string
    {
        return match ($type) {
            'national_id' => 'NAT',
            'iqama' => 'IQA',
            'passport' => 'PAS',
            'gcc_id' => 'GCC',
            default => null,
        };
    }

    /**
     * ZATCA's ClassifiedTaxCategory/ID for a sales line: S (standard-rated),
     * Z (zero-rated — still a taxable supply, e.g. exports), E (exempt —
     * a supply VAT law expressly excludes, e.g. residential rent), or O
     * (not subject to VAT at all — outside VAT's scope entirely). All
     * three of Z/E/O charge 0 SAR of VAT, so they can't be told apart from
     * vat_rate alone — this uses the line's linked TaxRate (Settings → Tax
     * rates) when one is set, and only falls back to the old "0% ⇒
     * zero-rated" guess for lines created before tax rate management
     * existed (tax_rate_id null). The compliance-check sample line
     * (generateComplianceSample()) is a stdClass stand-in with taxRate
     * forced to null, so it also falls through to that guess.
     */
    private function taxCategoryCode(InvoiceItem|CreditNoteItem|DebitNoteItem|\stdClass $item): string
    {
        return match ($item->taxRate?->type) {
            TaxRate::TYPE_EXEMPT => 'E',
            TaxRate::TYPE_ZERO_RATED => 'Z',
            TaxRate::TYPE_STANDARD => 'S',
            TaxRate::TYPE_NOT_SUBJECT => 'O',
            default => (float) $item->vat_rate > 0 ? 'S' : 'Z',
        };
    }

    private function append(DOMDocument $doc, \DOMElement $parent, string $tag, string $value): \DOMElement
    {
        $el = $doc->createElement($tag, htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
        $parent->appendChild($el);

        return $el;
    }

    /**
     * $currency defaults to SAR — correct for the two document-level
     * cac:TaxTotal blocks (bare + breakdown) and cac:TaxSubtotal, which
     * per ZATCA's dual-currency profile are always expressed in
     * TaxCurrencyCode (hardcoded SAR above, since accounting is always
     * kept in SAR here) regardless of the invoice's own currency. Every
     * other monetary amount — LegalMonetaryTotal, line amounts, Price —
     * must instead match cbc:DocumentCurrencyCode, so those call sites
     * pass the invoice/credit-note's actual currency explicitly.
     */
    private function appendAmount(DOMDocument $doc, \DOMElement $parent, string $tag, float $amount, string $currency = 'SAR'): \DOMElement
    {
        $el = $this->append($doc, $parent, $tag, number_format($amount, 2, '.', ''));
        $el->setAttribute('currencyID', $currency);

        return $el;
    }
}
