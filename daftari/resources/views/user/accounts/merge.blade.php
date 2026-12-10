@extends('layouts.app')

@section('title', __('Merge accounts'))

@section('content')
@include('user.accounting.partials.tabs')

<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Merge duplicate accounts') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Moves each old account\'s balance into the account you keep with one journal entry, points future postings at it, and retires the old account. History is never edited or deleted.') }}</p>
    </div>
    <div class="flex items-center gap-2">
        <a href="{{ route('app.accounts.merges.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Merge history') }}</a>
        <a href="{{ route('app.accounts.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
    </div>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
        <ul class="list-disc ps-4">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif

<form method="GET" action="{{ route('app.accounts.merge.create') }}" class="bg-white rounded-xl border border-slate-100 p-6 grid md:grid-cols-2 gap-5 mb-6">
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Accounts to merge away (retire)') }}</label>
        <select name="sources[]" id="merge-sources" multiple class="mt-1 w-full">
            @foreach ($accounts as $a)
                <option value="{{ $a->id }}" @selected(in_array($a->id, $selectedSources, true))>{{ $a->code }} — {{ $a->name }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Account to keep (target)') }}</label>
        <select name="target" id="merge-target" class="mt-1 w-full">
            <option value="">{{ __('Select an account') }}</option>
            @foreach ($accounts as $a)
                <option value="{{ $a->id }}" @selected($targetId === $a->id)>{{ $a->code }} — {{ $a->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="md:col-span-2">
        <label class="block text-sm font-medium text-slate-700">{{ __('Reason') }}</label>
        <input type="text" name="reason" value="{{ $reason }}" maxlength="500" placeholder="{{ __('e.g. Duplicate supplier account — same supplier on 2010 and 2000-004') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
    </div>
    <div class="md:col-span-2">
        <button type="submit" class="rounded-lg bg-slate-900 px-5 py-2 text-sm font-semibold text-white hover:bg-slate-700">{{ __('Preview merge') }}</button>
    </div>
</form>

@if ($preview)
    <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-5">
        <h3 class="font-semibold text-slate-900">{{ __('Preview') }}</h3>

        @if ($preview['blockers'])
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <p class="font-semibold mb-1">{{ __('This merge cannot go ahead:') }}</p>
                <ul class="list-disc ps-5">@foreach ($preview['blockers'] as $b)<li>{{ $b }}</li>@endforeach</ul>
            </div>
        @endif

        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="py-2 pe-3 font-medium">{{ __('Account') }}</th>
                <th class="py-2 pe-3 font-medium text-end">{{ __('Net balance (Dr − Cr)') }}</th>
                <th class="py-2 font-medium">{{ __('Role') }}</th>
            </tr></thead>
            <tbody>
                @foreach ($preview['sources'] as $s)
                    <tr class="border-b border-slate-50">
                        <td class="py-2 pe-3">{{ $s->code }} — {{ $s->name }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($preview['nets'][$s->id] ?? 0, 2) }}</td>
                        <td class="py-2 text-slate-500">{{ __('Will be retired') }}</td>
                    </tr>
                @endforeach
                @if ($preview['target'])
                    <tr>
                        <td class="py-2 pe-3 font-semibold">{{ $preview['target']->code }} — {{ $preview['target']->name }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums font-semibold">+ {{ number_format($preview['net'], 2) }}</td>
                        <td class="py-2 text-emerald-700 font-semibold">{{ __('Kept — receives the balance') }}</td>
                    </tr>
                @endif
            </tbody>
        </table>

        @if ($preview['lines'])
            <div>
                <p class="text-sm font-semibold text-slate-700 mb-1">{{ __('Journal entry that will be posted (dated today)') }}</p>
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-slate-500 border-b border-slate-100"><th class="py-1 pe-3 font-medium">{{ __('Account') }}</th><th class="py-1 pe-3 font-medium text-end">{{ __('Debit') }}</th><th class="py-1 font-medium text-end">{{ __('Credit') }}</th></tr></thead>
                    <tbody>
                        @foreach ($preview['lines'] as $l)
                            <tr class="border-b border-slate-50"><td class="py-1 pe-3">{{ $l['account']->code }} — {{ $l['account']->name }}</td><td class="py-1 pe-3 text-end tabular-nums">{{ $l['debit'] ? number_format($l['debit'], 2) : '' }}</td><td class="py-1 text-end tabular-nums">{{ $l['credit'] ? number_format($l['credit'], 2) : '' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-sm text-slate-500">{{ __('All balances are zero — no journal entry is needed; the old accounts are simply retired.') }}</p>
        @endif

        @if ($preview['references'] || $preview['children'])
            <div class="text-sm text-slate-600">
                <p class="font-semibold text-slate-700 mb-1">{{ __('Will also be re-pointed to the target so future postings use it:') }}</p>
                <ul class="list-disc ps-5">
                    @foreach ($preview['references'] as $table => $count)<li>{{ str_replace('_', ' ', $table) }}: {{ $count }}</li>@endforeach
                    @if ($preview['children'])<li>{{ __('child accounts moved under the target: :n', ['n' => $preview['children']]) }}</li>@endif
                </ul>
            </div>
        @endif

        @unless ($preview['blockers'])
            <form method="POST" action="{{ route('app.accounts.merge.store') }}" onsubmit="return confirm('{{ __('Merge these accounts? This posts a journal entry and retires the old accounts. It can be reversed afterwards from Merge history.') }}')">
                @csrf
                @foreach ($selectedSources as $id)<input type="hidden" name="sources[]" value="{{ $id }}">@endforeach
                <input type="hidden" name="target" value="{{ $targetId }}">
                <input type="hidden" name="reason" value="{{ $reason }}">
                <button type="submit" @disabled(trim($reason) === '') class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800 disabled:opacity-40">{{ __('Confirm merge') }}</button>
                @if (trim($reason) === '')<span class="ms-2 text-xs text-amber-600">{{ __('Enter a reason above and preview again to enable this.') }}</span>@endif
            </form>
        @endunless
    </div>
@endif

<script>
document.addEventListener('DOMContentLoaded', () => {
    window.initSearchableSelect(document.getElementById('merge-sources'), { plugins: ['remove_button'], closeAfterSelect: false });
    window.initSearchableSelect(document.getElementById('merge-target'));
});
</script>
@endsection
