<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** A register of customer and supplier contracts (service, maintenance, lease…) with renewal tracking. */
class ContractController extends Controller
{
    public function index(Request $request)
    {
        $filter = $request->query('filter', 'all');
        $kind = $request->query('kind');
        $search = trim((string) $request->query('q', ''));
        $today = now()->toDateString();

        $query = Contract::with('client', 'supplier')
            ->when(in_array($kind, Contract::KINDS, true), fn ($q) => $q->where('kind', $kind))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', "%{$search}%")->orWhere('reference', 'like', "%{$search}%")->orWhere('counterparty_name', 'like', "%{$search}%")))
            ->when($filter === 'active', fn ($q) => $q->where('status', 'active')->where(fn ($w) => $w->whereNull('end_date')->orWhere('end_date', '>=', $today)))
            ->when($filter === 'expired', fn ($q) => $q->where('status', 'active')->whereNotNull('end_date')->where('end_date', '<', $today))
            ->when($filter === 'ended', fn ($q) => $q->where('status', 'ended'))
            ->orderByRaw('end_date IS NULL')->orderBy('end_date');

        $contracts = $query->paginate(25)->withQueryString();

        if ($filter === 'expiring') {
            $contracts = Contract::with('client', 'supplier')->where('status', 'active')->whereNotNull('end_date')->where('end_date', '>=', $today)
                ->get()->filter(fn (Contract $c) => $c->lifecycle() === 'expiring')->values();
        }

        return view('user.contracts.index', ['contracts' => $contracts, 'filter' => $filter, 'kind' => $kind, 'search' => $search, 'paginated' => $filter !== 'expiring']);
    }

    public function create()
    {
        return view('user.contracts.form', $this->formData(new Contract(['kind' => 'customer', 'start_date' => now(), 'renewal_notice_days' => 60])));
    }

    public function store(Request $request)
    {
        $contract = Contract::create($this->validated($request) + ['created_by' => Auth::id()]);

        AuditLog::record('contract.create', $contract, __('Created contract ":title"', ['title' => $contract->title]));

        return redirect()->route('app.contracts.index')->with('status', __('Contract saved.'));
    }

    public function edit(Contract $contract)
    {
        return view('user.contracts.form', $this->formData($contract));
    }

    public function update(Request $request, Contract $contract)
    {
        $data = $this->validated($request);

        // Moving the end date (a renewal) re-arms the reminder.
        if (($data['end_date'] ?? null) !== $contract->end_date?->toDateString()) {
            $data['reminded_for_end_date'] = null;
        }

        $contract->update($data);

        AuditLog::record('contract.update', $contract, __('Updated contract ":title"', ['title' => $contract->title]));

        return redirect()->route('app.contracts.index')->with('status', __('Contract updated.'));
    }

    public function destroy(Contract $contract)
    {
        $title = $contract->title;
        $contract->delete();

        AuditLog::record('contract.delete', null, __('Deleted contract ":title"', ['title' => $title]));

        return redirect()->route('app.contracts.index')->with('status', __('Contract deleted.'));
    }

    private function formData(Contract $contract): array
    {
        return [
            'contract' => $contract,
            'clients' => Client::orderBy('name')->get(),
            'suppliers' => Supplier::orderBy('name')->get(),
        ];
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'kind' => ['required', Rule::in(Contract::KINDS)],
            'client_id' => ['nullable', Rule::exists('clients', 'id')->where('company_id', $companyId)],
            'supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'counterparty_name' => ['nullable', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'auto_renews' => ['nullable', 'boolean'],
            'renewal_notice_days' => ['required', 'integer', 'min:0', 'max:365'],
            'status' => ['required', Rule::in(['active', 'ended'])],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        // Only the party that matches the kind is kept; "other" carries a free-text name.
        $data['client_id'] = $data['kind'] === 'customer' ? ($data['client_id'] ?? null) : null;
        $data['supplier_id'] = $data['kind'] === 'supplier' ? ($data['supplier_id'] ?? null) : null;
        $data['counterparty_name'] = $data['kind'] === 'other' ? ($data['counterparty_name'] ?? null) : null;
        $data['auto_renews'] = (bool) ($data['auto_renews'] ?? false);

        if ($data['kind'] === 'customer' && ! $data['client_id']) {
            abort(back()->withErrors(['client_id' => __('Choose the client for this contract.')])->withInput());
        }

        if ($data['kind'] === 'supplier' && ! $data['supplier_id']) {
            abort(back()->withErrors(['supplier_id' => __('Choose the supplier for this contract.')])->withInput());
        }

        if ($data['kind'] === 'other' && blank($data['counterparty_name'])) {
            abort(back()->withErrors(['counterparty_name' => __('Enter who the contract is with.')])->withInput());
        }

        return $data;
    }
}
