@extends('layouts.app')

@section('title', __('Petty Cash'))

@section('content')
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
<p class="text-sm text-slate-500 mb-6">{{ __('An imprest float: keep a fixed amount of cash on hand, record spending as usual from that cash account, then replenish back to the float and count the cash to catch differences.') }}</p>

@forelse ($floats as $f)
    @php $bal = round($f->currentBalance(), 2); $short = round((float) $f->imprest_amount - $bal, 2); @endphp
    <div class="bg-white rounded-xl border border-slate-100 p-6 mb-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-sm font-semibold text-slate-900">{{ $f->name }}</h2>
            <form method="POST" action="{{ route('app.petty-cash.float') }}" data-confirm="{{ __('Remove the float from this account?') }}">@csrf<input type="hidden" name="bank_account_id" value="{{ $f->id }}"><input type="hidden" name="imprest_amount" value=""><button class="text-xs text-slate-400 hover:text-red-600">{{ __('Remove float') }}</button></form>
        </div>
        <dl class="grid grid-cols-3 gap-4 my-4 text-sm">
            <div><dt class="text-slate-500">{{ __('Float') }}</dt><dd class="font-semibold">{{ \App\Support\Money::format($f->imprest_amount) }}</dd></div>
            <div><dt class="text-slate-500">{{ __('Balance per books') }}</dt><dd class="font-semibold">{{ \App\Support\Money::format($bal) }}</dd></div>
            <div><dt class="text-slate-500">{{ __('Spent / to replenish') }}</dt><dd class="font-semibold {{ $short > 0.004 ? 'text-amber-600' : '' }}">{{ \App\Support\Money::format(max(0, $short)) }}</dd></div>
        </dl>
        <div class="grid md:grid-cols-2 gap-4">
            <form method="POST" action="{{ route('app.petty-cash.replenish', $f) }}" class="rounded-lg border border-slate-100 p-3 space-y-2">@csrf
                <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Replenish to the float') }}</p>
                <select name="from_bank_account_id" class="w-full rounded-lg border border-slate-200 text-sm">@foreach ($sources->where('id', '!=', $f->id) as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select>
                <input type="date" name="date" value="{{ now()->toDateString() }}" class="w-full rounded-lg border border-slate-200 text-sm">
                <button class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white" @disabled($short <= 0.004)>{{ __('Replenish :amount', ['amount' => \App\Support\Money::format(max(0, $short))]) }}</button>
            </form>
            <form method="POST" action="{{ route('app.petty-cash.count', $f) }}" class="rounded-lg border border-slate-100 p-3 space-y-2">@csrf
                <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Count the cash') }}</p>
                <input type="number" step="0.01" min="0" name="counted_amount" placeholder="{{ __('Cash actually in the tin') }}" required class="w-full rounded-lg border border-slate-200 text-sm">
                <input type="date" name="counted_on" value="{{ now()->toDateString() }}" class="w-full rounded-lg border border-slate-200 text-sm">
                <input name="note" maxlength="255" placeholder="{{ __('Note (optional)') }}" class="w-full rounded-lg border border-slate-200 text-sm">
                <button data-confirm="{{ __('Record this count? Any difference is posted to the books.') }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold">{{ __('Record count') }}</button>
            </form>
        </div>
    </div>
@empty
    <p class="text-sm text-slate-500 mb-4">{{ __('No petty cash floats yet. Pick a cash account below and set its float.') }}</p>
@endforelse

<form method="POST" action="{{ route('app.petty-cash.float') }}" class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-3 gap-3 items-end mb-6">@csrf
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Cash account') }}</label><select name="bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200">@foreach ($candidates as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></div>
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Float amount') }}</label><input type="number" step="0.01" min="0.01" name="imprest_amount" required class="mt-1 w-full rounded-lg border border-slate-200"></div>
    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white" @disabled($candidates->isEmpty())>{{ __('Set float') }}</button>
</form>

@if ($counts->isNotEmpty())
    <div class="bg-white rounded-xl border border-slate-100 p-6"><h2 class="text-sm font-semibold mb-3">{{ __('Recent counts') }}</h2>
        <table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">{{ __('Date') }}</th><th>{{ __('Account') }}</th><th class="text-right">{{ __('Books') }}</th><th class="text-right">{{ __('Counted') }}</th><th class="text-right">{{ __('Difference') }}</th></tr></thead>
        <tbody>@foreach ($counts as $c)<tr class="border-t border-slate-50"><td class="py-1">{{ $c->counted_on->format('Y-m-d') }}</td><td>{{ $c->bankAccount->name }}</td><td class="text-right">{{ \App\Support\Money::format($c->book_balance) }}</td><td class="text-right">{{ \App\Support\Money::format($c->counted_amount) }}</td><td class="text-right {{ (float) $c->difference != 0 ? 'text-amber-600 font-medium' : '' }}">{{ \App\Support\Money::format($c->difference) }}</td></tr>@endforeach</tbody></table></div>
@endif
@endsection
