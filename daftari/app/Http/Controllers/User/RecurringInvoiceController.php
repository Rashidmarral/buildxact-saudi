<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Item;
use App\Models\Project;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\Salesperson;
use App\Models\TaxRate;
use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RecurringInvoiceController extends Controller
{
    use ResolvesPerPage;

    public function index(Request $request)
    {
        $recurringInvoices = RecurringInvoice::with('client')
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        return view('user.recurring-invoices.index', compact('recurringInvoices'));
    }

    /**
     * "Add Duplicate/Copy for Invoices, Quotations, Manual Journal
     * Entries" (and later Recurring Journal Entries, Recurring
     * Expenses) never covered Recurring Invoices — "same recurring
     * invoice, different client" is the most obvious use case of all.
     * Mirrors the same ?duplicate_of= handling: prefills onto a
     * brand-new, still-unsaved form, never auto-saved.
     */
    public function create(Request $request)
    {
        $recurringInvoice = new RecurringInvoice(['start_date' => now()->toDateString(), 'due_days' => 30]);
        $existingItems = collect();

        if ($request->filled('duplicate_of')) {
            $source = RecurringInvoice::where('company_id', Auth::user()->company_id)
                ->where('id', $request->integer('duplicate_of'))
                ->with('items')
                ->first();

            if ($source) {
                $recurringInvoice->title = $source->title;
                $recurringInvoice->client_id = $source->client_id;
                $recurringInvoice->salesperson_id = $source->salesperson_id;
                $recurringInvoice->project_id = $source->project_id;
                $recurringInvoice->bank_account_id = $source->bank_account_id;
                $recurringInvoice->type = $source->type;
                $recurringInvoice->frequency = $source->frequency;
                $recurringInvoice->due_days = $source->due_days;
                $recurringInvoice->discount_type = $source->discount_type;
                $recurringInvoice->discount_value = $source->discount_value;
                $recurringInvoice->retention_rate = $source->retention_rate;
                $recurringInvoice->notes = $source->notes;
                $existingItems = $source->items;
            }
        }

        return view('user.recurring-invoices.form', [
            'recurringInvoice' => $recurringInvoice,
            'existingItems' => $existingItems,
            'clients' => Client::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'salespersons' => Salesperson::where('is_active', true)->orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->where('is_personal', false)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $recurringInvoice = DB::transaction(function () use ($data) {
            $company = Auth::user()->company;

            $recurringInvoice = RecurringInvoice::create([
                'client_id' => $data['client_id'],
                'branch_id' => $company->default_branch_id,
                'salesperson_id' => $data['salesperson_id'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'created_by' => Auth::id(),
                'title' => $data['title'],
                'type' => $data['type'],
                'frequency' => $data['frequency'],
                'due_days' => $data['due_days'],
                'start_date' => $data['start_date'],
                'next_run_date' => $data['start_date'],
                'end_date' => $data['end_date'] ?? null,
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'retention_rate' => $data['retention_rate'] ?? 0,
                'notes' => $data['notes'] ?? null,
                'customer_po' => $data['customer_po'] ?? null,
                'auto_issue' => (bool) ($data['auto_issue'] ?? false),
                'auto_email' => (bool) ($data['auto_issue'] ?? false) && (bool) ($data['auto_email'] ?? false),
                ...$this->upliftAttributes($data),
            ]);

            $this->syncItems($recurringInvoice, $data['items']);

            return $recurringInvoice;
        });

        AuditLog::record('recurring_invoice.create', $recurringInvoice, __('Created recurring invoice ":title"', ['title' => $recurringInvoice->title]));

        return redirect()->route('app.recurring-invoices.index')->with('status', __('Recurring invoice created.'));
    }

    public function edit(RecurringInvoice $recurringInvoice)
    {
        return view('user.recurring-invoices.form', [
            'recurringInvoice' => $recurringInvoice,
            'existingItems' => $recurringInvoice->items()->orderBy('sort_order')->get(),
            'clients' => Client::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->with('baseUnit', 'itemUnits.unit')->orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'salespersons' => Salesperson::where('is_active', true)->orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->where('is_personal', false)->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, RecurringInvoice $recurringInvoice)
    {
        $data = $this->validated($request);

        DB::transaction(function () use ($recurringInvoice, $data) {
            $recurringInvoice->update([
                'client_id' => $data['client_id'],
                'salesperson_id' => $data['salesperson_id'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'title' => $data['title'],
                'type' => $data['type'],
                'frequency' => $data['frequency'],
                'due_days' => $data['due_days'],
                'end_date' => $data['end_date'] ?? null,
                'discount_type' => $data['discount_type'] ?? 'fixed',
                'discount_value' => $data['discount_value'] ?? 0,
                'retention_rate' => $data['retention_rate'] ?? 0,
                'notes' => $data['notes'] ?? null,
                'customer_po' => array_key_exists('customer_po', $data) ? $data['customer_po'] : $recurringInvoice->customer_po,
                'auto_issue' => (bool) ($data['auto_issue'] ?? false),
                'auto_email' => (bool) ($data['auto_issue'] ?? false) && (bool) ($data['auto_email'] ?? false),
                ...$this->upliftAttributes($data),
                // Switching the increase on for an existing schedule starts its clock today.
                ...((float) ($data['uplift_percent'] ?? 0) > 0 && (float) $recurringInvoice->uplift_percent <= 0 && ! $recurringInvoice->last_uplift_at
                    ? ['last_uplift_at' => now()->toDateString()] : []),
            ]);

            $recurringInvoice->items()->delete();
            $this->syncItems($recurringInvoice, $data['items']);
        });

        AuditLog::record('recurring_invoice.update', $recurringInvoice, __('Updated recurring invoice ":title"', ['title' => $recurringInvoice->title]));

        return redirect()->route('app.recurring-invoices.index')->with('status', __('Recurring invoice updated.'));
    }

    public function pause(RecurringInvoice $recurringInvoice)
    {
        $recurringInvoice->update(['status' => 'paused']);

        AuditLog::record('recurring_invoice.pause', $recurringInvoice, __('Paused recurring invoice ":title"', ['title' => $recurringInvoice->title]));

        return back()->with('status', __('Recurring invoice paused.'));
    }

    public function resume(RecurringInvoice $recurringInvoice)
    {
        // Same guard as RecurringJournalEntryController::resume() — see its
        // comment for why: resuming past end_date used to blindly bump
        // next_run_date to today regardless, generating a real draft
        // invoice dated after the user explicitly told the schedule to stop.
        if ($recurringInvoice->end_date && $recurringInvoice->end_date->isPast()) {
            return back()->withErrors(['recurring_invoice' => __('This recurrence\'s end date (:date) has already passed — edit it to a later date before resuming.', ['date' => $recurringInvoice->end_date->format('Y-m-d')])]);
        }

        $recurringInvoice->update([
            'status' => 'active',
            'next_run_date' => $recurringInvoice->next_run_date->isPast() ? now()->toDateString() : $recurringInvoice->next_run_date,
        ]);

        AuditLog::record('recurring_invoice.resume', $recurringInvoice, __('Resumed recurring invoice ":title"', ['title' => $recurringInvoice->title]));

        return back()->with('status', __('Recurring invoice resumed.'));
    }

    public function destroy(RecurringInvoice $recurringInvoice)
    {
        $title = $recurringInvoice->title;
        $recurringInvoice->delete();

        AuditLog::record('recurring_invoice.delete', null, __('Deleted recurring invoice ":title"', ['title' => $title]));

        return redirect()->route('app.recurring-invoices.index')->with('status', __('Recurring invoice deleted.'));
    }

    /** @return array{uplift_percent: ?float, uplift_every_months: ?int} */
    private function upliftAttributes(array $data): array
    {
        $percent = (float) ($data['uplift_percent'] ?? 0);

        return $percent > 0
            ? ['uplift_percent' => $percent, 'uplift_every_months' => (int) ($data['uplift_every_months'] ?: 12)]
            : ['uplift_percent' => null, 'uplift_every_months' => null];
    }

    private function syncItems(RecurringInvoice $recurringInvoice, array $items): void
    {
        foreach ($items as $sort => $row) {
            RecurringInvoiceItem::create([
                'recurring_invoice_id' => $recurringInvoice->id,
                'item_id' => $row['item_id'] ?? null,
                'unit_id' => $row['unit_id'] ?? null,
                'description' => $row['description'],
                'quantity' => $row['quantity'],
                'unit_price' => $row['unit_price'],
                'list_price' => $row['list_price'] ?? null,
                'discount_type' => $row['discount_type'] ?? null,
                'discount_value' => $row['discount_value'] ?? null,
                'vat_rate' => $row['vat_rate'] ?? TaxRate::defaultRate($recurringInvoice->company_id),
                'sort_order' => $sort,
            ]);
        }
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'customer_po' => ['nullable', 'string', 'max:100'],
            'auto_issue' => ['nullable', 'boolean'],
            'auto_email' => ['nullable', 'boolean'],
            'uplift_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'uplift_every_months' => ['nullable', 'integer', 'min:1', 'max:60'],
            'client_id' => ['required', Rule::exists('clients', 'id')->where('company_id', $companyId)],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'salesperson_id' => ['nullable', Rule::exists('salespersons', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'type' => ['required', 'in:standard,simplified'],
            'frequency' => ['required', Rule::in(RecurringInvoice::FREQUENCIES)],
            'due_days' => ['required', 'integer', 'min:0', 'max:365'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after:start_date'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'retention_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.unit_id' => ['nullable', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'items.*.discount_type' => ['nullable', 'in:fixed,percent'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
        ]);

        // Same contract as invoices: unit_price becomes the net price
        // charged, list_price/discount_* remember what was typed. With the
        // company setting off any submitted discount is ignored.
        $data['items'] = \App\Support\LineDiscount::normalizeRows($data['items'], (bool) Auth::user()->company->line_discounts_enabled);

        return $data;
    }
}
