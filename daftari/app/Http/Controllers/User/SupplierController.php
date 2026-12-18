<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ImportsCsv;
use App\Models\AuditLog;
use App\Models\Supplier;
use App\Rules\SaudiCrNumber;
use App\Rules\SaudiPhoneNumber;
use App\Rules\SaudiVatNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SupplierController extends Controller
{
    use ExportsCsv, ImportsCsv, ResolvesPerPage;
    use \App\Http\Controllers\User\Concerns\BulkEditsParties;

    public function bulkEdit(Request $request)
    {
        return $this->bulkEditParties($request, Supplier::class, 'app.suppliers.bulk-edit', 'app.suppliers.index', 'suppliers.bulk_edit', __('Edit selected suppliers'), 'name');
    }

    public function bulkExport(Request $request)
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'];
        $suppliers = Supplier::whereIn('id', $ids)->orderBy('name')->get();

        return $this->csvResponse(
            'suppliers-selected.csv',
            [__('Code'), __('Name'), __('VAT number'), __('Email'), __('Phone')],
            $suppliers->map(fn ($supplier) => [$supplier->supplier_code, $supplier->name, $supplier->vat_number, $supplier->email, $supplier->phone])
        );
    }

    public function index(Request $request)
    {
        $query = Supplier::orderBy('name');

        \App\Support\ListSearch::apply($query, $request->query('search'), ['name','name_ar','supplier_code','email','phone','mobile','vat_number','cr_number']);
        \App\Models\Tag::filter($query, $request->query('tag'), 'supplier');

        if ($request->query('export') === 'csv') {
            return $this->csvResponse(
                'suppliers.csv',
                [__('Code'), __('Name'), __('VAT number'), __('Email'), __('Phone')],
                $query->get()->map(fn ($supplier) => [
                    $supplier->supplier_code,
                    $supplier->name,
                    $supplier->vat_number,
                    $supplier->email,
                    $supplier->phone,
                ])
            );
        }

        $suppliers = $query->with('ratings')->paginate($this->resolvePerPage($request))->withQueryString();

        $outstanding = \App\Support\PartyOverview::supplierOutstanding($suppliers->getCollection());

        return view('user.suppliers.index', compact('suppliers', 'outstanding'));
    }

    public function create()
    {
        return view('user.suppliers.form', [
            'supplier' => new Supplier,
            'customFieldDefinitions' => Supplier::customFieldDefinitions(),
            'customFieldValues' => [],
        ]);
    }

    /**
     * See ClientController::outstandingInvoices()'s own doc block — the
     * exact same bug, on the payables side: a bill that balanceDue()
     * had already brought to zero used to disappear from every future
     * Payment Voucher's picker, blocking more than one voucher from
     * ever settling (or correcting) the same bill.
     */
    public function outstandingBills(Supplier $supplier)
    {
        $bills = $supplier->bills()
            ->where('status', 'posted')
            ->with('items')
            ->get()
            ->map(fn ($bill) => [
                'id' => $bill->id,
                'bill_number' => $bill->bill_number,
                'date' => $bill->bill_date->format('Y-m-d'),
                'total' => number_format((float) $bill->total, 2),
                'balance' => number_format($bill->balanceDue(), 2),
                'balance_raw' => $bill->balanceDue(),
                'project_id' => $bill->project_id,
                'items' => $bill->items->map(fn ($line) => [
                    'description' => $line->description,
                    'quantity' => rtrim(rtrim(number_format((float) $line->quantity, 2), '0'), '.'),
                ])->values(),
            ])
            ->sortByDesc(fn ($row) => $row['balance_raw'] > 0 ? 1 : 0)
            ->values();

        return response()->json($bills);
    }

    public function bills(Supplier $supplier)
    {
        $bills = $supplier->bills()
            ->where('status', '!=', 'void')
            ->orderByDesc('bill_date')
            ->get()
            ->map(fn ($bill) => [
                'id' => $bill->id,
                'bill_number' => $bill->bill_number,
                'bill_date' => $bill->bill_date->format('Y-m-d'),
                'total' => number_format($bill->total, 2),
            ])
            ->values();

        return response()->json($bills);
    }

    public function store(Request $request)
    {
        if (Auth::user()->company->hasReachedPlanLimit('suppliers')) {
            return back()->withErrors(['plan_limit' => __('You have reached your plan\'s supplier limit. Upgrade your plan to add more suppliers.')])->withInput();
        }

        $data = $this->validated($request);

        if ($dupes = \App\Support\DuplicateParty::blockingMatches($request, Supplier::class, $data)) {
            return back()->withInput()->with('duplicate_matches', $dupes);
        }

        $customFields = $data['custom_fields'] ?? [];
        $contacts = $data['contacts'] ?? [];
        unset($data['custom_fields'], $data['contacts']);

        $supplier = DB::transaction(function () use ($data, $customFields, $contacts) {
            $supplier = Supplier::create($data);
            $this->syncContacts($supplier, $contacts);
            $supplier->syncCustomFieldValues($customFields);
            $this->syncOpeningBalance($supplier);

            return $supplier;
        });

        AuditLog::record('supplier.create', $supplier, __('Created supplier :name', ['name' => $supplier->name]));

        return redirect()->route('app.suppliers.index')->with('status', __('Supplier saved.'));
    }

    /** One page answering "how much do we owe this supplier and what is overdue?". */
    public function show(Supplier $supplier)
    {
        return view('user.suppliers.show', [
            'supplier' => $supplier->load('ratings'),
            'overview' => \App\Support\PartyOverview::forSupplier($supplier),
        ]);
    }

    public function edit(Supplier $supplier)
    {
        $supplier->load('customFieldValues');

        return view('user.suppliers.form', [
            'supplier' => $supplier,
            'customFieldDefinitions' => Supplier::customFieldDefinitions(),
            'customFieldValues' => $supplier->customFieldValuesMap(),
        ]);
    }

    public function update(Request $request, Supplier $supplier)
    {
        $data = $this->validated($request, $supplier);

        if ($dupes = \App\Support\DuplicateParty::blockingMatches($request, Supplier::class, $data, $supplier)) {
            return back()->withInput()->with('duplicate_matches', $dupes);
        }

        $customFields = $data['custom_fields'] ?? [];
        $contacts = $data['contacts'] ?? [];
        unset($data['custom_fields'], $data['contacts']);

        DB::transaction(function () use ($supplier, $data, $customFields, $contacts) {
            $supplier->update($data);
            $supplier->contacts()->delete();
            $this->syncContacts($supplier, $contacts);
            $supplier->syncCustomFieldValues($customFields);
            $this->syncOpeningBalance($supplier->refresh());
        });

        AuditLog::record('supplier.update', $supplier, __('Updated supplier :name', ['name' => $supplier->name]));

        return redirect()->route('app.suppliers.index')->with('status', __('Supplier updated.'));
    }

    public function destroy(Supplier $supplier)
    {
        if ($supplier->bills()->exists() || $supplier->purchaseOrders()->exists()) {
            return back()->withErrors(['supplier' => __('This supplier has bills or purchase orders and cannot be deleted.')]);
        }

        AuditLog::record('supplier.delete', $supplier, __('Deleted supplier :name', ['name' => $supplier->name]));

        $supplier->delete();

        return redirect()->route('app.suppliers.index')->with('status', __('Supplier deleted.'));
    }

    /**
     * Audit finding LOW-29: mirrors Client::logContact() — a one-click
     * way to timestamp "I just talked to this supplier" without opening
     * the edit form.
     */
    public function logContact(Supplier $supplier)
    {
        $supplier->update(['last_contacted_at' => now()]);

        return back()->with('status', __('Contact logged for :name.', ['name' => $supplier->name]));
    }

    public function showImport()
    {
        return view('user.suppliers.import');
    }

    public function importTemplate()
    {
        $csv = "name,type,email,phone,vat_number,cr_number,city,notes\n"
            .'"Gulf Building Materials Est.",company,sales@example.com,0512345678,300012345600003,1010123456,Jeddah,"Preferred supplier"'."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="suppliers-template.csv"',
        ]);
    }

    private function importColumns(): array
    {
        return [
            ['key' => 'name', 'label' => __('Name'), 'required' => true],
            ['key' => 'type', 'label' => __('Type (individual/company)'), 'required' => false],
            ['key' => 'email', 'label' => __('Email'), 'required' => false],
            ['key' => 'phone', 'label' => __('Phone'), 'required' => false],
            ['key' => 'vat_number', 'label' => __('VAT number'), 'required' => false],
            ['key' => 'cr_number', 'label' => __('CR number'), 'required' => false],
            ['key' => 'city', 'label' => __('City'), 'required' => false],
            ['key' => 'notes', 'label' => __('Notes'), 'required' => false],
        ];
    }

    public function import(Request $request)
    {
        $rows = $this->resolveImportRows($request, $this->importColumns(), route('app.suppliers.import.store'), route('app.suppliers.import'), __('Import suppliers'));

        if (! is_array($rows)) {
            return $rows;
        }

        $company = Auth::user()->company;
        $companyId = $company->id;

        $plan = $company->activeSubscription()?->plan;
        $maxRows = $plan && $plan->max_suppliers !== null
            ? max(0, $plan->max_suppliers - $company->suppliers()->count())
            : null;

        $result = $this->runRowImport(
            $rows,
            function (array $row) {
                return Validator::make([
                    'type' => strtolower($row['type'] ?? '') === 'individual' ? 'individual' : 'company',
                    'name' => $row['name'] ?: null,
                    'email' => $row['email'] ?: null,
                    'phone' => $row['phone'] ?: null,
                    'vat_number' => $row['vat_number'] ?: null,
                    'cr_number' => $row['cr_number'] ?: null,
                    'city' => $row['city'] ?: null,
                    'notes' => $row['notes'] ?: null,
                ], [
                    'name' => ['required', 'string', 'max:255'],
                    'type' => ['required', 'in:individual,company'],
                    'email' => ['nullable', 'email', 'max:255'],
                    'phone' => ['nullable', 'string', new SaudiPhoneNumber],
                    'vat_number' => ['nullable', 'string', new SaudiVatNumber],
                    'cr_number' => ['nullable', 'string', new SaudiCrNumber],
                    'city' => ['nullable', 'string', 'max:100'],
                    'notes' => ['nullable', 'string', 'max:2000'],
                ])->validate();
            },
            function (array $data) use ($companyId) {
                Supplier::create($data + ['company_id' => $companyId]);
            },
            $maxRows
        );

        AuditLog::record('supplier.import', null, __(':count supplier(s) imported via CSV', ['count' => $result['imported']]));

        return redirect()->route('app.suppliers.import')->with('import_result', $result);
    }

    private function syncContacts(Supplier $supplier, array $contacts): void
    {
        foreach ($contacts as $contact) {
            if (empty($contact['name'])) {
                continue;
            }
            $supplier->contacts()->create(['name' => $contact['name'], 'phone' => $contact['phone'] ?? null, 'email' => $contact['email'] ?? null]);
        }
    }

    private function validated(Request $request, ?Supplier $supplier = null): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'supplier_code' => ['nullable', 'string', 'max:20'],
            'type' => ['required', 'in:individual,company'],
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'vat_number' => ['nullable', 'string', new SaudiVatNumber],
            'cr_number' => ['nullable', 'string', new SaudiCrNumber],
            'initial_balance' => ['nullable', 'numeric'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'initial_balance_date' => ['nullable', 'date'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', new SaudiPhoneNumber],
            'mobile' => ['nullable', 'string', new SaudiPhoneNumber],
            'address_line_1' => ['nullable', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'district' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'additional_number' => ['nullable', 'string', 'max:20'],
            'short_address' => ['nullable', 'string', 'max:10'],
            'state' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lead_source' => ['nullable', 'string', 'max:100'],
            'next_follow_up_date' => ['nullable', 'date'],
            'contacts' => ['nullable', 'array'],
            'contacts.*.name' => ['nullable', 'string', 'max:255'],
            'contacts.*.phone' => ['nullable', 'string', 'max:30'],
            'contacts.*.email' => ['nullable', 'email', 'max:255'],
            'custom_fields' => ['nullable', 'array'],
            'custom_fields.*' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->validateRequiredCustomFields(Supplier::customFieldDefinitions(), $data['custom_fields'] ?? []);

        // "Non-resident" is what the checkbox asks for; is_resident is its
        // inverse and defaults to true (most suppliers are Saudi-resident)
        // since an unchecked checkbox never appears in the request.
        $data['is_resident'] = ! $request->boolean('is_non_resident');

        // A left-blank field reaches here as an explicit null, which the
        // suppliers table's own decimal(...)->default(0) column rejects
        // outright — a DEFAULT only applies when the column is omitted
        // from the insert, not when it's present with a NULL value.
        $data['initial_balance'] = $data['initial_balance'] ?? 0;

        return $data;
    }

    private function validateRequiredCustomFields($definitions, array $submitted): void
    {
        $errors = [];
        foreach ($definitions as $definition) {
            if (! $definition->is_required) {
                continue;
            }
            $value = $submitted[$definition->id] ?? null;
            if ($value === null || $value === '') {
                $errors["custom_fields.{$definition->id}"] = __(':field is required.', ['field' => $definition->label]);
            }
        }

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    /**
     * Posts/refreshes the party's opening balance in the ledger, turning a
     * locked-period or missing-equity failure into a form error.
     */
    private function syncOpeningBalance(Supplier $party): void
    {
        try {
            app(\App\Services\Accounting\LedgerPostingService::class)->syncPartyOpeningBalance($party);
        } catch (\App\Exceptions\PeriodLockedException|\InvalidArgumentException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['initial_balance' => $e->getMessage()]);
        }
    }
}
