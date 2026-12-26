<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Mail\RfqMail;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Project;
use App\Models\PurchaseRequisition;
use App\Models\Rfq;
use App\Models\RfqQuoteLine;
use App\Models\RfqSupplier;
use App\Models\Supplier;
use App\Models\Unit;
use App\Services\CompanyMailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Request for quotation: ask several suppliers to price the same list, record
 * what they answer, compare, and start a purchase order from the winner. It
 * sits between a purchase requisition and a purchase order and never posts to
 * the ledger.
 */
class RfqController extends Controller
{
    use ResolvesPerPage;

    public function index(Request $request)
    {
        $rfqs = Rfq::with('invitations.supplier', 'awardedSupplier')->withCount('items')
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')->paginate($this->resolvePerPage($request))->withQueryString();

        $counts = ['all' => Rfq::count()];
        foreach (Rfq::STATUSES as $status) {
            $counts[$status] = Rfq::where('status', $status)->count();
        }

        return view('user.rfqs.index', compact('rfqs', 'counts'));
    }

    public function create(Request $request)
    {
        $requisition = null;
        $prefill = collect();

        if ($id = $request->query('from_requisition')) {
            $requisition = PurchaseRequisition::where('status', 'approved')->with('items')->find($id);
            $prefill = $requisition?->items->map(fn ($i) => ['item_id' => $i->item_id, 'unit_id' => $i->unit_id, 'description' => $i->description, 'quantity' => (float) $i->quantity]) ?? collect();
        }

        return view('user.rfqs.form', $this->formData(new Rfq([
            'needed_by_date' => $requisition?->needed_by_date, 'project_id' => $requisition?->project_id,
            'title' => $requisition ? __('Quote for :number', ['number' => $requisition->requisition_number]) : null,
        ]), $prefill, $requisition));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $rfq = DB::transaction(function () use ($data) {
            $rfq = Rfq::create([
                'rfq_number' => $this->nextNumber(),
                'title' => $data['title'],
                'purchase_requisition_id' => $data['purchase_requisition_id'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'needed_by_date' => $data['needed_by_date'] ?? null,
                'response_deadline' => $data['response_deadline'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);
            $this->syncLines($rfq, $data);

            return $rfq;
        });

        AuditLog::record('rfq.create', $rfq, __('Created request for quotation :number', ['number' => $rfq->rfq_number]));

        return redirect()->route('app.rfqs.show', $rfq)->with('status', __('Request for quotation created.'));
    }

    public function edit(Rfq $rfq)
    {
        if ($rfq->status !== 'draft') {
            return redirect()->route('app.rfqs.show', $rfq)->withErrors(['rfq' => __('Only a draft request can be edited.')]);
        }

        $rfq->load('items', 'invitations');

        return view('user.rfqs.form', $this->formData($rfq, $rfq->items->map(fn ($i) => ['item_id' => $i->item_id, 'unit_id' => $i->unit_id, 'description' => $i->description, 'quantity' => (float) $i->quantity])));
    }

    public function update(Request $request, Rfq $rfq)
    {
        if ($rfq->status !== 'draft') {
            return redirect()->route('app.rfqs.show', $rfq)->withErrors(['rfq' => __('Only a draft request can be edited.')]);
        }

        $data = $this->validated($request);

        DB::transaction(function () use ($rfq, $data) {
            $rfq->update([
                'title' => $data['title'], 'project_id' => $data['project_id'] ?? null,
                'needed_by_date' => $data['needed_by_date'] ?? null, 'response_deadline' => $data['response_deadline'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            $rfq->items()->delete();
            $rfq->invitations()->whereNotIn('supplier_id', $data['suppliers'])->delete();
            $this->syncLines($rfq, $data);
        });

        return redirect()->route('app.rfqs.show', $rfq)->with('status', __('Request for quotation updated.'));
    }

    public function show(Rfq $rfq)
    {
        $rfq->load('items.unit', 'invitations.supplier', 'invitations.quoteLines', 'requisition', 'purchaseOrder', 'awardedSupplier', 'project');

        return view('user.rfqs.show', ['rfq' => $rfq, 'comparison' => $rfq->comparison()]);
    }

    /** Emails the request to every invited supplier that has an address on file. */
    public function send(Rfq $rfq, CompanyMailService $mailService)
    {
        $rfq->load('items', 'invitations.supplier');

        if (! in_array($rfq->status, ['draft', 'sent'], true)) {
            return back()->withErrors(['rfq' => __('This request is closed.')]);
        }

        if ($rfq->items->isEmpty() || $rfq->invitations->isEmpty()) {
            return back()->withErrors(['rfq' => __('Add at least one item and one supplier first.')]);
        }

        $mailService->applyFor($rfq->company);
        $sent = 0;
        $noEmail = [];

        foreach ($rfq->invitations as $invite) {
            $email = $invite->supplier?->email;
            if (! $email) {
                $noEmail[] = $invite->supplier?->name;

                continue;
            }

            Mail::to($email)->send(new RfqMail($rfq, $invite->supplier));
            $invite->update(['emailed_at' => now(), 'emailed_to' => $email]);
            $sent++;
        }

        $rfq->update(['status' => 'sent', 'sent_at' => $rfq->sent_at ?? now()]);
        AuditLog::record('rfq.send', $rfq, __('Sent request for quotation :number to :count supplier(s)', ['number' => $rfq->rfq_number, 'count' => $sent]));

        $message = __('Request emailed to :count supplier(s).', ['count' => $sent]);
        if ($noEmail) {
            $message .= ' '.__('No email address on file for: :names. Contact them directly and record their quote.', ['names' => implode(', ', $noEmail)]);
        }

        return back()->with('status', $message);
    }

    /** Records the prices a supplier quoted (typed in from their reply). */
    public function recordQuote(Request $request, Rfq $rfq, RfqSupplier $invite)
    {
        abort_unless($invite->rfq_id === $rfq->id, 404);

        if (! in_array($rfq->status, ['draft', 'sent'], true)) {
            return back()->withErrors(['rfq' => __('This request is closed.')]);
        }

        $data = $request->validate([
            'prices' => ['required', 'array'],
            'prices.*' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'quote_reference' => ['nullable', 'string', 'max:100'],
            'valid_until' => ['nullable', 'date'],
            'delivery_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $lineIds = $rfq->items()->pluck('id')->all();
        $prices = collect($data['prices'])->filter(fn ($p, $lineId) => $p !== null && $p !== '' && in_array((int) $lineId, $lineIds, true));

        if ($prices->isEmpty()) {
            return back()->withErrors(['prices' => __('Enter at least one price.')]);
        }

        DB::transaction(function () use ($invite, $prices, $data) {
            $invite->quoteLines()->delete();
            foreach ($prices as $lineId => $price) {
                RfqQuoteLine::create(['rfq_supplier_id' => $invite->id, 'rfq_item_id' => (int) $lineId, 'unit_price' => $price]);
            }
            $invite->update([
                'status' => 'quoted', 'quoted_at' => now(), 'quote_reference' => $data['quote_reference'] ?? null,
                'valid_until' => $data['valid_until'] ?? null, 'delivery_days' => $data['delivery_days'] ?? null, 'notes' => $data['notes'] ?? null,
            ]);
        });

        return back()->with('status', __('Quote recorded.'));
    }

    public function decline(Rfq $rfq, RfqSupplier $invite)
    {
        abort_unless($invite->rfq_id === $rfq->id, 404);

        if (in_array($rfq->status, ['draft', 'sent'], true)) {
            $invite->quoteLines()->delete();
            $invite->update(['status' => 'declined', 'quoted_at' => null]);
        }

        return back()->with('status', __('Marked as declined.'));
    }

    /** Picks the winning supplier and opens a purchase order prefilled with their prices. */
    public function award(Request $request, Rfq $rfq)
    {
        $data = $request->validate(['invite_id' => ['required', 'integer']]);
        $invite = $rfq->invitations()->with('quoteLines')->find($data['invite_id']);

        if (! in_array($rfq->status, ['draft', 'sent'], true) || ! $invite || $invite->status !== 'quoted' || $invite->quoteLines->isEmpty()) {
            return back()->withErrors(['rfq' => __('Choose a supplier that has quoted.')]);
        }

        return redirect()->route('app.purchase-orders.create', ['from_rfq' => $rfq->id, 'rfq_supplier' => $invite->id]);
    }

    public function cancel(Rfq $rfq)
    {
        if (in_array($rfq->status, ['draft', 'sent'], true)) {
            $rfq->update(['status' => 'cancelled']);
            AuditLog::record('rfq.cancel', $rfq, __('Cancelled request for quotation :number', ['number' => $rfq->rfq_number]));
        }

        return back()->with('status', __('Request cancelled.'));
    }

    public function destroy(Rfq $rfq)
    {
        if ($rfq->status !== 'draft') {
            return back()->withErrors(['rfq' => __('Only a draft request can be deleted. Cancel it instead.')]);
        }

        $number = $rfq->rfq_number;
        $rfq->delete();
        AuditLog::record('rfq.delete', null, __('Deleted request for quotation :number', ['number' => $number]));

        return redirect()->route('app.rfqs.index')->with('status', __('Request deleted.'));
    }

    private function formData(Rfq $rfq, $lines, ?PurchaseRequisition $requisition = null): array
    {
        return [
            'rfq' => $rfq, 'lines' => $lines, 'requisition' => $requisition,
            'items' => Item::where('is_active', true)->orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'suppliers' => Supplier::orderBy('name')->get(),
            'invitedIds' => $rfq->exists ? $rfq->invitations->pluck('supplier_id')->all() : [],
        ];
    }

    private function nextNumber(): string
    {
        $last = Rfq::withoutGlobalScopes()->where('company_id', Auth::user()->company_id)->orderByDesc('id')->value('rfq_number');
        $next = $last ? ((int) preg_replace('/\D/', '', $last)) + 1 : 1;

        return 'RFQ-'.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    private function syncLines(Rfq $rfq, array $data): void
    {
        foreach (array_values($data['items']) as $sort => $row) {
            $rfq->items()->create([
                'item_id' => $row['item_id'] ?? null, 'unit_id' => $row['unit_id'] ?? null,
                'description' => $row['description'], 'quantity' => $row['quantity'], 'sort_order' => $sort,
            ]);
        }

        foreach (array_unique($data['suppliers']) as $supplierId) {
            RfqSupplier::firstOrCreate(['rfq_id' => $rfq->id, 'supplier_id' => $supplierId]);
        }
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'purchase_requisition_id' => ['nullable', Rule::exists('purchase_requisitions', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'needed_by_date' => ['nullable', 'date'],
            'response_deadline' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.unit_id' => ['nullable', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'suppliers' => ['required', 'array', 'min:1'],
            'suppliers.*' => ['integer', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
        ]);
    }
}
