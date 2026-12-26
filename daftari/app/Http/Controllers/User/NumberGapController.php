<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Services\Reports\NumberGapService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class NumberGapController extends Controller
{
    public function __invoke(Request $request, NumberGapService $service)
    {
        $company = Auth::user()->company;
        $type = (string) $request->query('type', 'invoices');
        abort_unless(array_key_exists($type, NumberGapService::types()), 404);

        return view('user.reports.number-gaps', [
            'type' => $type,
            'series' => $service->forType($company, $type),
            'summary' => $service->summary($company),
            'labels' => [
                'invoices' => __('Invoices'),
                'credit_notes' => __('Credit notes'),
                'debit_notes' => __('Debit notes'),
                'bills' => __('Bills'),
                'payment_vouchers' => __('Payment vouchers'),
                'receipt_vouchers' => __('Receipt vouchers'),
                'quotations' => __('Quotations'),
                'purchase_orders' => __('Purchase orders'),
            ],
        ]);
    }
}
