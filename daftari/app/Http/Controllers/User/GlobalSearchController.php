<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Client;
use App\Models\CompanyLetter;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\MachineryAsset;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Services\Features\FeatureAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class GlobalSearchController extends Controller
{
    /**
     * Limit per category so the dropdown stays short — this is a quick
     * jump-to tool, not a full search-results page. Only categories the
     * user actually has permission to view are searched, so results never
     * reveal records their role couldn't otherwise reach.
     */
    private const LIMIT = 5;

    public function search(Request $request, FeatureAccessService $featureAccess)
    {
        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) < 2) {
            return response()->json(['groups' => []]);
        }

        $like = '%'.$term.'%';
        $user = Auth::user();
        $groups = [];

        if ($user->hasPermission('clients')) {
            $clients = Client::where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere('client_code', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('vat_number', 'like', $like))
                ->orderBy('name')->limit(self::LIMIT)->get();

            if ($clients->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Clients'),
                    'items' => $clients->map(fn ($c) => [
                        'title' => $c->name,
                        'subtitle' => $c->client_code,
                        'url' => route('app.clients.edit', $c),
                    ]),
                ];
            }
        }

        if ($user->hasPermission('purchases')) {
            $suppliers = Supplier::where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere('supplier_code', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('vat_number', 'like', $like))
                ->orderBy('name')->limit(self::LIMIT)->get();

            if ($suppliers->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Suppliers'),
                    'items' => $suppliers->map(fn ($s) => [
                        'title' => $s->name,
                        'subtitle' => $s->supplier_code,
                        'url' => route('app.suppliers.edit', $s),
                    ]),
                ];
            }

            $bills = Bill::with('supplier')->where('bill_number', 'like', $like)
                ->orderByDesc('bill_date')->limit(self::LIMIT)->get();

            if ($bills->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Bills'),
                    'items' => $bills->map(fn ($b) => [
                        'title' => $b->bill_number,
                        'subtitle' => $b->supplier->name,
                        'url' => route('app.bills.show', $b),
                    ]),
                ];
            }

            $orders = PurchaseOrder::with('supplier')->where('po_number', 'like', $like)
                ->orderByDesc('order_date')->limit(self::LIMIT)->get();

            if ($orders->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Purchase orders'),
                    'items' => $orders->map(fn ($o) => [
                        'title' => $o->po_number,
                        'subtitle' => $o->supplier->name,
                        'url' => route('app.purchase-orders.show', $o),
                    ]),
                ];
            }
        }

        if ($user->hasPermission('items')) {
            $items = Item::where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere('sku', 'like', $like)
                ->orWhere('barcode', 'like', $like))
                ->orderBy('name')->limit(self::LIMIT)->get();

            if ($items->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Items'),
                    'items' => $items->map(fn ($i) => [
                        'title' => $i->name,
                        'subtitle' => $i->sku,
                        'url' => route('app.items.edit', $i),
                    ]),
                ];
            }
        }

        if ($user->hasPermission('invoices')) {
            $invoices = Invoice::with('client')->where(fn ($q) => $q->where('invoice_number', 'like', $like)
                ->orWhereHas('client', fn ($cq) => $cq->where('name', 'like', $like)))
                ->orderByDesc('issue_date')->limit(self::LIMIT)->get();

            if ($invoices->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Invoices'),
                    'items' => $invoices->map(fn ($inv) => [
                        'title' => $inv->invoice_number,
                        'subtitle' => $inv->displayClientName(),
                        'url' => route('app.invoices.show', $inv),
                    ]),
                ];
            }
        }

        if ($user->hasPermission('quotations')) {
            $quotations = Quotation::with('client')->where(fn ($q) => $q->where('quotation_number', 'like', $like)
                ->orWhereHas('client', fn ($cq) => $cq->where('name', 'like', $like)))
                ->orderByDesc('issue_date')->limit(self::LIMIT)->get();

            if ($quotations->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Quotations'),
                    'items' => $quotations->map(fn ($q) => [
                        'title' => $q->quotation_number,
                        'subtitle' => $q->displayClientName(),
                        'url' => route('app.quotations.show', $q),
                    ]),
                ];
            }
        }

        if ($user->hasPermission('accounting')) {
            $entries = \App\Models\JournalEntry::where(fn ($q) => $q->where('entry_number', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhereHas('lines', fn ($lq) => $lq->where('memo', 'like', $like)))
                ->orderByDesc('entry_date')->limit(self::LIMIT)->get();

            if ($entries->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Journal entries'),
                    'items' => $entries->map(fn ($e) => [
                        'title' => $e->entry_number,
                        'subtitle' => $e->description,
                        'url' => route('app.journals.show', $e),
                    ]),
                ];
            }

            $accounts = \App\Models\Account::where(fn ($q) => $q->where('code', 'like', $like)
                ->orWhere('name', 'like', $like)
                ->orWhere('name_ar', 'like', $like))
                ->orderBy('code')->limit(self::LIMIT)->get();

            if ($accounts->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Accounts'),
                    'items' => $accounts->map(fn ($a) => [
                        'title' => $a->code.' — '.$a->name,
                        'subtitle' => $a->type,
                        'url' => route('app.accounts.index', ['search' => $a->code, 'show_inactive' => 1]),
                    ]),
                ];
            }
        }

        if ($user->hasPermission('machinery_equipment') && $featureAccess->enabled($user->company, 'machinery_equipment')) {
            $machines = MachineryAsset::where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere('asset_code', 'like', $like))
                ->orderBy('name')->limit(self::LIMIT)->get();

            if ($machines->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Machinery & Equipment'),
                    'items' => $machines->map(fn ($m) => [
                        'title' => $m->name,
                        'subtitle' => $m->asset_code,
                        'url' => route('app.machinery.assets.show', $m),
                    ]),
                ];
            }
        }

        // Letters & Agreements is a general-purpose document generator
        // (nothing machinery-specific about it), un-gated from the
        // Machinery & Equipment module — see routes/web.php.
        if ($user->hasPermission('letters')) {
            $letters = CompanyLetter::where(fn ($q) => $q->where('title', 'like', $like)
                ->orWhere('title_ar', 'like', $like)
                ->orWhere('reference_number', 'like', $like))
                ->orderByDesc('letter_date')->limit(self::LIMIT)->get();

            if ($letters->isNotEmpty()) {
                $groups[] = [
                    'label' => __('Letters & Agreements'),
                    'items' => $letters->map(fn ($l) => [
                        'title' => $l->title,
                        'subtitle' => $l->reference_number,
                        'url' => route('app.machinery.letters.show', $l),
                    ]),
                ];
            }
        }

        return response()->json(['groups' => $groups]);
    }
}
