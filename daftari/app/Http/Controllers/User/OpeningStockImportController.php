<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ImportsCsv;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\StockAdjustment;
use App\Models\Warehouse;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loads opening stock quantities from a CSV as ordinary "increase" stock
 * adjustments (so each one posts to the ledger at the item's purchase
 * price and can be revoked individually, like any manual adjustment).
 */
class OpeningStockImportController extends Controller
{
    use ImportsCsv;

    public function show()
    {
        return view('user.inventory.opening-stock-import');
    }

    public function template()
    {
        $csv = "sku,warehouse,quantity\nSKU-001,Main warehouse,120\n";

        return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="opening-stock-template.csv"']);
    }

    public function import(Request $request, LedgerPostingService $ledger)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt']]);

        $warehouses = Warehouse::orderBy('id')->get();

        $result = $this->runCsvImport(
            $request->file('file'),
            function (array $row) use ($warehouses) {
                $key = $row['sku'] ?? '';
                $item = $key === '' ? null : Item::where('sku', $key)->orWhere('barcode', $key)->first();
                if (! $item) {
                    throw ValidationException::withMessages(['sku' => __('No item with SKU/barcode ":key".', ['key' => $key])]);
                }

                $name = trim((string) ($row['warehouse'] ?? ''));
                $warehouse = $name === ''
                    ? ($warehouses->count() === 1 ? $warehouses->first() : null)
                    : $warehouses->first(fn ($w) => strcasecmp($w->name, $name) === 0);
                if (! $warehouse) {
                    throw ValidationException::withMessages(['warehouse' => $name === '' ? __('Warehouse is required when you have more than one.') : __('No warehouse named ":name".', ['name' => $name])]);
                }

                $qty = $row['quantity'] ?? '';
                if (! is_numeric($qty) || (float) $qty <= 0) {
                    throw ValidationException::withMessages(['quantity' => __('Quantity must be a number above zero.')]);
                }

                return ['item' => $item, 'warehouse' => $warehouse, 'quantity' => (float) $qty];
            },
            function (array $data) use ($ledger) {
                DB::transaction(function () use ($data, $ledger) {
                    $adjustment = StockAdjustment::create([
                        'item_id' => $data['item']->id,
                        'warehouse_id' => $data['warehouse']->id,
                        'created_by' => Auth::id(),
                        'type' => 'increase',
                        'quantity' => $data['quantity'],
                        'reason' => __('Opening stock (CSV import)'),
                        'date' => now()->toDateString(),
                        'status' => 'recorded',
                    ]);

                    ItemStock::firstOrCreate(['item_id' => $adjustment->item_id, 'warehouse_id' => $adjustment->warehouse_id], ['quantity' => 0])
                        ->increment('quantity', $data['quantity']);
                    $ledger->postStockAdjustment($adjustment);
                });
            },
        );

        AuditLog::record('stock.opening_import', null, __(':count opening stock line(s) imported via CSV', ['count' => $result['imported']]));

        return redirect()->route('app.opening-stock.import')->with('import_result', $result + ['label' => __('stock line(s)')]);
    }
}
