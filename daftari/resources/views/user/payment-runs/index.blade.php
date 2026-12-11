@extends('layouts.app')

@section('title', __('Payment Run'))

@section('content')
@php $payable = $payable; @endphp
<div class="mb-6">
    <p class="text-sm text-slate-500">{{ __('Pay several supplier bills at once. One payment voucher is created per bill, exactly as if you had paid each one yourself (withholding tax and the approval threshold apply as usual).') }}</p>
</div>
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<form method="GET" class="mb-4 flex items-center gap-2 text-sm">
    <label class="text-slate-600">{{ __('Bills due within') }}</label>
    <select name="within" class="rounded-lg border border-slate-200" onchange="this.form.submit()">
        @foreach ([0 => __('today (incl. overdue)'), 7 => __('7 days'), 14 => __('14 days'), 30 => __('30 days'), 60 => __('60 days')] as $d => $label)
            <option value="{{ $d }}" @selected($within === $d)>{{ $label }}</option>
        @endforeach
    </select>
</form>

<form method="POST" action="{{ route('app.payment-runs.store') }}" class="bg-white rounded-xl border border-slate-100">
    @csrf
    @if ($bills->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No unpaid bills fall due in this window.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-4 py-3"><input type="checkbox" onclick="document.querySelectorAll('.run-bill').forEach(c => c.checked = this.checked)"></th>
                <th class="px-4 py-3 font-medium">{{ __('Supplier') }}</th><th class="px-4 py-3 font-medium">{{ __('Bill') }}</th>
                <th class="px-4 py-3 font-medium">{{ __('Due') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Balance') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('To pay now') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($bills as $b)
                @php $due = $b->due_date ?? $b->bill_date; @endphp
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-4 py-3"><input type="checkbox" class="run-bill" name="bills[]" value="{{ $b->id }}" @checked($due->isPast())></td>
                    <td class="px-4 py-3">{{ $b->supplier->name }}</td>
                    <td class="px-4 py-3">{{ $b->bill_number }}</td>
                    <td class="px-4 py-3 {{ $due->isPast() ? 'text-red-600' : '' }}">{{ $due->format('Y-m-d') }}</td>
                    <td class="px-4 py-3 text-right">{{ \App\Support\Money::format($b->balanceDue()) }}</td>
                    <td class="px-4 py-3 text-right font-medium">{{ \App\Support\Money::format($payable($b)) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <div class="grid sm:grid-cols-4 gap-3 border-t border-slate-100 p-4 items-end">
            <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Pay from') }}</label>
                <select name="bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200">@foreach ($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select></div>
            <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Payment date') }}</label>
                <input type="date" name="date" value="{{ now()->toDateString() }}" required class="mt-1 w-full rounded-lg border border-slate-200"></div>
            <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Method') }}</label>
                <select name="method" class="mt-1 w-full rounded-lg border border-slate-200"><option value="bank_transfer">{{ __('Bank transfer') }}</option><option value="cash">{{ __('Cash') }}</option><option value="card">{{ __('Card') }}</option></select></div>
            <button data-confirm="{{ __('Create payment vouchers for the ticked bills?') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Pay selected bills') }}</button>
        </div>
    @endif
</form>
@endsection
