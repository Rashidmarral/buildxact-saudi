<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\TaxRate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InvoiceApiController extends Controller
{
    public function index(Request $request)
    {
        $invoices = Invoice::with('client')
            ->orderByDesc('issue_date')
            ->paginate(min((int) $request->integer('per_page', 20), 100));

        return response()->json($invoices->through(fn (Invoice $invoice) => $this->transform($invoice)));
    }

    public function show(Invoice $invoice)
    {
        $invoice->load(['client', 'items']);

        return response()->json($this->transform($invoice, withLines: true));
    }

    /**
     * Creates a DRAFT invoice only. Issuing it (numbering is already allocated, but
     * ledger posting, stock and the ZATCA submission) stays a deliberate step in
     * the app, so an integration can never put an invoice on the books by itself.
     */
    public function store(Request $request)
    {
        $company = Auth::user()->company;

        $data = $request->validate([
            'client_id' => ['required', Rule::exists('clients', 'id')->where('company_id', $company->id)],
            'issue_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:issue_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $company->id)],
            'items.*.description' => ['required', 'string', 'max:500'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'items.*.vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $invoice = DB::transaction(function () use ($data, $company) {
            $invoice = Invoice::create([
                'client_id' => $data['client_id'], 'branch_id' => $company->default_branch_id, 'created_by' => Auth::id(),
                'invoice_number' => $company->nextInvoiceNumber(), 'type' => 'standard', 'status' => 'draft',
                'issue_date' => $data['issue_date'], 'due_date' => $data['due_date'] ?? null, 'currency' => $company->currency,
                'discount_type' => 'fixed', 'discount_value' => 0, 'notes' => $data['notes'] ?? null,
            ]);

            foreach (array_values($data['items']) as $sort => $row) {
                $item = ! empty($row['item_id']) ? Item::find($row['item_id']) : null;
                $line = new InvoiceItem([
                    'invoice_id' => $invoice->id, 'item_id' => $item?->id, 'description' => $row['description'], 'name_ar' => $item?->name_ar,
                    'quantity' => $row['quantity'], 'unit_price' => $row['unit_price'], 'unit_cost' => $item?->purchase_price,
                    'vat_rate' => $row['vat_rate'] ?? $item?->vat_rate ?? TaxRate::defaultRate($company->id), 'sort_order' => $sort,
                ]);
                $line->recalculate();
                $line->save();
            }

            $invoice->refresh()->recalculateTotals();
            $invoice->capturePartySnapshot();

            return $invoice;
        });

        AuditLog::record('invoice.create', $invoice, __('Created invoice :number', ['number' => $invoice->invoice_number]));

        return response()->json($this->transform($invoice->load(['client', 'items']), withLines: true), 201);
    }

    private function transform(Invoice $invoice, bool $withLines = false): array
    {
        $data = [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'status' => $invoice->status,
            'issue_date' => $invoice->issue_date,
            'due_date' => $invoice->due_date,
            'currency' => $invoice->currency,
            'subtotal' => $invoice->subtotal,
            'vat_total' => $invoice->vat_total,
            'total' => $invoice->total,
            'amount_paid' => $invoice->amount_paid,
            'balance_due' => $invoice->balanceDue(),
            'customer_po' => $invoice->company?->customer_po_enabled ? $invoice->customer_po : null,
            'client' => $invoice->client ? [
                'id' => $invoice->client->id,
                'name' => $invoice->client->name,
                'client_code' => $invoice->client->client_code,
            ] : null,
        ];

        if ($withLines) {
            $data['items'] = $invoice->items->map(fn ($line) => [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                // Only present on discounted lines: the price before the
                // line discount and the discount taken off each unit.
                'list_price' => $line->hasLineDiscount() ? $line->list_price : null,
                'discount_per_unit' => $line->hasLineDiscount() ? $line->discountPerUnit() : null,
                'vat_amount' => $line->vat_amount,
            ]);
        }

        return $data;
    }
}
