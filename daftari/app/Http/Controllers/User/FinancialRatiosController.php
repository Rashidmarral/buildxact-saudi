<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesReportPeriod;
use App\Services\Reports\FinancialRatiosService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class FinancialRatiosController extends Controller
{
    use ResolvesReportPeriod;

    public function __invoke(Request $request, FinancialRatiosService $service)
    {
        $company = Auth::user()->company;
        $period = $this->resolvePeriod($request);

        return view('user.reports.financial-ratios', [
            'period' => $period,
            'data' => $service->compute($company, $period['from'], $period['to']),
        ]);
    }
}
