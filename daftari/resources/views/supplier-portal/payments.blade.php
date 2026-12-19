@extends('layouts.portal')

@section('title', __('Payments'))

@section('content')
<h1 class="text-xl font-bold text-slate-900 mb-6">{{ __('Payments made to you') }}</h1>
<div class="bg-white rounded-xl border border-slate-100">
    @if ($payments->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No payments yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium text-start">{{ __('Voucher') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Date') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Method') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Reference') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($payments as $payment)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-6 py-3 font-medium text-slate-900">{{ $payment->voucher_number }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $payment->date?->format('Y-m-d') }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ ucfirst(str_replace('_', ' ', (string) $payment->method)) }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $payment->reference ?: '—' }}</td>
                        <td class="px-6 py-3">{{ \App\Support\Money::format($payment->amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
<div class="mt-4">{{ $payments->links() }}</div>
@endsection
