<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Services\Purchases\SupplierReconciliationService;
use App\Support\CsvImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class SupplierReconciliationController extends Controller
{
    public function form()
    {
        return view('user.suppliers.reconcile', [
            'suppliers' => Supplier::where('company_id', Auth::user()->company_id)->orderBy('name')->get(['id', 'name']),
            'result' => null,
        ]);
    }

    public function template()
    {
        $csv = "date,reference,description,debit,credit\n"
            ."2026-11-03,INV-1042,Invoice,1150.00,\n"
            ."2026-11-20,PAY-883,Payment received,,1150.00\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="supplier-statement-template.csv"',
        ]);
    }

    public function run(Request $request, SupplierReconciliationService $service)
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'file' => ['required', 'file', 'mimes:csv,txt'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'their_closing' => ['nullable', 'numeric'],
        ]);

        $supplier = Supplier::where('company_id', Auth::user()->company_id)->findOrFail($data['supplier_id']);
        $rows = CsvImporter::parse($request->file('file'));

        if ($rows === []) {
            return back()->withInput()->withErrors(['file' => __('The file has no rows. The first row must be the column headers.')]);
        }

        $result = $service->reconcile(
            $supplier,
            $rows,
            ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : null,
            ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : null,
            isset($data['their_closing']) && $data['their_closing'] !== '' ? (float) $data['their_closing'] : null,
        );

        return view('user.suppliers.reconcile', [
            'suppliers' => Supplier::where('company_id', Auth::user()->company_id)->orderBy('name')->get(['id', 'name']),
            'result' => $result,
            'supplier' => $supplier,
        ]);
    }
}
