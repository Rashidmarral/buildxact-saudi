<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class GoodsReceiptController extends Controller
{
    private const OPEN_STATUSES = ['approved', 'partially_billed'];

    public function index(Request $request)
    {
        $receipts = GoodsReceipt::with(['purchaseOrder', 'supplier'])
            ->when($request->filled('q'), fn ($q) => $q->where(function ($w) use ($request) {
                $term = '%'.trim($request->input('q')).'%';
                $w->where('receipt_number', 'like', $term)->orWhere('delivery_note_reference', 'like', $term)
                    ->orWhereHas('purchaseOrder', fn ($p) => $p->where('po_number', 'like', $term))
                    ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $term));
            }))
            ->latest('received_date')->latest('id')->paginate(25)->withQueryString();

        return view('user.goods-receipts.index', ['receipts' => $receipts]);
    }

    public function create(PurchaseOrder $purchaseOrder)
    {
        if ($blocked = $this->blockedReason($purchaseOrder)) {
            return redirect()->route('app.purchase-orders.show', $purchaseOrder)->withErrors(['purchase_order' => $blocked]);
        }

        $purchaseOrder->load('items.unit', 'supplier');

        return view('user.goods-receipts.create', ['order' => $purchaseOrder]);
    }

    public function store(Request $request, PurchaseOrder $purchaseOrder)
    {
        if ($blocked = $this->blockedReason($purchaseOrder)) {
            return back()->withErrors(['purchase_order' => $blocked]);
        }

        $data = $request->validate([
            'received_date' => ['required', 'date'],
            'delivery_note_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
        ]);

        $purchaseOrder->load('items');
        $poItems = $purchaseOrder->items->keyBy('id');

        $rows = [];
        foreach ($data['items'] as $row) {
            if ((float) $row['quantity'] <= 0) {
                continue;
            }
            $poItem = $poItems->get((int) $row['purchase_order_item_id']);
            if (! $poItem) {
                return back()->withErrors(['items' => __('One of the lines does not belong to this purchase order.')])->withInput();
            }
            if ((float) $row['quantity'] - $poItem->receivableQuantity() > 0.01) {
                return back()->withErrors(['items' => __('You cannot receive more than the ordered quantity still outstanding on a line.')])->withInput();
            }
            $rows[] = ['purchase_order_item_id' => $poItem->id, 'quantity' => round((float) $row['quantity'], 2)];
        }

        if (empty($rows)) {
            return back()->withErrors(['items' => __('Enter a received quantity on at least one line.')])->withInput();
        }

        $receipt = DB::transaction(function () use ($purchaseOrder, $data, $rows) {
            $receipt = GoodsReceipt::create([
                'purchase_order_id' => $purchaseOrder->id,
                'supplier_id' => $purchaseOrder->supplier_id,
                'received_by' => Auth::id(),
                'receipt_number' => GoodsReceipt::nextNumber($purchaseOrder->company_id),
                'received_date' => $data['received_date'],
                'delivery_note_reference' => $data['delivery_note_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => 'received',
            ]);
            $receipt->items()->createMany($rows);

            return $receipt;
        });

        AuditLog::record('goods_receipt.create', $receipt, __('Received goods against :po (:grn)', ['po' => $purchaseOrder->po_number, 'grn' => $receipt->receipt_number]));

        return redirect()->route('app.goods-receipts.show', $receipt)->with('status', __('Goods receipt recorded.'));
    }

    public function show(GoodsReceipt $goodsReceipt)
    {
        $goodsReceipt->load('items.purchaseOrderItem', 'purchaseOrder', 'supplier', 'receiver');

        return view('user.goods-receipts.show', ['receipt' => $goodsReceipt]);
    }

    public function void(GoodsReceipt $goodsReceipt)
    {
        if ($goodsReceipt->isVoid()) {
            return back()->withErrors(['receipt' => __('This receipt is already void.')]);
        }

        $goodsReceipt->load('items.purchaseOrderItem');

        // Voiding must not leave a bill covering goods that are no longer
        // recorded as received.
        foreach ($goodsReceipt->items as $line) {
            $poItem = $line->purchaseOrderItem;
            if ($poItem && round($poItem->receivedQuantity() - (float) $line->quantity, 2) + 0.01 < $poItem->billedQuantity()) {
                return back()->withErrors(['receipt' => __('Part of this receipt has already been billed. Void or reduce the bill first.')]);
            }
        }

        $goodsReceipt->update(['status' => 'void']);
        AuditLog::record('goods_receipt.void', $goodsReceipt, __('Voided goods receipt :grn', ['grn' => $goodsReceipt->receipt_number]));

        return back()->with('status', __('Goods receipt voided.'));
    }

    private function blockedReason(PurchaseOrder $order): ?string
    {
        if (! in_array($order->status, self::OPEN_STATUSES, true)) {
            return __('Goods can only be received against an approved purchase order that is not fully billed.');
        }

        $order->loadMissing('items');
        if ($order->items->every(fn ($item) => $item->receivableQuantity() <= 0.01)) {
            return __('Everything on this purchase order has already been received.');
        }

        return null;
    }
}
