@extends('layouts.app')

@section('title', __('Phase budget by month'))

@section('content')
<div class="flex items-center justify-between mb-2">
    <h1 class="text-xl font-bold text-slate-900">{{ __('Phase budget by month') }}</h1>
    <a href="{{ route('app.budgets.show', $budget) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back to budget') }}</a>
</div>
<p class="text-sm text-slate-500 mb-6">{{ __('Spread each account\'s annual amount across the months it will really be spent or earned. A row left blank stays an even twelfth per month. The annual amount becomes the sum of the months you enter.') }}</p>

@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

@if ($lines->isEmpty())
    <div class="bg-white rounded-xl border border-slate-100 p-6 text-sm text-slate-500">{{ __('No account budgets set yet.') }} <a href="{{ route('app.budgets.edit', $budget) }}" class="text-brand-700 font-semibold hover:underline">{{ __('Add some') }}</a></div>
@else
<form method="POST" action="{{ route('app.budgets.phasing.save', $budget) }}" class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    @csrf
    <table class="min-w-full text-xs">
        <thead><tr class="text-slate-500 border-b border-slate-100">
            <th class="px-3 py-3 text-start font-medium">{{ __('Account') }}</th>
            <th class="px-2 py-3 text-end font-medium">{{ __('Annual') }}</th>
            @foreach (range(1, 12) as $m)<th class="px-1 py-3 text-end font-medium">{{ \Illuminate\Support\Carbon::create(2000, $m, 1)->translatedFormat('M') }}</th>@endforeach
        </tr></thead>
        <tbody>
        @foreach ($lines as $line)
            <tr class="border-b border-slate-50">
                <td class="px-3 py-2 whitespace-nowrap">{{ $line->account->code }} — {{ $line->account->name }}</td>
                <td class="px-2 py-2 text-end tabular-nums text-slate-500">{{ number_format((float) $line->amount, 2) }}</td>
                @foreach (range(1, 12) as $m)
                    <td class="px-1 py-2"><input type="number" step="0.01" min="0" name="months[{{ $line->id }}][{{ $m }}]" value="{{ old('months.'.$line->id.'.'.$m, $line->isPhased() ? $line->monthAmount($m) : '') }}" placeholder="{{ number_format($line->monthAmount($m), 2, '.', '') }}" class="w-20 rounded border border-slate-200 text-end text-xs"></td>
                @endforeach
            </tr>
        @endforeach
        </tbody>
    </table>
    <div class="p-4"><button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save phasing') }}</button></div>
</form>
@endif
@endsection
