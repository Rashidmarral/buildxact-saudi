@extends('layouts.app')

@section('title', __('Expense claims'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Expense claims') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Claim back money you spent for the company. A manager approves the claim, then it is paid back.') }}</p>
    </div>
    <div class="flex gap-2">
        <form method="GET">
            <select name="status" onchange="this.form.submit()" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('All statuses') }}</option>
                @foreach (['draft' => __('Draft'), 'submitted' => __('Awaiting approval'), 'approved' => __('Approved'), 'rejected' => __('Rejected')] as $value => $label)
                    <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </form>
        <a href="{{ route('app.expense-claims.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New claim') }}</a>
    </div>
</div>

@if (session('status'))
    <div class="mb-6 rounded-xl border border-emerald-100 bg-emerald-50 p-4 text-sm text-emerald-700">{{ session('status') }}</div>
@endif

<div class="bg-white rounded-xl border border-slate-100 overflow-hidden">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60">
                <th class="py-3 px-4 font-medium text-start">{{ __('Claim') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Title') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Claimant') }}</th>
                <th class="py-3 px-4 font-medium text-end">{{ __('Total') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Status') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($claims as $claim)
                @php
                    $badge = match ($claim->status) {
                        'submitted' => ['bg-amber-50 text-amber-700', __('Awaiting approval')],
                        'approved' => ['bg-emerald-50 text-emerald-700', __('Approved')],
                        'rejected' => ['bg-red-50 text-red-600', __('Rejected')],
                        default => ['bg-slate-100 text-slate-500', __('Draft')],
                    };
                @endphp
                <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50/50">
                    <td class="py-3 px-4"><a href="{{ route('app.expense-claims.show', $claim) }}" class="font-medium text-brand-700 hover:underline">{{ $claim->claim_number }}</a></td>
                    <td class="py-3 px-4">{{ $claim->title }}</td>
                    <td class="py-3 px-4 text-slate-500">{{ $claim->submitter?->name }}</td>
                    <td class="py-3 px-4 text-end font-medium">{{ \App\Support\Money::format($claim->total) }}</td>
                    <td class="py-3 px-4"><span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $badge[0] }}">{{ $badge[1] }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-10 text-center text-slate-400">{{ __('No expense claims yet.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $claims->links() }}</div>
@endsection
