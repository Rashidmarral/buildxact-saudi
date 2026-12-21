<?php

namespace App\Services\Pos;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PosRegister;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosShift;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Zatca\ZatcaSyncService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Turns a checkout cart into a completed, paid, stock-deducted,
 * GL-posted POS sale — the "ring up a sale" half of the module (see
 * PosShiftService for the till-session half).
 */
class PosSaleService
{
    public function __construct(private readonly ZatcaSyncService $zatca) {}

    /**
     * @param  array<int, array{item_id: int, quantity: float, unit_price?: float, discount_amount?: float}>  $cartLines
     * @param  array<int, array{method: string, amount: float, reference?: string}>  $payments
     */
    public function checkout(PosShift $shift, array $cartLines, array $payments, ?int $clientId, LedgerPostingService $ledger): PosSale
    {
        if (empty($cartLines)) {
            throw new RuntimeException(__('The cart is empty.'));
        }

        $register = $shift->register;
        $company = $shift->company;

        $sale = DB::transaction(function () use ($shift, $register, $company, $cartLines, $payments, $clientId, $ledger) {
            $sale = PosSale::create([
                'shift_id' => $shift->id,
                'register_id' => $register->id,
                'warehouse_id' => $register->warehouse_id,
                'client_id' => $clientId,
                'sale_number' => $company->nextPosSaleNumber(),
                'status' => 'completed',
                'created_by' => Auth::id(),
            ]);

            $subtotal = 0.0;
            $vatTotal = 0.0;
            $discountTotal = 0.0;

            foreach ($cartLines as $line) {
                $item = Item::findOrFail($line['item_id']);
                $quantity = (float) $line['quantity'];
                $unitPrice = (float) ($line['unit_price'] ?? $item->unit_price);
                $discount = (float) ($line['discount_amount'] ?? 0);
                $lineNet = round(($quantity * $unitPrice) - $discount, 2);
                $vatRate = (float) $item->vat_rate;
                $vatAmount = round($lineNet * ($vatRate / 100), 2);

                PosSaleItem::create([
                    'pos_sale_id' => $sale->id,
                    'item_id' => $item->id,
                    'description' => $item->name,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount_amount' => $discount,
                    'vat_rate' => $vatRate,
                    'vat_amount' => $vatAmount,
                    'line_total' => $lineNet,
                ]);

                if ($item->track_inventory && $register->warehouse_id) {
                    app(\App\Services\StockAvailability::class)->guardSale($company, $item, $register->warehouse_id, $quantity);
                    $this->adjustStock($item->id, $register->warehouse_id, -$quantity);
                }

                $subtotal += $lineNet;
                $vatTotal += $vatAmount;
                $discountTotal += $discount;
            }

            $subtotal = round($subtotal, 2);
            $vatTotal = round($vatTotal, 2);
            $total = round($subtotal + $vatTotal, 2);

            $paidTotal = round(array_sum(array_map(fn ($p) => (float) $p['amount'], $payments)), 2);

            if (abs($paidTotal - $total) > 0.01) {
                throw new RuntimeException(__('Payments (:paid) do not add up to the sale total (:total).', ['paid' => number_format($paidTotal, 2), 'total' => number_format($total, 2)]));
            }

            foreach ($payments as $payment) {
                if (($payment['method'] ?? null) === GiftCardService::MODE_CODE) {
                    app(GiftCardService::class)->redeem($company, $payment['reference'] ?? null, (float) $payment['amount'], $sale);
                }
            }

            foreach ($payments as $payment) {
                $sale->payments()->create([
                    'method' => $payment['method'],
                    'amount' => $payment['amount'],
                    'reference' => $payment['reference'] ?? null,
                ]);
            }

            $sale->update([
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'vat_total' => $vatTotal,
                'total' => $total,
            ]);

            $ledger->postPosSale($sale->fresh('payments'));

            $invoice = $this->mirrorAsInvoice($sale->fresh(['items', 'payments']), $company);
            $sale->update(['invoice_id' => $invoice->id]);

            return $sale->fresh(['items', 'payments', 'invoice']);
        });

        // Outside the DB transaction: ZATCA's clearance/reporting call is a
        // real outbound HTTP request, and a sale that's already committed
        // (stock deducted, GL posted, cash collected) must never be rolled
        // back just because ZATCA is slow or briefly unreachable — the
        // receipt falls back to a Phase 1 QR (PosController) if this
        // doesn't produce a Phase 2 one.
        $this->syncToZatcaIfEligible($sale->invoice, $company);

        return $sale->fresh(['items', 'payments', 'invoice']);
    }

