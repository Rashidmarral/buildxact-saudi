<?php

namespace App\Services\Accounting;

use App\Models\Bill;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\CustomsDeclaration;
use App\Models\DebitNote;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\TaxRate;

/**
 * Breaks a period's VAT down into the boxes of the ZATCA VAT return:
 * sales by VAT treatment (standard, healthcare/education, zero-rated
 * domestic, exports, exempt) and purchases by origin (domestic, imports
 * at customs, reverse charge, zero-rated, exempt), each with a taxable
 * amount, an adjustments column (credit/debit notes) and the VAT.
 *
 * Everything is in the company's base currency. Invoice amounts are
 * scaled to the invoice's net-of-discount subtotal and stored VAT so the
 * boxes always reconcile with the document totals the rest of the VAT
 * report uses.
 */
class VatReturnBoxesService
{
    public const SALES_BOXES = ['standard', 'healthcare_education', 'zero_domestic', 'exports', 'exempt'];

    public const PURCHASE_BOXES = ['standard', 'imports_customs', 'imports_reverse_charge', 'zero_rated', 'exempt'];

    private const EXPORT_CODES = ['VATEX-SA-32', 'VATEX-SA-33', 'VATEX-SA-34-1', 'VATEX-SA-34-2', 'VATEX-SA-34-3', 'VATEX-SA-34-4', 'VATEX-SA-34-5'];

    private const HEALTH_EDU_CODES = ['VATEX-SA-HEA', 'VATEX-SA-EDU'];

    /**
     * @return array{sales: array<string, array{amount: float, adjustment: float, vat: float, vat_adjustment: float}>, purchases: array<string, array{amount: float, adjustment: float, vat: float, vat_adjustment: float}>, totals: array<string, float>}
     */
    public function calculate(Company $company, $from, $to): array
    {
        $sales = $this->blank(self::SALES_BOXES);
        $purchases = $this->blank(self::PURCHASE_BOXES);

        $invoices = Invoice::with('items.taxRate')
            ->where('company_id', $company->id)
            ->whereBetween('issue_date', [$from, $to])
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->get();

        foreach ($invoices as $invoice) {
            $this->addDocument($sales, $invoice->items, (float) $invoice->subtotal, (float) $invoice->discount_total, (float) $invoice->vat_total, (float) $invoice->exchange_rate, 1, false);
        }

        $creditNotes = CreditNote::with('items.taxRate')
            ->where('company_id', $company->id)
            ->whereBetween('issue_date', [$from, $to])
            ->where('status', 'issued')
            ->get();

        foreach ($creditNotes as $note) {
            $this->addDocument($sales, $note->items, (float) $note->subtotal, 0.0, (float) $note->vat_total, (float) $note->exchange_rate, -1, true);
        }

        $debitNotes = DebitNote::with('items.taxRate')
            ->where('company_id', $company->id)
            ->whereBetween('issue_date', [$from, $to])
            ->where('status', 'issued')
            ->get();

        foreach ($debitNotes as $note) {
            $this->addDocument($sales, $note->items, (float) $note->subtotal, 0.0, (float) $note->vat_total, (float) $note->exchange_rate, 1, true);
        }

        $bills = Bill::with('items')
            ->where('company_id', $company->id)
            ->whereBetween('bill_date', [$from, $to])
            ->whereNotIn('status', ['draft', 'void'])
            ->get();

        foreach ($bills as $bill) {
            $rate = (float) $bill->exchange_rate ?: 1.0;
            $net = round(((float) $bill->subtotal - (float) $bill->discount_total) * $rate, 2);

            if ($bill->reverse_charge) {
                $purchases['imports_reverse_charge']['amount'] += $net;
                $purchases['imports_reverse_charge']['vat'] += (float) $bill->reverse_charge_vat;

                continue;
            }

            $vat = round((float) $bill->vat_total * $rate, 2);
            // A bill carries only a per-line rate, so a 0% bill cannot be
            // told apart from an exempt purchase — it lands in zero-rated.
            $box = $vat > 0.004 ? 'standard' : 'zero_rated';
            $purchases[$box]['amount'] += $net;
            $purchases[$box]['vat'] += $vat;
        }

        $expenses = Expense::where('company_id', $company->id)
            ->whereBetween('expense_date', [$from, $to])
            ->where('status', '!=', 'rejected')
            ->get();

        foreach ($expenses as $expense) {
            $box = match ($expense->tax_category) {
                'zero_rated' => 'zero_rated',
                'exempt' => 'exempt',
                default => (float) $expense->vat_amount > 0.004 ? 'standard' : 'zero_rated',
            };
            $purchases[$box]['amount'] += (float) $expense->amount;
            $purchases[$box]['vat'] += (float) $expense->vat_amount;
        }

        $customs = CustomsDeclaration::where('company_id', $company->id)
            ->whereBetween('declaration_date', [$from, $to])
            ->get();

        foreach ($customs as $declaration) {
            $purchases['imports_customs']['amount'] += $declaration->vatBase();
            $purchases['imports_customs']['vat'] += (float) $declaration->vat_amount;
        }

        $sales = $this->rounded($sales);
        $purchases = $this->rounded($purchases);

        return [
            'sales' => $sales,
            'purchases' => $purchases,
            'totals' => [
                'sales_vat' => round(array_sum(array_map(fn ($b) => $b['vat'] + $b['vat_adjustment'], $sales)), 2),
                'purchases_vat' => round(array_sum(array_map(fn ($b) => $b['vat'] + $b['vat_adjustment'], $purchases)), 2),
                'credit_note_vat' => round((float) $creditNotes->sum(fn ($n) => (float) $n->vat_total * ((float) $n->exchange_rate ?: 1.0)), 2),
                'debit_note_vat' => round((float) $debitNotes->sum(fn ($n) => (float) $n->vat_total * ((float) $n->exchange_rate ?: 1.0)), 2),
                'import_vat' => round((float) $customs->sum('vat_amount'), 2),
                'reverse_charge_vat' => round((float) $bills->where('reverse_charge', true)->sum('reverse_charge_vat'), 2),
            ],
        ];
    }

