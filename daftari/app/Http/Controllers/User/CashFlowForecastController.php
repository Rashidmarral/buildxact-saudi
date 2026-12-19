<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Services\Reports\CashFlowForecastService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CashFlowForecastController extends Controller
{
    public function index(Request $request, CashFlowForecastService $service)
    {
        $weeks = in_array((int) $request->query('weeks', 13), [4, 8, 13, 26], true) ? (int) $request->query('weeks', 13) : 13;

        return view('user.reports.cash-forecast', [
            'forecast' => $service->forecast(Auth::user()->company, $weeks),
            'weeks' => $weeks,
            'currency' => Auth::user()->company->currency,
        ]);
    }
}