    /**
     * Every completed POS sale is, by ZATCA's own definition, a simplified
     * (B2C) tax invoice — so it mirrors into a real Invoice record and
     * goes through the exact same, already ZATCA-tested submission
     * pipeline every other invoice does, rather than a parallel one.
     * Already paid in full at the point of sale (checkout() already
     * enforces payments = total), so its own InvoicePayment rows are
     * dated today — making it fully "prepaid" from ZATCA's perspective,
     * nothing left payable.
     */
    private function mirrorAsInvoice(PosSale $sale, Company $company): Invoice
    {
        $invoice = Invoice::create([
            'company_id' => $company->id,
            'client_id' => $sale->client_id ?: $company->walkInClient()->id,
            'created_by' => $sale->created_by,
            'invoice_number' => $company->nextInvoiceNumber(),
            'type' => 'simplified',
            'status' => 'paid',
            'issue_date' => now()->toDateString(),
            'currency' => $company->currency,
            // Audit finding POS-01: InvoiceItem has no per-line discount
            // column — a PosSaleItem's own discount_amount needs to be
            // represented as a header-level discount on the mirrored
            // invoice, exactly like any other invoice with a discount, or
            // it's silently dropped and this invoice's total ends up
            // higher than what the sale actually charged. Carrying the
            // sale's total discount forward this way also makes
            // Invoice::recalculateTotals() apply the EXACT SAME discount
            // -> taxable-base -> VAT treatment below (via
            // ComputesDiscount::discountedVatTotal()) that a normal
            // invoice gets, as long as each mirrored line's own vat_amount
            // is computed gross (quantity*unit_price*rate, ignoring that
            // line's own discount_amount) rather than copied net from the
            // PosSaleItem — see the loop below.
            'discount_type' => 'fixed',
            'discount_value' => $sale->discount_total > 0 ? $sale->discount_total : 0,
        ]);

        foreach ($sale->items as $sort => $line) {
            $mirroredItem = new \App\Models\InvoiceItem([
                'item_id' => $line->item_id,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'vat_rate' => $line->vat_rate,
                'sort_order' => $sort,
            ]);
            // Deliberately NOT $line->vat_amount/$line->line_total — those
            // are already net of this line's own discount_amount, but
            // every other InvoiceItem in the system (and recalculateTotals()
            // below) expects vat_amount to be the line's GROSS tax, with
            // discounting handled once, at the header level.
            $mirroredItem->recalculate();
            $invoice->items()->save($mirroredItem);
        }

        foreach ($sale->payments as $payment) {
            $invoice->invoicePayments()->create([
                'amount' => $payment->amount,
                'paid_at' => now()->toDateString(),
                'method' => $payment->method,
                'reference' => $payment->reference,
            ]);
        }

        $invoice->recalculateTotals();
        $invoice->capturePartySnapshot();

        return $invoice;
    }

    private function syncToZatcaIfEligible(Invoice $invoice, Company $company): void
    {
        if (! $company->isOperational() || ! $company->isZatcaOnboarded() || ! $company->zatca_sync_b2c) {
            return;
        }

        $this->zatca->submit($invoice);
    }

    public function void(PosSale $sale, string $reason, LedgerPostingService $ledger): void
    {
        if ($sale->status !== 'completed') {
            throw new RuntimeException(__('This sale has already been voided.'));
        }

        // Items already handed back were restocked and refunded on their own
        // credit note; voiding the whole sale on top would restock and reverse
        // them a second time.
        if ($sale->returns()->exists()) {
            throw new RuntimeException(__('Items from this sale have already been returned, so it can no longer be voided.'));
        }

        // Voiding only reverses this app's own GL/stock — it has no way to
        // retract a document ZATCA has already cleared/reported. If the
        // mirrored invoice reached that point, the government's copy must
        // be corrected the same way any other cleared invoice is: a real
        // credit note, not a silent local void.
        if ($sale->invoice?->isZatcaLocked()) {
            throw new RuntimeException(__('This sale was already cleared/reported to ZATCA and cannot simply be voided — issue a credit note against invoice :number instead.', ['number' => $sale->invoice->invoice_number]));
        }

        // The same applies one step earlier: a POS receipt is a simplified tax
        // invoice already in the customer's hands, and in Phase 2 it is
        // reported to ZATCA shortly after. Voiding it locally before that
        // report would reverse the books while ZATCA still receives the sale.
        $company = $sale->company;
        if ($sale->invoice && $company->isZatcaOnboarded() && $company->zatca_sync_b2c && $sale->invoice->type === 'simplified') {
            throw new RuntimeException(__('This sale is a simplified tax invoice that is reported to ZATCA and cannot be voided. Use "Return items" to refund it with a credit note instead.'));
        }

        DB::transaction(function () use ($sale, $reason, $ledger) {
            $sale->loadMissing('items');

            if ($sale->warehouse_id) {
                foreach ($sale->items as $line) {
                    if ($line->item_id && $line->item?->track_inventory) {
                        $this->adjustStock($line->item_id, $sale->warehouse_id, (float) $line->quantity);
                    }
                }
            }

            $ledger->reverse($sale->company, 'pos_sale', $sale->id, __('POS sale :number voided', ['number' => $sale->sale_number]));
            app(\App\Services\Inventory\FifoCosting::class)->restoreUnits('pos_sale', $sale->id);
            app(GiftCardService::class)->restoreForSale($sale);

            $sale->update(['status' => 'void', 'voided_at' => now(), 'void_reason' => $reason]);
        });
    }

    private function adjustStock(int $itemId, int $warehouseId, float $delta): void
    {
        $stock = ItemStock::firstOrCreate(
            ['item_id' => $itemId, 'warehouse_id' => $warehouseId],
            ['quantity' => 0]
        );

        $stock->increment('quantity', $delta);
    }
}
