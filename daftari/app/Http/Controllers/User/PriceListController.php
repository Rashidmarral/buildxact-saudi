<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\PriceList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PriceListController extends Controller
{
    public function index()
    {
        return view('user.price-lists.index', ['lists' => PriceList::withCount(['prices', 'clients'])->orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:255']]);
        $list = PriceList::create($data);
        AuditLog::record('price_list.create', $list, __('Created price list ":name"', ['name' => $list->name]));

        return redirect()->route('app.price-lists.edit', $list)->with('status', __('Price list created — set the prices below.'));
    }

    public function edit(PriceList $priceList)
    {
        return view('user.price-lists.edit', [
            'list' => $priceList,
            'items' => Item::where('is_active', true)->orderBy('name')->get(),
            'prices' => $priceList->prices()->pluck('price', 'item_id'),
        ]);
    }

    public function update(Request $request, PriceList $priceList): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'prices' => ['nullable', 'array'],
            'prices.*' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $validItemIds = Item::pluck('id')->flip();

        DB::transaction(function () use ($priceList, $data, $validItemIds) {
            $priceList->update(['name' => $data['name'], 'notes' => $data['notes'] ?? null, 'is_active' => (bool) ($data['is_active'] ?? false)]);

            foreach ($data['prices'] ?? [] as $itemId => $price) {
                if (! isset($validItemIds[(int) $itemId])) {
                    continue;
                }

                if ($price === null || $price === '') {
                    $priceList->prices()->where('item_id', $itemId)->delete();
                } else {
                    $priceList->prices()->updateOrCreate(['item_id' => $itemId], ['price' => $price]);
                }
            }
        });

        AuditLog::record('price_list.update', $priceList, __('Updated price list ":name"', ['name' => $priceList->name]));

        return back()->with('status', __('Price list saved.'));
    }

    public function destroy(PriceList $priceList): RedirectResponse
    {
        AuditLog::record('price_list.delete', null, __('Deleted price list ":name"', ['name' => $priceList->name]));
        $priceList->delete();

        return redirect()->route('app.price-lists.index')->with('status', __('Price list deleted. Its clients now use the standard item prices.'));
    }
}
