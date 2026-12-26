<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Supplier;
use App\Models\SupplierRating;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SupplierRatingController extends Controller
{
    public function store(Request $request, Supplier $supplier)
    {
        $data = $request->validate([
            'quality' => ['required', 'integer', 'between:1,5'],
            'delivery' => ['required', 'integer', 'between:1,5'],
            'price' => ['required', 'integer', 'between:1,5'],
            'service' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        $rating = $supplier->ratings()->create($data + ['company_id' => $supplier->company_id, 'rated_by' => Auth::id(), 'rated_on' => now()->toDateString()]);
        AuditLog::record('supplier.rate', $supplier, __('Rated supplier :name (:avg / 5)', ['name' => $supplier->name, 'avg' => number_format($rating->average(), 1)]));

        return back()->with('status', __('Rating added.'));
    }

    public function destroy(Supplier $supplier, SupplierRating $rating)
    {
        abort_unless($rating->supplier_id === $supplier->id, 404);
        $rating->delete();

        return back()->with('status', __('Rating deleted.'));
    }
}
