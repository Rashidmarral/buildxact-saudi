<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\DebitNote;
use App\Models\DebitNoteItem;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\TaxRate;
use App\Services\Zatca\ZatcaXmlGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A self-made stand-in for ZATCA's validator, which can't be downloaded in
 * CI: it generates many random invoices through the app's own totals and
 * XML generator and checks the EN16931 / ZATCA arithmetic business rules
 * (BR-CO-10, 13, 14, 15, 16, 17 and BR-S-08) on the produced XML. A single
 * failing rule is a clearance rejection in production.
 */
class ZatcaArithmeticFuzzTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Fuzz Co.', 'slug' => 'fz-'.uniqid(), 'vat_number' => '300012345600003']);
        TaxRate::seedDefaults($this->company->id);
    }

    private function build(array $lines, string $discountType, float $discountValue): Invoice
    {
        $client = Client::create(['company_id' => $this->company->id, 'name' => 'Buyer']);
        $invoice = Invoice::create([
            'company_id' => $this->company->id, 'client_id' => $client->id, 'invoice_number' => 'F-'.uniqid(),
            'type' => 'standard', 'issue_date' => now()->toDateString(), 'currency' => 'SAR',
            'discount_type' => $discountType, 'discount_value' => $discountValue,
        ]);
        foreach ($lines as $i => $data) {
            $line = new InvoiceItem($data + ['invoice_id' => $invoice->id, 'description' => 'L'.$i, 'sort_order' => $i]);
            $line->recalculate();
            $line->save();
        }
        $invoice->refresh();
        $invoice->recalculateTotals();

        return $invoice->load('items.taxRate', 'company', 'client');
    }

    /** @return list<string> the broken rules */
    private function violations(string $xml): array
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $x = new \DOMXPath($dom);
        $x->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $x->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $n = fn (string $q) => round((float) $x->evaluate("number($q)"), 2);
        $bad = [];

        $lineSum = 0.0;
        $byCat = [];
        foreach ($x->query('/*/cac:InvoiceLine') as $line) {
            $net = round((float) $x->evaluate('number(cbc:LineExtensionAmount)', $line), 2);
            $qty = (float) $x->evaluate('number(cbc:InvoicedQuantity)', $line);
            $price = (float) $x->evaluate('number(cac:Price/cbc:PriceAmount)', $line);
            $lineSum += $net;
            if (abs($net - round($qty * $price, 2)) > 0.005) {
                $bad[] = "line net {$net} != qty {$qty} x price {$price}";
            }
            $key = $x->evaluate('string(cac:Item/cac:ClassifiedTaxCategory/cbc:ID)', $line).'|'.$x->evaluate('string(cac:Item/cac:ClassifiedTaxCategory/cbc:Percent)', $line);
            $byCat[$key] = ($byCat[$key] ?? 0) + $net;
        }
        $lineSum = round($lineSum, 2);

        $lineExt = $n('/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount');
        $allow = $n('/*/cac:LegalMonetaryTotal/cbc:AllowanceTotalAmount');
        $taxExcl = $n('/*/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount');
        $taxIncl = $n('/*/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount');
        $prepaid = $n('/*/cac:LegalMonetaryTotal/cbc:PrepaidAmount');
        $payable = $n('/*/cac:LegalMonetaryTotal/cbc:PayableAmount');
        $vat = $n('/*/cac:TaxTotal[cac:TaxSubtotal]/cbc:TaxAmount');
        $bare = $n('/*/cac:TaxTotal[not(cac:TaxSubtotal)]/cbc:TaxAmount');

        $allowSum = 0.0;
        foreach ($x->query('/*/cac:AllowanceCharge[cbc:ChargeIndicator="false"]/cbc:Amount') as $a) {
            $allowSum += (float) $a->textContent;
        }
        $subTax = 0.0;
        $subTaxable = [];
        foreach ($x->query('/*/cac:TaxTotal/cac:TaxSubtotal') as $s) {
            $taxable = round((float) $x->evaluate('number(cbc:TaxableAmount)', $s), 2);
            $tax = round((float) $x->evaluate('number(cbc:TaxAmount)', $s), 2);
            $rate = (float) $x->evaluate('number(cac:TaxCategory/cbc:Percent)', $s);
            $subTax += $tax;
            $key = $x->evaluate('string(cac:TaxCategory/cbc:ID)', $s).'|'.$x->evaluate('string(cac:TaxCategory/cbc:Percent)', $s);
            $subTaxable[$key] = $taxable;
            // BR-CO-17 is reported by ZATCA as a WARNING (not a rejection): the app
            // sums per-line rounded VAT, ZATCA rounds per category. A few halalas of
            // drift is tolerated here; anything larger would be a real bug.
            if (abs($tax - round($taxable * $rate / 100, 2)) > 0.05) {
                $bad[] = "BR-CO-17 category {$key}: tax {$tax} != round({$taxable} x {$rate}%)";
            }
        }
        $subTax = round($subTax, 2);

        if (abs($lineSum - $lineExt) > 0.001) {
            $bad[] = "BR-CO-10 sum of lines {$lineSum} != LineExtensionAmount {$lineExt}";
        }
        if (abs($allowSum - $allow) > 0.001) {
            $bad[] = "allowance elements {$allowSum} != AllowanceTotalAmount {$allow}";
        }
        if (abs($taxExcl - round($lineExt - $allow, 2)) > 0.001) {
            $bad[] = "BR-CO-13 TaxExclusive {$taxExcl} != {$lineExt} - {$allow}";
        }
        if (abs($vat - $subTax) > 0.001) {
            $bad[] = "BR-CO-14 TaxTotal {$vat} != sum of subtotals {$subTax}";
        }
        if (abs($vat - $bare) > 0.001) {
            $bad[] = "two TaxTotal elements disagree {$vat} / {$bare}";
        }
        if (abs($taxIncl - round($taxExcl + $vat, 2)) > 0.001) {
            $bad[] = "BR-CO-15 TaxInclusive {$taxIncl} != {$taxExcl} + {$vat}";
        }
        if (abs($payable - round($taxIncl - $prepaid, 2)) > 0.001) {
            $bad[] = "BR-CO-16 Payable {$payable} != {$taxIncl} - {$prepaid}";
        }

        // BR-S-08 and the Z/E/O equivalents: category taxable = its lines - its allowances.
        $allowByCat = [];
        foreach ($x->query('/*/cac:AllowanceCharge[cbc:ChargeIndicator="false"]') as $a) {
            $key = $x->evaluate('string(cac:TaxCategory/cbc:ID)', $a).'|'.$x->evaluate('string(cac:TaxCategory/cbc:Percent)', $a);
            $allowByCat[$key] = ($allowByCat[$key] ?? 0) + (float) $x->evaluate('number(cbc:Amount)', $a);
        }
        foreach ($subTaxable as $key => $taxable) {
            $expected = round(($byCat[$key] ?? 0) - ($allowByCat[$key] ?? 0), 2);
            if (abs($taxable - $expected) > 0.001) {
                $bad[] = "BR-S-08 category {$key}: taxable {$taxable} != lines - allowances {$expected}";
            }
        }

        return $bad;
    }

    public function test_random_invoices_satisfy_the_arithmetic_business_rules(): void
    {
        mt_srand(20261219);
        $qtys = [1, 2, 3, 5, 0.5, 2.5, 1.33, 7, 0.25, 12.75, 0.1, 10, 100, 3.33];
        $prices = [0.15, 0.33, 1.07, 2.99, 19.99, 100, 47.35, 0.05, 1234.56, 5.55, 9.99, 0.01, 450, 13.37, 77.77];
        $rates = [15, 15, 15, 0];
        $failures = [];
        $byRule = [];

        for ($run = 0; $run < 400; $run++) {
            $lines = [];
            for ($i = 0, $count = mt_rand(1, 6); $i < $count; $i++) {
                $lines[] = [
                    'quantity' => $qtys[array_rand($qtys)],
                    'unit_price' => $prices[array_rand($prices)],
                    'vat_rate' => $rates[array_rand($rates)],
                ];
            }
            $mode = mt_rand(0, 3);
            [$type, $value] = match ($mode) {
                0 => ['fixed', 0.0],
                1 => ['fixed', round(mt_rand(1, 500) / 100, 2)],
                2 => ['percentage', [5, 10, 12.5, 3.3][array_rand([0, 1, 2, 3])]],
                default => ['fixed', 0.0],
            };

            $invoice = $this->build($lines, $type, $value);
            $broken = $this->violations((new ZatcaXmlGenerator())->generate($invoice, '0100000', null, 'u-'.$run, $run + 1));
            foreach ($broken as $message) {
                $rule = preg_match('/^(BR-[A-Z]+-\d+|line net|allowance|two TaxTotal)/', $message, $m) ? $m[1] : 'other';
                $byRule[$rule] = ($byRule[$rule] ?? 0) + 1;
            }
            if ($broken) {
                $failures[] = 'run '.$run.' '.json_encode($lines).' '.$type.'='.$value.' => '.implode('; ', array_slice($broken, 0, 3));
            }
        }

        ksort($byRule);
        $this->assertSame([], array_slice($failures, 0, 8), count($failures).' of 400 random invoices break a rule. By rule: '.json_encode($byRule).'. First ones:');
    }

    public function test_random_credit_and_debit_notes_satisfy_the_arithmetic_business_rules(): void
    {
        mt_srand(20261220);
        $qtys = [1, 2, 3, 0.5, 2.5, 1.33, 7, 0.25, 12.75, 3.33];
        $prices = [0.15, 0.33, 1.07, 2.99, 19.99, 47.35, 1234.56, 5.55, 9.99, 13.37];
        $failures = [];

        for ($run = 0; $run < 120; $run++) {
            $invoice = $this->build([['quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 15]], 'fixed', 0.0);
            $isCredit = $run % 2 === 0;
            $base = [
                'company_id' => $this->company->id, 'invoice_id' => $invoice->id, 'client_id' => $invoice->client_id,
                'issue_date' => now(), 'status' => 'issued', 'currency' => 'SAR',
                'discount_type' => 'fixed', 'discount_value' => 0,
            ];
            $note = $isCredit
                ? CreditNote::create($base + ['credit_note_number' => 'CN-'.$run])
                : DebitNote::create($base + ['debit_note_number' => 'DN-'.$run]);

            for ($i = 0, $count = mt_rand(1, 5); $i < $count; $i++) {
                $data = [
                    ($isCredit ? 'credit_note_id' : 'debit_note_id') => $note->id, 'description' => 'L'.$i,
                    'quantity' => $qtys[array_rand($qtys)], 'unit_price' => $prices[array_rand($prices)], 'vat_rate' => [15, 15, 0][array_rand([0, 1, 2])],
                ];
                $line = $isCredit ? new CreditNoteItem($data) : new DebitNoteItem($data);
                $line->recalculate();
                $line->save();
            }
            $note->refresh();
            $note->recalculateTotals();
            $note->load('items.taxRate', 'company', 'client', 'invoice');

            $xml = $isCredit
                ? (new ZatcaXmlGenerator())->generateForCreditNote($note, '0100000', null, 'n-'.$run, $run + 1)
                : (new ZatcaXmlGenerator())->generateForDebitNote($note, '0100000', null, 'n-'.$run, $run + 1);
            $broken = $this->violations($xml);
            if ($broken) {
                $failures[] = ($isCredit ? 'credit' : 'debit').' run '.$run.' => '.implode('; ', array_slice($broken, 0, 3));
            }
        }

        $this->assertSame([], array_slice($failures, 0, 6), count($failures).' of 120 notes break a rule. First ones:');
    }
}
