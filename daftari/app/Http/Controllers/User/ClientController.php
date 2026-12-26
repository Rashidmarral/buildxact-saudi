<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ImportsCsv;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Webhook;
use App\Rules\SaudiCrNumber;
use App\Rules\SaudiPhoneNumber;
use App\Rules\SaudiVatNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ClientController extends Controller
{
    use ExportsCsv, ImportsCsv, ResolvesPerPage;
    use \App\Http\Controllers\User\Concerns\BulkEditsParties;

    public function index(Request $request)
    {
        $query = Client::orderBy('name');

        \App\Support\ListSearch::apply($query, $request->query('search'), ['name','name_ar','client_code','email','phone','mobile','vat_number','cr_number']);
        \App\Models\Tag::filter($query, $request->query('tag'), 'client');

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('clients.csv', $this->csvHeader(), $query->get()->map(fn ($client) => $this->csvRow($client)));
        }

        $clients = $query->paginate($this->resolvePerPage($request))->withQueryString();

        $outstanding = \App\Support\PartyOverview::clientOutstanding($clients->getCollection());

        return view('user.clients.index', compact('clients', 'outstanding'));
    }

    /**
     * A lightweight sales pipeline on top of the same client record a
     * prospect eventually gets invoiced on — no separate lead entity or
     * conversion step to manage. Only clients someone has explicitly put
     * into the pipeline (pipeline_stage set) show up here; a client added
     * the normal way, with no stage picked, is simply unaffected.
     */
    public function pipeline()
    {
        $clients = Client::whereNotNull('pipeline_stage')
            ->orderByRaw('next_follow_up_date IS NULL, next_follow_up_date')
            ->get()
            ->groupBy('pipeline_stage');

        return view('user.clients.pipeline', [
            'stages' => Client::PIPELINE_STAGES,
            'clientsByStage' => $clients,
        ]);
    }

    public function advanceStage(Request $request, Client $client)
    {
        $data = $request->validate([
            'pipeline_stage' => ['required', Rule::in(Client::PIPELINE_STAGES)],
            'lost_reason' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data['pipeline_stage'] !== 'lost') {
            $data['lost_reason'] = null;
        }

        $client->update($data);

        AuditLog::record('client.pipeline_stage', $client, __('Moved :name to :stage', [
            'name' => $client->name, 'stage' => $data['pipeline_stage'],
        ]));

        return back()->with('status', __('Pipeline stage updated.'));
    }

    /**
     * Audit finding MEDIUM-15: no list page could act on more than one
     * record at a time. Exports exactly the checked rows, independent of
     * the current filter.
     */
    public function bulkExport(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $clients = Client::whereIn('id', $ids)->orderBy('name')->get();

        return $this->csvResponse('clients-selected.csv', $this->csvHeader(), $clients->map(fn ($client) => $this->csvRow($client)));
    }

    /**
     * Unlike the single-row destroy() below (which deletes unconditionally,
     * with no check at all), bulk delete adds the guard that single delete
     * was missing: a client with any invoice or quotation history is kept
     * rather than silently orphaning that history's client reference.
     */
    public function bulkDestroy(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $clients = Client::whereIn('id', $ids)->get();

        $deleted = 0;

        foreach ($clients as $client) {
            if ($client->invoices()->exists() || $client->quotations()->exists()) {
                continue;
            }

            AuditLog::record('client.delete', $client, __('Deleted client :name', ['name' => $client->name]));
            $client->delete();
            $deleted++;
        }

        $skipped = $clients->count() - $deleted;

        return back()->with('status', $skipped > 0
            ? __(':deleted deleted, :skipped skipped — clients with invoices or quotations on file cannot be bulk deleted.', ['deleted' => $deleted, 'skipped' => $skipped])
            : __(':deleted client(s) deleted.', ['deleted' => $deleted]));
    }

    public function bulkEdit(Request $request)
    {
        return $this->bulkEditParties($request, Client::class, 'app.clients.bulk-edit', 'app.clients.index', 'clients.bulk_edit', __('Edit selected clients'), 'name');
    }

    private function validatedBulkIds(Request $request): array
    {
        return $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'];
    }

    private function csvHeader(): array
    {
        return [__('Code'), __('Name'), __('Type'), __('VAT number'), __('Email'), __('Phone')];
    }

    private function csvRow(Client $client): array
    {
        return [
            $client->client_code,
            $client->name,
            $client->type === 'individual' ? __('Individual') : __('Company'),
            $client->vat_number,
            $client->email,
            $client->phone,
        ];
    }

    /**
     * "once the invoice linked to voucher it's not available to another
     * voucher" — this used to exclude any invoice whose status wasn't
     * sent/partially_paid/overdue, so the moment one Receipt Voucher's
     * payment pushed an invoice to 'paid' (including a large advance
     * covering most of it, or simply the invoice being genuinely
     * settled), it vanished from every future voucher's picker —
     * blocking the exact "several separate real-world transfers settle
     * one invoice" workflow the voucher-to-invoice link exists for, and
     * any later correction (e.g. a misallocated voucher needs to be
     * re-pointed at an invoice that already looks paid). Now includes
     * 'paid' invoices too (still excluding draft — not yet sent, so
     * nothing to pay — and cancelled), sorted with a real remaining
     * balance first so the common case (an invoice still owed) isn't
     * buried under a long list of already-settled ones.
     */
    public function outstandingInvoices(Client $client)
    {
        $invoices = $client->invoices()
            ->whereIn('status', ['sent', 'partially_paid', 'overdue', 'paid'])
            ->with('items')
            ->get()
            ->map(fn ($invoice) => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'date' => $invoice->issue_date->format('Y-m-d'),
                'total' => number_format((float) $invoice->total, 2),
                'balance' => number_format($invoice->balanceDue(), 2),
                'balance_raw' => $invoice->balanceDue(),
                'project_id' => $invoice->project_id,
                'items' => $invoice->items->map(fn ($line) => [
                    'description' => $line->description,
                    'quantity' => rtrim(rtrim(number_format((float) $line->quantity, 2), '0'), '.'),
                ])->values(),
            ])
            ->sortByDesc(fn ($row) => $row['balance_raw'] > 0 ? 1 : 0)
            ->values();

        return response()->json($invoices);
    }

    public function create()
    {
        $client = new Client(['client_code' => Client::generateClientCode(Auth::user()->company_id)]);

        return view('user.clients.form', [
            'client' => $client,
            'customFieldDefinitions' => Client::customFieldDefinitions(),
            'customFieldValues' => [],
        ]);
    }

    public function store(Request $request)
    {
        if (Auth::user()->company->hasReachedPlanLimit('customers')) {
            return back()->withErrors(['plan_limit' => __('You have reached your plan\'s customer limit. Upgrade your plan to add more customers.')])->withInput();
        }

        $data = $this->validated($request);

        if ($dupes = \App\Support\DuplicateParty::blockingMatches($request, Client::class, $data)) {
            return back()->withInput()->with('duplicate_matches', $dupes);
        }

        $contacts = $data['contacts'] ?? [];
        $customFields = $data['custom_fields'] ?? [];
        unset($data['contacts'], $data['custom_fields']);

        $client = DB::transaction(function () use ($data, $contacts, $customFields) {
            $client = Client::create($data);
            $this->syncContacts($client, $contacts);
            $client->syncCustomFieldValues($customFields);
            $this->syncOpeningBalance($client);

            return $client;
        });

        AuditLog::record('client.create', $client, __('Created client :name', ['name' => $client->name]));

        Webhook::trigger($client->company_id, 'client.created', [
            'id' => $client->id,
            'client_code' => $client->client_code,
            'name' => $client->name,
            'email' => $client->email,
        ]);

        return redirect()->route('app.clients.index')->with('status', __('Client saved.'));
    }

    /**
     * Minimal create used by the "New client" dialog on the invoice and
     * quotation forms, so a missing client doesn't mean leaving the page.
     * Returns JSON the form can drop straight into its client list.
     */
    public function quickStore(Request $request)
    {
        $company = Auth::user()->company;
        if ($company->hasReachedPlanLimit('customers')) {
            return response()->json(['message' => __('You have reached your plan\'s customer limit. Upgrade your plan to add more customers.')], 422);
        }

        $data = $request->validate([
            'type' => ['required', 'in:individual,company'],
            'name' => ['required', 'string', 'max:255'],
            'vat_number' => ['nullable', 'string', new SaudiVatNumber],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', new SaudiPhoneNumber],
        ]);

        $existing = Client::query()
            ->where(function ($q) use ($data) {
                $q->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])]);
                if (! empty($data['vat_number'])) {
                    $q->orWhere('vat_number', $data['vat_number']);
                }
            })->first();
        if ($existing) {
            return response()->json(['message' => __('A client named ":name" already exists. Pick it from the list instead.', ['name' => $existing->name])], 422);
        }

        $data['is_vat_registered'] = ! empty($data['vat_number']);
        $client = Client::create($data);

        AuditLog::record('client.create', $client, __('Created client :name', ['name' => $client->name]));
        Webhook::trigger($client->company_id, 'client.created', [
            'id' => $client->id, 'client_code' => $client->client_code, 'name' => $client->name, 'email' => $client->email,
        ]);

        return response()->json([
            'id' => $client->id,
            'name' => $client->name,
            'terms_days' => $client->payment_terms_days,
            'vat_registered' => (bool) $client->is_vat_registered,
        ]);
    }

    /** One page answering "what does this customer owe us and how do they pay?". */
    public function show(Client $client)
    {
        $client->load('contacts');

        return view('user.clients.show', [
            'client' => $client,
            'overview' => \App\Support\PartyOverview::forClient($client),
            'canSeeStatements' => Auth::user()->hasPermission('reports'),
        ]);
    }

    public function edit(Client $client)
    {
        $client->load(['contacts', 'customFieldValues', 'collectionNotes.creator']);

        return view('user.clients.form', [
            'client' => $client,
            'customFieldDefinitions' => Client::customFieldDefinitions(),
            'customFieldValues' => $client->customFieldValuesMap(),
        ]);
    }

    public function update(Request $request, Client $client)
    {
        $data = $this->validated($request, $client);

        if ($dupes = \App\Support\DuplicateParty::blockingMatches($request, Client::class, $data, $client)) {
            return back()->withInput()->with('duplicate_matches', $dupes);
        }

        $contacts = $data['contacts'] ?? [];
        $customFields = $data['custom_fields'] ?? [];
        unset($data['contacts'], $data['custom_fields']);

        DB::transaction(function () use ($client, $data, $contacts, $customFields) {
            $client->update($data);
            $client->contacts()->delete();
            $this->syncContacts($client, $contacts);
            $client->syncCustomFieldValues($customFields);
            $this->syncOpeningBalance($client->refresh());
        });

        AuditLog::record('client.update', $client, __('Updated client :name', ['name' => $client->name]));

        return redirect()->route('app.clients.index')->with('status', __('Client updated.'));
    }

    public function destroy(Client $client)
    {
        AuditLog::record('client.delete', $client, __('Deleted client :name', ['name' => $client->name]));

        $client->delete();

        return redirect()->route('app.clients.index')->with('status', __('Client deleted.'));
    }

    /**
     * Audit finding LOW-29: a client had no lightweight CRM trail — no
     * lead source, no next-follow-up reminder, and no record of the last
     * time anyone actually reached out. This one-click action timestamps
     * "I just talked to them" without opening the edit form.
     */
    public function logContact(Client $client)
    {
        $client->update(['last_contacted_at' => now()]);

        return back()->with('status', __('Contact logged for :name.', ['name' => $client->name]));
    }

    /** Emails the client one summary of every invoice that is past due. */
    public function emailOverdueSummary(Client $client)
    {
        if (! $client->email) {
            return back()->withErrors(['email' => __(':name has no email address on file.', ['name' => $client->name])]);
        }

        $invoices = $client->invoices()
            ->whereIn('status', ['sent', 'partially_paid'])
            ->whereNull('disputed_at')
            ->whereNotNull('due_date')
            ->where('due_date', '<', now()->toDateString())
            ->orderBy('due_date')->get()
            ->filter(fn ($invoice) => $invoice->isOverdue() && $invoice->balanceDue() > 0.004)
            ->values();

        if ($invoices->isEmpty()) {
            return back()->with('status', __(':name has no overdue invoices.', ['name' => $client->name]));
        }

        $total = round((float) $invoices->sum(fn ($invoice) => $invoice->balanceDue()), 2);

        \Illuminate\Support\Facades\Mail::to($client->email)->send(new \App\Mail\OverdueSummaryMail(Auth::user()->company, $client, $invoices, $total));
        $client->update(['last_contacted_at' => now()]);
        AuditLog::record('client.overdue_summary', $client, __('Emailed an overdue summary to :name (:count invoices)', ['name' => $client->name, 'count' => $invoices->count()]));

        return back()->with('status', __('Overdue summary sent to :email.', ['email' => $client->email]));
    }

    public function showImport()
    {
        return view('user.clients.import');
    }

    public function importTemplate()
    {
        $csv = "name,type,email,phone,vat_number,cr_number,city,notes\n"
            .'"Al Rashid Trading Co.",company,billing@example.com,0512345678,300012345600003,1010123456,Riyadh,"Preferred customer"'."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="clients-template.csv"',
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
        $rows = $this->resolveImportRows($request, $this->importColumns(), route('app.clients.import.store'), route('app.clients.import'), __('Import clients'));

        if (! is_array($rows)) {
            return $rows;
        }

        $company = Auth::user()->company;
        $companyId = $company->id;

        $plan = $company->activeSubscription()?->plan;
        $maxRows = $plan && $plan->max_customers !== null
            ? max(0, $plan->max_customers - $company->clients()->count())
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
                Client::create($data + ['company_id' => $companyId]);
            },
            $maxRows
        );

        AuditLog::record('client.import', null, __(':count client(s) imported via CSV', ['count' => $result['imported']]));

        return redirect()->route('app.clients.import')->with('import_result', $result);
    }

    private function syncContacts(Client $client, array $contacts): void
    {
        foreach ($contacts as $contact) {
            if (empty($contact['name'])) {
                continue;
            }
            $client->contacts()->create([
                'name' => $contact['name'],
                'phone' => $contact['phone'] ?? null,
                'email' => $contact['email'] ?? null,
            ]);
        }
    }

    private function validated(Request $request, ?Client $client = null): array
    {
        $data = $request->validate([
            'client_code' => [
                'required', 'string', 'max:20',
                Rule::unique('clients', 'client_code')
                    ->where('company_id', Auth::user()->company_id)
                    ->ignore($client?->id),
            ],
            'type' => ['required', 'in:individual,company'],
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'is_vat_registered' => ['nullable', 'boolean'],
            'document_language' => ['nullable', 'in:'.implode(',', Client::DOCUMENT_LANGUAGES)],
            'invoice_template_id' => ['nullable', Rule::exists('invoice_templates', 'id')->where('company_id', Auth::user()->company_id)->whereIn('document_type', ['invoice', 'all'])],
            'quotation_template_id' => ['nullable', Rule::exists('invoice_templates', 'id')->where('company_id', Auth::user()->company_id)->whereIn('document_type', ['quotation', 'proforma', 'all'])],
            'default_vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'alert_note' => ['nullable', 'string', 'max:255'],
            'default_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'vat_treatment' => ['nullable', 'in:'.implode(',', array_keys(Client::VAT_TREATMENTS))],
            'vat_exemption_reason_code' => ['nullable', 'string', 'max:20'],
            'vat_exemption_reason_text' => ['nullable', 'string', 'max:255'],
            'vat_exemption_certificate' => ['nullable', 'string', 'max:60'],
            'vat_number' => ['nullable', 'string', new SaudiVatNumber],
            'cr_number' => ['nullable', 'string', new SaudiCrNumber],
            'additional_id_type' => ['nullable', 'in:national_id,iqama,passport,gcc_id'],
            'additional_id_number' => ['nullable', 'string', 'max:50'],
            'initial_balance' => ['nullable', 'numeric'],
            'initial_balance_date' => ['nullable', 'date'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'price_list_id' => ['nullable', \Illuminate\Validation\Rule::exists('price_lists', 'id')->where('company_id', Auth::user()->company_id)],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', new SaudiPhoneNumber],
            'mobile' => ['nullable', 'string', new SaudiPhoneNumber],
            'street_name' => ['nullable', 'string', 'max:255'],
            'building_number' => ['nullable', 'string', 'max:20'],
            'district' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'additional_number' => ['nullable', 'string', 'max:20'],
            'short_address' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lead_source' => ['nullable', 'string', 'max:100'],
            'next_follow_up_date' => ['nullable', 'date'],
            'pipeline_stage' => ['nullable', Rule::in(Client::PIPELINE_STAGES)],
            'lost_reason' => ['nullable', 'string', 'max:255'],
            'contacts' => ['nullable', 'array'],
            'contacts.*.name' => ['nullable', 'string', 'max:255'],
            'contacts.*.phone' => ['nullable', 'string', 'max:30'],
            'contacts.*.email' => ['nullable', 'email', 'max:255'],
            'custom_fields' => ['nullable', 'array'],
            'custom_fields.*' => ['nullable', 'string', 'max:2000'],
        ]);

        $data['is_vat_registered'] = $request->boolean('is_vat_registered');

        // A fixed VAT treatment needs the ZATCA reason that goes on every invoice for this client.
        $treatment = $data['vat_treatment'] ?? null;
        if (in_array($treatment, [\App\Models\TaxRate::TYPE_ZERO_RATED, \App\Models\TaxRate::TYPE_EXEMPT], true)) {
            if (empty($data['vat_exemption_reason_code']) || ! \App\Support\Zatca\VatExemptionReason::isValidFor($data['vat_exemption_reason_code'], $treatment)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['vat_exemption_reason_code' => __('Choose the ZATCA reason that matches this VAT treatment.')]);
            }
            $data['vat_exemption_reason_text'] = null;
        } elseif ($treatment === \App\Models\TaxRate::TYPE_NOT_SUBJECT) {
            if (blank($data['vat_exemption_reason_text'] ?? null)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['vat_exemption_reason_text' => __('Enter the reason this client is outside the scope of VAT.')]);
            }
            $data['vat_exemption_reason_code'] = 'VATEX-SA-OOS';
        } else {
            $data['vat_treatment'] = null;
            $data['vat_exemption_reason_code'] = $data['vat_exemption_reason_text'] = $data['vat_exemption_certificate'] = null;
        }
        if ($treatment && $treatment !== 'standard') {
            $data['default_vat_rate'] = 0;
        }

        $this->validateRequiredCustomFields(Client::customFieldDefinitions(), $data['custom_fields'] ?? []);

        // A left-blank field reaches here as an explicit null, which the
        // clients table's own decimal(...)->default(0) column rejects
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
    private function syncOpeningBalance(Client $party): void
    {
        try {
            app(\App\Services\Accounting\LedgerPostingService::class)->syncPartyOpeningBalance($party);
        } catch (\App\Exceptions\PeriodLockedException|\InvalidArgumentException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['initial_balance' => $e->getMessage()]);
        }
    }
}