    /**
     * Classify one document's lines into sales boxes. A document with no
     * lines falls back to its header totals in the standard (or
     * zero-rated, when it carries no VAT) box.
     */
    private function addDocument(array &$boxes, $items, float $subtotal, float $discount, float $vatTotal, float $exchangeRate, int $sign, bool $adjustment): void
    {
        $rate = $exchangeRate ?: 1.0;
        $amountKey = $adjustment ? 'adjustment' : 'amount';
        $vatKey = $adjustment ? 'vat_adjustment' : 'vat';

        if ($items->isEmpty()) {
            $box = $vatTotal > 0.004 ? 'standard' : 'zero_domestic';
            $boxes[$box][$amountKey] += $sign * ($subtotal - $discount) * $rate;
            $boxes[$box][$vatKey] += $sign * $vatTotal * $rate;

            return;
        }

        $amountScale = $subtotal > 0.004 ? ($subtotal - $discount) / $subtotal : 1.0;
        $lineVatSum = (float) $items->sum('vat_amount');
        $vatScale = $lineVatSum > 0.004 ? $vatTotal / $lineVatSum : 1.0;

        foreach ($items as $item) {
            $box = $this->salesBox($item);

            if ($box === null) {
                continue;
            }

            $lineAmount = (float) $item->quantity * (float) $item->unit_price * $amountScale;
            $boxes[$box][$amountKey] += $sign * $lineAmount * $rate;
            $boxes[$box][$vatKey] += $sign * (float) $item->vat_amount * $vatScale * $rate;
        }
    }

    private function salesBox($item): ?string
    {
        $taxRate = $item->taxRate;

        if (! $taxRate) {
            return (float) $item->vat_rate > 0 ? 'standard' : 'zero_domestic';
        }

        return match ($taxRate->type) {
            TaxRate::TYPE_STANDARD => 'standard',
            TaxRate::TYPE_EXEMPT => 'exempt',
            TaxRate::TYPE_NOT_SUBJECT => null,
            default => in_array($taxRate->exemption_reason_code, self::EXPORT_CODES, true)
                ? 'exports'
                : (in_array($taxRate->exemption_reason_code, self::HEALTH_EDU_CODES, true) ? 'healthcare_education' : 'zero_domestic'),
        };
    }

    private function blank(array $keys): array
    {
        $row = ['amount' => 0.0, 'adjustment' => 0.0, 'vat' => 0.0, 'vat_adjustment' => 0.0];

        return array_fill_keys($keys, $row);
    }

    private function rounded(array $boxes): array
    {
        foreach ($boxes as $key => $row) {
            $boxes[$key] = array_map(fn ($v) => round($v, 2), $row);
        }

        return $boxes;
    }
}
