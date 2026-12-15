<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Item;
use App\Services\Limits\UsageLimitService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ItemApiController extends Controller
{
    public function index(Request $request)
    {
        $items = Item::orderBy('name')->paginate(min((int) $request->integer('per_page', 20), 100));

        return response()->json($items->through(fn (Item $item) => $this->transform($item)));
    }

    public function show(Item $item)
    {
        return response()->json($this->transform($item));
    }

    public function store(Request $request)
    {
        $company = Auth::user()->company;
        if (app(UsageLimitService::class)->reached($company, 'products')) {
            return response()->json(['message' => app(UsageLimitService::class)->friendlyMessage($company, 'products')], 422);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sku' => ['nullable', 'string', 'max:40', Rule::unique('items', 'sku')->where('company_id', $company->id)],
            'barcode' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', 'string', 'max:100'],
            'item_type' => ['required', 'in:service,physical'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'track_inventory' => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = $request->boolean('is_active', true);
        $data['track_inventory'] = $data['item_type'] === 'physical' && $request->boolean('track_inventory');
        $data['tracking_type'] = 'none';
        $data['purchase_price'] = $data['purchase_price'] ?? 0;

        $item = Item::create($data);
        AuditLog::record('item.create', $item, __('Created item :name', ['name' => $item->name]));

        return response()->json($this->transform($item), 201);
    }

    private function transform(Item $item): array
    {
        return [
            'id' => $item->id,
            'name' => $item->name,
            'name_ar' => $item->name_ar,
            'sku' => $item->sku,
            'barcode' => $item->barcode,
            'category' => $item->category,
            'unit' => $item->unit,
            'unit_code' => $item->unit_code,
            'unit_price' => $item->unit_price,
            'vat_rate' => $item->vat_rate,
            'is_active' => $item->is_active,
            'track_inventory' => $item->track_inventory,
            'created_at' => $item->created_at,
            'updated_at' => $item->updated_at,
        ];
    }
}
