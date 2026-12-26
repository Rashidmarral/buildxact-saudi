<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ContraSettlement;
use App\Models\Supplier;
use App\Services\Accounting\ContraSettlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Offset a customer's balance against the same party as a supplier — no cash moves. */
class ContraSettlementController extends Controller
{
    public function index()
    {
        return view('user.contra-settlements.index', [
            'settlements' => ContraSettlement::with('client', 'supplier')->latest('date')->latest('id')->paginate(25),
        ]);
    }

    public function create(Request $request, ContraSettlementService $service)
    {
        $company = Auth::user()->company;
        $client = $request->filled('client_id') ? Client::find($request->integer('client_id')) : null;
        $supplier = $request->filled('supplier_id') ? Supplier::find($request->integer('supplier_id')) : null;

        $receivable = $client ? round($service->openInvoices($company, $client)->sum(fn ($i) => $i->balanceDue()), 2) : null;
        $payable = $supplier ? round($service->openBills($company, $supplier)->sum(fn ($b) => $b->balanceDue()), 2) : null;

        return view('user.contra-settlements.create', [
            'clients' => Client::orderBy('name')->get(),
            'suppliers' => Supplier::orderBy('name')->get(),
            'client' => $client,
            'supplier' => $supplier,
            'receivable' => $receivable,
            'payable' => $payable,
            'max' => $receivable !== null && $payable !== null ? min($receivable, $payable) : null,
        ]);
    }

    public function store(Request $request, ContraSettlementService $service)
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'client_id' => ['required', Rule::exists('clients', 'id')->where('company_id', $companyId)],
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $settlement = $service->settle(
            Auth::user()->company, Client::findOrFail($data['client_id']), Supplier::findOrFail($data['supplier_id']),
            (float) $data['amount'], $data['date'], $data['notes'] ?? null, Auth::id(),
        );

        AuditLog::record('contra_settlement.create', $settlement, __('Offset :amount between customer :client and supplier :supplier', [
            'amount' => number_format((float) $settlement->amount, 2), 'client' => $settlement->client->name, 'supplier' => $settlement->supplier->name,
        ]));

        return redirect()->route('app.contra-settlements.show', $settlement)->with('status', __('Balances offset.'));
    }

    public function show(ContraSettlement $contraSettlement)
    {
        $contraSettlement->load('client', 'supplier', 'allocations.invoicePayment.invoice', 'allocations.billPayment.bill');

        return view('user.contra-settlements.show', ['settlement' => $contraSettlement]);
    }

    public function void(ContraSettlement $contraSettlement, ContraSettlementService $service)
    {
        abort_unless($contraSettlement->status === 'issued', 404);

        $service->void($contraSettlement);

        AuditLog::record('contra_settlement.void', $contraSettlement, __('Voided offset :ref', ['ref' => $contraSettlement->reference()]));

        return back()->with('status', __('Offset voided — both balances are open again.'));
    }
}
