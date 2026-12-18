<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EmailsClientDocuments;
use App\Services\MpdfRenderer;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\SalesOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SalesOrderController extends Controller
{
    use EmailsClientDocuments;

    public function index(Request $request)
    {
        $orders = SalesOrder::with('client', 'items')->latest('order_date')->latest('id')
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w->where('order_number', 'like', '%'.$request->query('q').'%')->orWhere('customer_po', 'like', '%'.$request->query('q').'%')
                ->orWhereHas('client', fn ($c) => $c->where('name', 'like', '%'.$request->query('q').'%'))))
            ->paginate(25)->withQueryString();

        return view('user.sales-orders.index', ['orders' => $orders]);
    }

    public function create()
    {
        return view('user.sales-orders.form', ['order' => new SalesOrder(['order_date' => now(), 'currency' => Auth::user()->company->currency]), 'clients' => Client::orderBy('name')->get(), 'items' => Item::where('is_active', true)->orderBy('name')->get()]);
    }

    /** Opens the new-order form prefilled from this order; nothing is saved until you press save. */
    public function duplicate(SalesOrder $salesOrder)
    {
        $salesOrder->load('items');

        return redirect()->route('app.sales-orders.create')->withInput([
            'client_id' => $salesOrder->client_id, 'notes' => $salesOrder->notes,
            'items' => $salesOrder->items->map(fn ($i) => [
                'item_id' => $i->item_id, 'description' => $i->description, 'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price, 'vat_rate' => (float) $i->vat_rate,
                'discount_type' => $i->discount_type, 'discount_value' => $i->discount_value,
            ])->values()->all(),
        ])->with('status', __('Copied from sales order :number — review it and save.', ['number' => $salesOrder->order_number]));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $company = Auth::user()->company;

        $order = DB::transaction(function () use ($data, $company) {
            $order = SalesOrder::create([
                'client_id' => $data['client_id'], 'created_by' => Auth::id(), 'order_number' => SalesOrder::nextNumber($company->id),
                'order_date' => $data['order_date'], 'expected_date' => $data['expected_date'] ?? null, 'currency' => $company->currency,
                'customer_po' => $data['customer_po'] ?? null, 'notes' => $data['notes'] ?? null, 'status' => 'draft',
            ]);
            $this->syncItems($order, $data['items']);

            return $order;
        });

        AuditLog::record('sales_order.create', $order, __('Created sales order :n', ['n' => $order->order_number]));

        return redirect()->route('app.sales-orders.show', $order)->with('status', __('Sales order saved as a draft.'));
    }

    public function show(SalesOrder $salesOrder)
    {
        $salesOrder->load('client', 'items.item', 'invoices');

        return view('user.sales-orders.show', ['order' => $salesOrder]);
    }

    public function edit(SalesOrder $salesOrder)
    {
        abort_unless($salesOrder->status === 'draft', 404);
        $salesOrder->load('items');

        return view('user.sales-orders.form', ['order' => $salesOrder, 'clients' => Client::orderBy('name')->get(), 'items' => Item::where('is_active', true)->orderBy('name')->get()]);
    }

    public function update(Request $request, SalesOrder $salesOrder)
    {
        abort_unless($salesOrder->status === 'draft', 404);
        $data = $this->validated($request);

        DB::transaction(function () use ($salesOrder, $data) {
            $salesOrder->update(['client_id' => $data['client_id'], 'order_date' => $data['order_date'], 'expected_date' => $data['expected_date'] ?? null, 'customer_po' => $data['customer_po'] ?? null, 'notes' => $data['notes'] ?? null]);
            $salesOrder->items()->delete();
            $this->syncItems($salesOrder, $data['items']);
        });

        return redirect()->route('app.sales-orders.show', $salesOrder)->with('status', __('Sales order updated.'));
    }

    public function downloadPdf(SalesOrder $salesOrder, MpdfRenderer $renderer)
    {
        $pdf = $renderer->render('documents.print.pdf', $salesOrder->pdfData());

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$salesOrder->order_number.'.pdf"']);
    }

    public function email(SalesOrder $salesOrder, MpdfRenderer $renderer)
    {
        if (in_array($salesOrder->status, ['draft', 'cancelled'], true)) {
            return back()->withErrors(['email' => __('Only a confirmed sales order can be emailed to the client.')]);
        }

        $salesOrder->load('items', 'client');

        return $this->emailToClient($salesOrder, __('Sales Order'), $salesOrder->order_number, $renderer->render('documents.print.pdf', $salesOrder->pdfData()), [
            __('Order date') => $salesOrder->order_date->format('Y-m-d'),
            __('Total') => \App\Support\Money::format($salesOrder->total),
        ], 'sales_order.email');
    }

    public function confirm(SalesOrder $salesOrder)
    {
        abort_unless($salesOrder->status === 'draft', 404);
        $salesOrder->update(['status' => 'confirmed']);
        AuditLog::record('sales_order.confirm', $salesOrder, __('Confirmed sales order :n', ['n' => $salesOrder->order_number]));

        return back()->with('status', __('Sales order confirmed.'));
    }

    public function cancel(SalesOrder $salesOrder)
    {
        if ($salesOrder->status === 'cancelled') {
            return back();
        }
        if ($salesOrder->invoices()->whereNotIn('status', ['cancelled'])->exists()) {
            return back()->withErrors(['order' => __('This order already has invoices raised from it. Cancel those first.')]);
        }

        if (\App\Models\DeliveryNote::where('sales_order_id', $salesOrder->id)->where('status', '!=', 'cancelled')->exists()) {
            return back()->withErrors(['order' => __('This order already has delivery notes issued against it. Cancel those first.')]);
        }

        $salesOrder->update(['status' => 'cancelled']);
        AuditLog::record('sales_order.cancel', $salesOrder, __('Cancelled sales order :n', ['n' => $salesOrder->order_number]));

        return back()->with('status', __('Sales order cancelled.'));
    }

    public function destroy(SalesOrder $salesOrder)
    {
        abort_unless($salesOrder->status === 'draft', 404);
        $salesOrder->delete();

        return redirect()->route('app.sales-orders.index')->with('status', __('Draft sales order deleted.'));
    }

    /** Raise a draft invoice for the quantities entered (default: everything still un-invoiced). */
    public function invoice(Request $request, SalesOrder $salesOrder)
    {
        abort_unless($salesOrder->status === 'confirmed', 404);
        $data = $request->validate(['qty' => ['required', 'array'], 'qty.*' => ['nullable', 'numeric', 'min:0']]);

        $salesOrder->load('items');
        $lines = [];
        foreach ($salesOrder->items as $line) {
            $qty = round((float) ($data['qty'][$line->id] ?? 0), 3);
            if ($qty <= 0) {
                continue;
            }
            if ($qty > $line->remainingQuantity() + 0.0005) {
                return back()->withErrors(['qty' => __('":item": only :left left to invoice.', ['item' => $line->description, 'left' => rtrim(rtrim(number_format($line->remainingQuantity(), 3), '0'), '.')])]);
            }
            $lines[] = [$line, $qty];
        }

        if (! $lines) {
            return back()->withErrors(['qty' => __('Enter a quantity to invoice on at least one line.')]);
        }

        $company = Auth::user()->company;
        $invoice = DB::transaction(function () use ($salesOrder, $lines, $company) {
            $invoice = Invoice::create([
                'client_id' => $salesOrder->client_id, 'sales_order_id' => $salesOrder->id, 'quotation_id' => $salesOrder->quotation_id,
                'branch_id' => $company->default_branch_id, 'created_by' => Auth::id(), 'invoice_number' => $company->nextInvoiceNumber(),
                'type' => 'standard', 'status' => 'draft', 'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays((int) ($salesOrder->client->payment_terms_days ?? 30))->toDateString(),
                'currency' => $salesOrder->currency, 'customer_po' => $salesOrder->customer_po, 'notes' => __('Sales order :n', ['n' => $salesOrder->order_number]),
            ]);

            foreach ($lines as $sort => [$line, $qty]) {
                $sub = $qty * (float) $line->unit_price;
                $vat = round($sub * ((float) $line->vat_rate / 100), 2);
                $invoice->items()->create([
                    'item_id' => $line->item_id, 'unit_id' => $line->unit_id, 'sales_order_item_id' => $line->id, 'description' => $line->description,
                    'quantity' => $qty, 'unit_price' => $line->unit_price, 'vat_rate' => $line->vat_rate, 'vat_amount' => $vat,
                    'line_total' => round($sub + $vat, 2), 'sort_order' => $sort,
                    'list_price' => $line->list_price, 'discount_type' => $line->discount_type, 'discount_value' => $line->discount_value,
                ]);
            }

            $invoice->recalculateTotals();

            return $invoice;
        });

        return redirect()->route('app.invoices.show', $invoice)->with('status', __('Draft invoice created from sales order :n.', ['n' => $salesOrder->order_number]));
    }

    public function fromQuotation(Quotation $quotation)
    {
        $company = Auth::user()->company;

        $order = DB::transaction(function () use ($quotation, $company) {
            $order = SalesOrder::create([
                'client_id' => $quotation->client_id, 'quotation_id' => $quotation->id, 'created_by' => Auth::id(),
                'order_number' => SalesOrder::nextNumber($company->id), 'order_date' => now()->toDateString(), 'currency' => $quotation->currency ?: $company->currency,
                'notes' => $quotation->notes, 'status' => 'draft',
            ]);
            foreach ($quotation->items->filter(fn ($i) => $i->counts())->values() as $sort => $q) {
                $order->items()->create([
                    'item_id' => $q->item_id, 'unit_id' => $q->unit_id, 'description' => $q->description, 'quantity' => $q->quantity, 'unit_price' => $q->unit_price,
                    'vat_rate' => $q->vat_rate, 'vat_amount' => $q->vat_amount, 'line_total' => $q->line_total, 'sort_order' => $sort,
                    'list_price' => $q->list_price, 'discount_type' => $q->discount_type, 'discount_value' => $q->discount_value,
                ]);
            }
            $order->recalculate();

            return $order;
        });

        return redirect()->route('app.sales-orders.show', $order)->with('status', __('Sales order created from the quotation. Review it, then confirm.'));
    }

    private function syncItems(SalesOrder $order, array $rows): void
    {
        foreach (array_values($rows) as $sort => $row) {
            $qty = (float) $row['quantity'];
            $sub = $qty * (float) $row['unit_price'];
            $vat = round($sub * ((float) $row['vat_rate'] / 100), 2);
            $order->items()->create([
                'item_id' => $row['item_id'] ?? null, 'description' => $row['description'], 'quantity' => $qty, 'unit_price' => $row['unit_price'],
                'vat_rate' => $row['vat_rate'], 'vat_amount' => $vat, 'line_total' => round($sub + $vat, 2), 'sort_order' => $sort,
            ]);
        }
        $order->recalculate();
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'client_id' => ['required', Rule::exists('clients', 'id')->where('company_id', $companyId)],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'customer_po' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
    }
}
