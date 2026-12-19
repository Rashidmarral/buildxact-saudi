<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ExchangeRate;
use App\Services\ExchangeRateFetcher;
use App\Support\Currencies;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ExchangeRateController extends Controller
{
    public function index()
    {
        $company = Auth::user()->company;

        return view('user.exchange-rates.index', [
            'company' => $company,
            'rates' => ExchangeRate::orderByDesc('rate_date')->orderByDesc('id')->limit(100)->get(),
            'currencies' => array_diff_key(Currencies::catalog(), [$company->currency => 1]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $company = Auth::user()->company;
        $codes = array_keys(array_diff_key(Currencies::catalog(), [$company->currency => 1]));

        $data = $request->validate([
            'currency' => ['required', Rule::in($codes)],
            'rate' => ['required', 'numeric', 'min:0.000001', 'max:1000000'],
            'rate_date' => ['required', 'date', 'before_or_equal:today'],
        ]);

        ExchangeRate::updateOrCreate(
            ['company_id' => $company->id, 'currency' => $data['currency'], 'rate_date' => $data['rate_date']],
            ['rate' => $data['rate'], 'source' => 'manual'],
        );
        AuditLog::record('exchange_rate.save', null, __('Saved exchange rate :cur = :rate :base', ['cur' => $data['currency'], 'rate' => $data['rate'], 'base' => $company->currency]));

        return back()->with('status', __('Exchange rate saved.'));
    }

    public function destroy(ExchangeRate $exchangeRate): RedirectResponse
    {
        $exchangeRate->delete();

        return back()->with('status', __('Exchange rate deleted.'));
    }

    public function toggleAuto(Request $request): RedirectResponse
    {
        $company = Auth::user()->company;
        $company->update(['auto_exchange_rates' => $request->boolean('auto_exchange_rates')]);

        return back()->with('status', $company->auto_exchange_rates
            ? __('Automatic rates are on. They are fetched daily; you can also fetch now.')
            : __('Automatic rates are off.'));
    }

    public function fetchNow(ExchangeRateFetcher $fetcher): RedirectResponse
    {
        $company = Auth::user()->company;

        try {
            $count = $fetcher->fetchFor($company);
        } catch (\Throwable $e) {
            return back()->withErrors(['fetch' => __('Could not fetch rates: :msg', ['msg' => $e->getMessage()])]);
        }

        return back()->with('status', __(':n rate(s) updated.', ['n' => $count]));
    }
}
