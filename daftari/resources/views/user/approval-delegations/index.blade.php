@extends('layouts.app')

@section('title', __('Approval delegation'))

@section('content')
@php $input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 text-sm'; @endphp
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Approval delegation') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Going on leave? Let a colleague approve in your place for a set period. They can approve what you could, nothing else, and they cannot pass it on. Approving your own documents is still not allowed.') }}</p>
</div>
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<form method="POST" action="{{ route('app.approval-delegations.store') }}" class="bg-white rounded-xl border border-slate-100 p-6 mb-6 grid sm:grid-cols-5 gap-4 items-end">
    @csrf
    @if (auth()->user()->isOwner())
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Approver going away') }}</label>
            <select name="delegator_id" class="{{ $input }}">@foreach ($approvers as $u)<option value="{{ $u->id }}" @selected(old('delegator_id', auth()->id()) == $u->id)>{{ $u->name }}</option>@endforeach</select></div>
    @endif
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Who covers') }}</label>
        <select name="delegate_id" required class="{{ $input }}"><option value="">—</option>@foreach ($team as $u)@if ($u->id !== auth()->id() || auth()->user()->isOwner())<option value="{{ $u->id }}" @selected(old('delegate_id') == $u->id)>{{ $u->name }}</option>@endif @endforeach</select></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('From') }}</label><input type="date" name="starts_on" required value="{{ old('starts_on', now()->toDateString()) }}" class="{{ $input }}"></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Until') }}</label><input type="date" name="ends_on" required value="{{ old('ends_on') }}" class="{{ $input }}"></div>
    <div><button class="w-full rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Delegate') }}</button></div>
    <div class="sm:col-span-5"><input name="note" maxlength="255" value="{{ old('note') }}" placeholder="{{ __('Note (optional), e.g. annual leave') }}" class="{{ $input }}"></div>
</form>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($delegations->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No delegations yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-6 py-3 font-medium">{{ __('Approver') }}</th><th class="px-6 py-3 font-medium">{{ __('Covered by') }}</th>
                <th class="px-6 py-3 font-medium">{{ __('Period') }}</th><th class="px-6 py-3 font-medium">{{ __('Status') }}</th><th class="px-6 py-3"></th>
            </tr></thead>
            <tbody>
            @foreach ($delegations as $d)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-6 py-3 font-medium text-slate-800">{{ $d->delegator->name }}</td>
                    <td class="px-6 py-3">{{ $d->delegate->name }}@if ($d->note)<span class="block text-xs text-slate-400">{{ $d->note }}</span>@endif</td>
                    <td class="px-6 py-3">{{ $d->starts_on->format('Y-m-d') }} → {{ $d->ends_on->format('Y-m-d') }}</td>
                    <td class="px-6 py-3">{{ $d->isActive() ? __('Active now') : ($d->starts_on->isFuture() ? __('Upcoming') : __('Ended')) }}</td>
                    <td class="px-6 py-3 text-end">
                        @if (auth()->user()->isOwner() || $d->delegator_id === auth()->id())
                            <form method="POST" action="{{ route('app.approval-delegations.destroy', $d) }}" class="inline" data-confirm="{{ __('End this delegation?') }}">@csrf @method('DELETE')<button class="text-xs font-semibold text-red-600 hover:underline">{{ $d->ends_on->isPast() ? __('Remove') : __('End') }}</button></form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
