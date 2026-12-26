<?php

namespace App\Services\Pos;

use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\ItemStock;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Hands items back against a completed POS sale: a credit note on the sale's
 * mirrored invoice (so VAT and ZATCA see the correction), stock returned to
 * the sale's warehouse, and the refund paid from the register's open shift.
 */
class PosReturnService
{
    /**
     * @param  array<int|string, float|string>  $quantities  pos_sale_item_id => quantity to return
     */
    public function process(PosSale $sale, array $quantities, string $refundMethod, ?string $reason, LedgerPostingService $ledger): PosReturn
    {
        if ($sale->status !== 'completed') {
            throw new RuntimeException(__('Only a completed sale can have items returned.'));
        }

        $invoice = $sale->invoice;
        if (! $invoice) {
            throw new RuntimeException(__('This sale has no linked invoice to credit.'));
        }

        $shift = $sale->register?->openShift();
        if (! $shift) {
            throw new RuntimeException(__('Open a shift on register :name first — the refund is paid from its till.', ['name' => $sale->register?->name ?? '—']));
        }

        $quantities = array_filter(array_map('floatval', $quantities), fn ($q) => $q > 0);
        if (empty($quantities)) {
            throw new RuntimeException(__('Enter a quantity to return for at least one line.'));
        }

        return DB::transaction(function () use ($sale, $invoice, $shift, $quantities, $refundMethod, $reason, $ledger) {
            $sale->loadMissing('items.item');
            $company = $sale->company;

            // Mirrored invoice lines were created in the same order as the sale's lines.
            $invoiceLines = $invoice->items()->orderBy('sort_order')->orderBy('id')->get()->values();
            $saleLines = $sale->items->sortBy('id')->values();

            $creditNote = CreditNote::create([
                'company_id' => $company->id,
                'invoice_id' => $invoice->id,
                'client_id' => $invoice->client_id,
                'branch_id' => $invoice->branch_id,
                'created_by' => Auth::id(),
                'credit_note_number' => $company->nextCreditNoteNumber(),
                'issue_date' => now()->toDateString(),
                'reason' => $reason,
                'reason_type' => 'returned_goods',
                'status' => 'issued',
                'currency' => $invoice->currency,
                'exchange_rate' => $invoice->exchange_rate,
            ]);

            $returned = collect();

            foreach ($quantities as $saleItemId => $qty) {
                /** @var PosSaleItem|null $line */
                $line = $saleLines->firstWhere('id', (int) $saleItemId);
                if (! $line) {
                    throw new RuntimeException(__('A returned line does not belong to this sale.'));
                }

                $remaining = (float) $line->quantity - $sale->returnedQuantity($line->id);
                if ($qty - $remaining > 0.0005) {
                    throw new RuntimeException(__('Cannot return :qty of ":name" — only :left left to return.', ['qty' => $qty, 'name' => $line->description, 'left' => max(0, round($remaining, 3))]));
                }

                $index = $saleLines->search(fn ($l) => $l->id === $line->id);
                $invoiceLine = $invoiceLines->get($index);

                // Credit the line at what the customer actually paid (after the line's own discount).
                $netPerUnit = (float) $line->quantity > 0 ? ((float) $line->line_total / (float) $line->quantity) : 0.0;

                $cnItem = new CreditNoteItem([
                    'credit_note_id' => $creditNote->id,
                    'invoice_item_id' => $invoiceLine?->id,
                    'unit_id' => $line->unit_id,
                    'description' => $line->description,
                    'quantity' => $qty,
                    'unit_price' => round($netPerUnit, 4),
                    'vat_rate' => $line->vat_rate,
                    'tax_rate_id' => $invoiceLine?->tax_rate_id,
                ]);
                $cnItem->recalculate();
                $cnItem->save();

                $line->return_quantity = $qty;
                $line->return_net = (float) $cnItem->line_total;
                $line->return_vat = (float) $cnItem->vat_amount;
                $returned->push($line);
            }

            $creditNote->recalculateTotals();

            $creditedSoFar = (float) CreditNote::withoutGlobalScopes()->where('invoice_id', $invoice->id)->where('status', 'issued')->sum('total');
            if ($creditedSoFar - (float) $invoice->total > 0.05) {
                throw new RuntimeException(__('This return exceeds what is left on the sale.'));
            }

            $return = PosReturn::create([
                'company_id' => $company->id,
                'pos_sale_id' => $sale->id,
                'shift_id' => $shift->id,
                'credit_note_id' => $creditNote->id,
                'refund_method' => $refundMethod,
                'total' => $creditNote->total,
                'reason' => $reason,
                'created_by' => Auth::id(),
            ]);

            foreach ($returned as $line) {
                $return->items()->create([
                    'company_id' => $company->id,
                    'pos_sale_item_id' => $line->id,
                    'item_id' => $line->item_id,
                    'quantity' => $line->return_quantity,
                    'line_net' => $line->return_net,
                    'line_vat' => $line->return_vat,
                ]);

                if ($sale->warehouse_id && $line->item_id && $line->item?->track_inventory) {
                    ItemStock::firstOrCreate(
                        ['item_id' => $line->item_id, 'warehouse_id' => $sale->warehouse_id],
                        ['quantity' => 0]
                    )->increment('quantity', (float) $line->return_quantity);

                    // On FIFO, returned units re-enter as a fresh layer at the
                    // cost the sale took them out at, like an invoice credit note.
                    if (\App\Services\Inventory\FifoCosting::enabled($company)) {
                        $fifo = app(\App\Services\Inventory\FifoCosting::class);
                        $baseQty = $line->item->baseQuantityFor((float) $line->return_quantity, $line->unit_id);
                        \App\Models\InventoryCostLayer::withoutGlobalScopes()->create([
                            'company_id' => $company->id, 'item_id' => $line->item_id, 'credit_note_id' => $creditNote->id,
                            'received_at' => now()->toDateString(),
                            'unit_cost' => round($fifo->unitCostOf('pos_sale', $sale->id, $line->item_id) ?? (float) ($line->item->purchase_price ?? 0), 4),
                            'quantity_received' => $baseQty, 'quantity_remaining' => $baseQty,
                        ]);
                    }
                }
            }

            $ledger->postPosReturnCreditNote($creditNote->fresh(), $sale, $refundMethod, $returned);

            return $return->fresh(['items', 'creditNote']);
        });
    }
}
