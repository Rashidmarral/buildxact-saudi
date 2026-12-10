@extends('layouts.app')

@section('title', __('Chart of Accounts'))

@php
    $typeLabels = [
        'asset' => __('Assets'),
        'liability' => __('Liabilities'),
        'equity' => __('Equity'),
        'revenue' => __('Revenue'),
        'expense' => __('Expenses'),
    ];
    $renderAccountRow = function (\App\Models\Account $account, $depth = 0) use ($typeLabels, $balances) {
        $padding = 1.25 + $depth * 1.5;
        $balance = $balances[$account->id] ?? 0.0;
        echo '<div class="flex items-center justify-between px-5 py-3" style="padding-inline-start: '.$padding.'rem">';
        echo '<div><span class="font-semibold text-slate-900">'.e($account->code.' '.$account->name).'</span>';
        if ($account->is_system) echo ' <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-500">'.e(__('System Account')).'</span>';
        if ($account->isRetiredOrMerged()) echo ' <span class="rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700">'.e($account->status === 'merged' ? __('Merged') : __('Retired')).'</span>';
        elseif (! $account->is_active) echo ' <span class="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-semibold text-red-500">'.e(__('Inactive')).'</span>';
        echo '</div>';
        echo '<div class="flex items-center gap-3 text-xs">';
        echo '<span class="font-medium text-slate-600 tabular-nums">'.e(\App\Support\Money::format(abs($balance)).' '.$account->drCrSuffix($balance)).'</span>';
        echo '<a href="'.e(route('app.ledger.index', ['account_id' => $account->id])).'" class="text-slate-500 hover:underline">'.e(__('Ledger')).'</a>';
        echo '<button type="button" onclick="openEditAccount('.$account->id.', \''.e(addslashes($account->code)).'\', \''.e(addslashes($account->name)).'\', \''.e(addslashes($account->name_ar)).'\', \''.$account->type.'\', \''.$account->normal_balance.'\', '.($account->is_system ? 'true' : 'false').', '.($account->parent_account_id ?? 'null').', \''.e(addslashes($account->category ?? '')).'\')" class="text-brand-700 hover:underline">'.e(__('Edit')).'</button>';
        echo '</div></div>';
    };
    $renderAccountTree = function ($nodes, $all, $depth = 0) use (&$renderAccountTree, $renderAccountRow) {
        foreach ($nodes as $node) {
            $renderAccountRow($node, $depth);
            $children = $all->where('parent_account_id', $node->id);
            if ($children->isNotEmpty()) $renderAccountTree($children, $all, $depth + 1);
        }
    };
@endphp

@section('content')
@include('user.accounting.partials.tabs')

<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Chart of Accounts') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Manage ledger accounts and required accounting mappings.') }}</p>
    </div>
    <div class="flex items-center gap-2">
        <a href="{{ route('app.accounts.import') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Import CSV') }}</a>
        <a href="{{ route('app.accounts.merge.create') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Merge accounts') }}</a>
        <a href="{{ route('app.accounts.export', request()->query()) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
        <button type="button" onclick="document.getElementById('add-account-modal').showModal()" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">+ {{ __('Add Account') }}</button>
    </div>
</div>

<form method="GET" class="bg-white rounded-xl border border-slate-100 p-4 mb-6 flex flex-wrap items-center gap-3">
    <input type="text" name="search" value="{{ request('search') }}" placeholder="{{ __('Search by code or name') }}" class="flex-1 min-w-[12rem] rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    <select name="type" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        <option value="">{{ __('All types') }}</option>
        @foreach ($types as $t)
            <option value="{{ $t }}" @selected(request('type') === $t)>{{ $typeLabels[$t] }}</option>
        @endforeach
    </select>
    <label class="flex items-center gap-2 text-sm text-slate-600">
        <input type="checkbox" name="show_inactive" value="1" @checked(request('show_inactive')) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
        {{ __('Show inactive') }}
    </label>
    <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Refresh') }}</button>
</form>

<div class="flex items-center gap-2 mb-4 text-sm">
    <a href="{{ route('app.accounts.index', array_merge(request()->query(), ['view' => 'list'])) }}" class="rounded-lg px-3 py-1.5 {{ $view === 'list' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">{{ __('List View') }}</a>
    <a href="{{ route('app.accounts.index', array_merge(request()->query(), ['view' => 'tree'])) }}" class="rounded-lg px-3 py-1.5 {{ $view === 'tree' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">{{ __('Tree View') }}</a>
</div>

<div class="bg-white rounded-xl border border-slate-100 divide-y divide-slate-50">
    @if ($accounts->isEmpty())
        <p class="px-5 py-10 text-center text-sm text-slate-400">{{ __('No accounts match your filters.') }}</p>
    @elseif ($view === 'tree')
        @foreach ($types as $t)
            @php($accountsOfType = $accounts->where('type', $t))
            @continue($accountsOfType->isEmpty())
            <div class="px-5 py-2 bg-slate-50 text-xs font-semibold uppercase text-slate-500">{{ $typeLabels[$t] }}</div>
            @php($roots = $accountsOfType->filter(fn ($a) => ! $a->parent_account_id || ! $accountsOfType->firstWhere('id', $a->parent_account_id)))
            @php($renderAccountTree($roots, $accountsOfType))
        @endforeach
    @else
        @foreach ($accounts as $account)
            <div class="flex items-center justify-between px-5 py-3">
                <div>
                    <div class="flex items-center gap-2">
                        <span class="font-semibold text-slate-900">{{ $account->code }} {{ $account->name }}</span>
                        @if ($account->is_system)<span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-500">{{ __('System Account') }}</span>@endif
                        @if ($account->status === 'merged')<span class="rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700">{{ __('Merged into :code', ['code' => $account->mergedInto?->code]) }}</span>
                        @elseif ($account->status === 'retired')<span class="rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700">{{ __('Retired') }}</span>
                        @elseunless ($account->is_active)<span class="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-semibold text-red-500">{{ __('Inactive') }}</span>@endif
                    </div>
                    <p class="text-xs text-slate-400 mt-0.5">{{ $typeLabels[$account->type] }} — {{ $account->normal_balance === 'debit' ? __('Debit') : __('Credit') }}@if ($account->category) — {{ $account->category }}@endif</p>
                </div>
                <div class="flex items-center gap-3 text-xs">
                    @php($balance = $balances[$account->id] ?? 0.0)
                    <span class="font-medium text-slate-600 tabular-nums">{{ \App\Support\Money::format(abs($balance)) }} {{ $account->drCrSuffix($balance) }}</span>
                    <a href="{{ route('app.ledger.index', ['account_id' => $account->id]) }}" class="text-slate-500 hover:underline">{{ __('Ledger') }}</a>
                    <button type="button"
                        onclick="openEditAccount({{ $account->id }}, '{{ addslashes($account->code) }}', '{{ addslashes($account->name) }}', '{{ addslashes($account->name_ar) }}', '{{ $account->type }}', '{{ $account->normal_balance }}', {{ $account->is_system ? 'true' : 'false' }}, {{ $account->parent_account_id ?? 'null' }}, '{{ addslashes($account->category ?? '') }}')"
                        class="text-brand-700 hover:underline">{{ __('Edit') }}</button>
                    @if ($account->status === 'retired')
                        <form method="POST" action="{{ route('app.accounts.reactivate-retired', $account) }}">
                            @csrf
                            <button type="submit" class="text-emerald-600 hover:underline">{{ __('Reactivate') }}</button>
                        </form>
                    @elseif ($account->status === 'merged')
                        <a href="{{ route('app.accounts.merges.index') }}" class="text-slate-500 hover:underline">{{ __('Merge history') }}</a>
                    @elseif ($account->is_active)
                        <form method="POST" action="{{ route('app.accounts.deactivate', $account) }}">
                            @csrf
                            <button type="submit" class="text-slate-500 hover:underline">{{ __('Deactivate') }}</button>
                        </form>
                        @unless ($account->is_system)
                            <a href="{{ route('app.accounts.merge.create', ['sources' => [$account->id]]) }}" class="text-slate-500 hover:underline">{{ __('Merge') }}</a>
                            <form method="POST" action="{{ route('app.accounts.retire', $account) }}" data-confirm="{{ __('Retire this account? Its balance must be zero. It stays in history and reports but can no longer be used.') }}" data-prompt-field="reason" data-prompt-label="{{ __('Reason for retiring') }}">
                                @csrf
                                <input type="hidden" name="reason" value="">
                                <button type="submit" class="text-amber-700 hover:underline">{{ __('Retire') }}</button>
                            </form>
                        @endunless
                    @else
                        <form method="POST" action="{{ route('app.accounts.activate', $account) }}">
                            @csrf
                            <button type="submit" class="text-emerald-600 hover:underline">{{ __('Activate') }}</button>
                        </form>
                    @endif
                    @unless ($account->is_system)
                        <form method="POST" action="{{ route('app.accounts.destroy', $account) }}" data-confirm="{{ __('Delete this account?') }}">
                            @csrf @method('DELETE')
                            <button type="submit" class="text-red-600 hover:underline">{{ __('Delete') }}</button>
                        </form>
                    @endunless
                </div>
            </div>
        @endforeach
    @endif
</div>

<div class="bg-white rounded-xl border border-slate-100 p-6 mt-8">
    <h3 class="font-semibold text-slate-900">{{ __('Account Mappings') }}</h3>
    <p class="text-sm text-slate-500 mt-1 mb-4">{{ __('Map required accounting keys to active GL accounts.') }}</p>
    <div class="divide-y divide-slate-50">
        @foreach ($mappingCatalog as $key => $meta)
            @php($current = $mappings[$key]->account_id ?? null)
            @php($compatibleAccounts = $meta['allowed_type'] ? $activeAccounts->where('type', $meta['allowed_type']) : $activeAccounts)
            <form method="POST" action="{{ route('app.accounts.mappings.update') }}" class="flex items-center justify-between gap-4 py-3">
                @csrf
                <input type="hidden" name="key" value="{{ $key }}">
                <div>
                    <p class="text-sm font-semibold text-slate-800">{{ __($meta['label']) }}</p>
                    <p class="text-xs text-slate-400">{{ $meta['default_code'] }} — {{ $key }}</p>
                    @if ($meta['allowed_type'])
                        <span class="inline-block mt-1 rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-500">{{ $typeLabels[$meta['allowed_type']] }}</span>
                    @endif
                </div>
                <div class="flex items-center gap-2">
                    <select name="account_id" class="account-mapping-select min-w-[14rem]">
                        {{-- Only accounts of the role's own type are listed —
                             the server independently rejects a mismatched
                             type/inactive account regardless (a crafted POST
                             could otherwise bypass this <select>). --}}
                        @foreach ($compatibleAccounts as $acc)
                            <option value="{{ $acc->id }}" @selected($current === $acc->id)>{{ $acc->code }} - {{ $acc->name }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Save') }}</button>
                </div>
            </form>
        @endforeach
    </div>
    <p class="mt-4 text-xs text-slate-400">{{ __('System accounts and required mappings cannot be deactivated once used.') }}</p>
</div>

@if ($branches->isNotEmpty())
    <div class="bg-white rounded-xl border border-slate-100 p-6 mt-8">
        <h3 class="font-semibold text-slate-900">{{ __('Branch Overrides') }}</h3>
        <p class="text-sm text-slate-500 mt-1 mb-4">{{ __('Each branch can post its sales and purchases to its own accounts instead of the company default above — e.g. a separate revenue account per branch. Anything a branch leaves unset falls back to the company default.') }}</p>
        <div class="divide-y divide-slate-50">
            @foreach ($branches as $branch)
                <div class="flex items-center justify-between py-3">
                    <div>
                        <p class="text-sm font-semibold text-slate-800">{{ $branch->name }}</p>
                        <p class="text-xs text-slate-400">{{ $branch->code }}</p>
                    </div>
                    <a href="{{ route('app.accounts.branch-mappings', $branch) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Configure overrides') }}</a>
                </div>
            @endforeach
        </div>
    </div>
@endif

<dialog id="add-account-modal" class="rounded-2xl border border-slate-100 p-0 w-full max-w-md backdrop:bg-slate-900/40">
    <form method="POST" action="{{ route('app.accounts.store') }}" class="p-6 space-y-4">
        @csrf
        <div class="flex items-start justify-between">
            <h3 class="text-lg font-bold text-slate-900">{{ __('Add Account') }}</h3>
            <button type="button" onclick="document.getElementById('add-account-modal').close()" class="text-slate-400 hover:text-slate-600">✕</button>
        </div>
        <div class="grid grid-cols-2 gap-3">
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Code') }}</label>
                <input type="text" name="code" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Type') }}</label>
                <select name="type" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    @foreach ($types as $t)<option value="{{ $t }}">{{ $typeLabels[$t] }}</option>@endforeach
                </select>
            </div>
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Name') }}</label>
            <input type="text" name="name" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Name (Arabic)') }}</label>
            <input type="text" name="name_ar" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Category (optional)') }}</label>
            <input type="text" name="category" id="add-account-category" list="account-category-options" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            <p class="mt-1 text-xs text-slate-400">{{ __('Groups this account on Trial Balance and Balance Sheet — e.g. "Cash and cash equivalents". Left blank, it falls under a generic "Other" group for its type.') }}</p>
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Normal balance') }}</label>
            <select name="normal_balance" id="add-account-balance" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                <option value="debit">{{ __('Debit') }}</option>
                <option value="credit">{{ __('Credit') }}</option>
            </select>
            <p class="mt-1 text-xs text-slate-400">{{ __('A contra-asset (e.g. Accumulated Depreciation) is still type "Asset" but set to Credit — a real credit to it then correctly reduces the asset total it sits under, instead of adding to it.') }}</p>
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Parent account (optional)') }}</label>
            <select name="parent_account_id" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('None — top level') }}</option>
                @foreach ($allAccounts as $acc)<option value="{{ $acc->id }}">{{ $acc->label() }}</option>@endforeach
            </select>
            <p class="mt-1 text-xs text-slate-400">{{ __('Nests this account under another in Tree View.') }}</p>
        </div>
        <button type="submit" class="w-full rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Add Account') }}</button>
    </form>
</dialog>

<datalist id="account-category-options">
    @foreach ($existingCategories as $cat)<option value="{{ $cat }}"></option>@endforeach
</datalist>

<dialog id="edit-account-modal" class="rounded-2xl border border-slate-100 p-0 w-full max-w-md backdrop:bg-slate-900/40">
    <form method="POST" id="edit-account-form" class="p-6 space-y-4">
        @csrf @method('PUT')
        <div class="flex items-start justify-between">
            <h3 class="text-lg font-bold text-slate-900">{{ __('Edit Account') }}</h3>
            <button type="button" onclick="document.getElementById('edit-account-modal').close()" class="text-slate-400 hover:text-slate-600">✕</button>
        </div>
        <p id="edit-account-system-note" class="text-xs text-amber-600 hidden">{{ __('System accounts keep their code, type, and normal balance fixed — only the name is editable.') }}</p>
        <div class="grid grid-cols-2 gap-3">
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Code') }}</label>
                <input type="text" name="code" id="edit-account-code" required readonly class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500 read-only:bg-slate-50 read-only:text-slate-400">
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Type') }}</label>
                <select id="edit-account-type" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500" onchange="document.getElementById('edit-account-type-hidden').value = this.value">
                    @foreach ($types as $t)<option value="{{ $t }}">{{ $typeLabels[$t] }}</option>@endforeach
                </select>
                <input type="hidden" name="type" id="edit-account-type-hidden">
            </div>
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Name') }}</label>
            <input type="text" name="name" id="edit-account-name" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Name (Arabic)') }}</label>
            <input type="text" name="name_ar" id="edit-account-name-ar" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Category (optional)') }}</label>
            <input type="text" name="category" id="edit-account-category" list="account-category-options" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500 read-only:bg-slate-50 read-only:text-slate-400">
            <p id="edit-account-category-system-note" class="mt-1 text-xs text-slate-400 hidden">{{ __('System accounts keep their category fixed.') }}</p>
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Normal balance') }}</label>
            <select id="edit-account-balance" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500" onchange="document.getElementById('edit-account-balance-hidden').value = this.value">
                <option value="debit">{{ __('Debit') }}</option>
                <option value="credit">{{ __('Credit') }}</option>
            </select>
            <input type="hidden" name="normal_balance" id="edit-account-balance-hidden">
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Parent account (optional)') }}</label>
            <select name="parent_account_id" id="edit-account-parent" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('None — top level') }}</option>
                @foreach ($allAccounts as $acc)<option value="{{ $acc->id }}" data-id="{{ $acc->id }}">{{ $acc->label() }}</option>@endforeach
            </select>
        </div>
        <button type="submit" class="w-full rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save changes') }}</button>
    </form>
</dialog>

<script>
// "31 blade files app-wide use a bare <select> for account_id with no
// type-ahead library" — the Account Mapping list is the highest-
// consequence one: repointing a mapping silently redirects where every
// future posting of that kind lands company-wide (AccountController::
// updateMapping()'s own logging). These selects are visible on page
// load (not inside a closed <dialog>), so they can be upgraded
// immediately rather than lazily on open.
//
// app.js loads as a type="module" script, which (like a classic `defer`
// script) only ever runs after the document has finished parsing — this
// inline, non-module script runs immediately as the parser reaches it,
// well before that, so window.initSearchableSelect (defined in app.js)
// isn't there yet; DOMContentLoaded fires after it is, same convention
// already used for every Chart.js chart elsewhere in the app.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.account-mapping-select').forEach((select) => window.initSearchableSelect(select));
});

// Picking "Contra-Asset" as the category is the one combination that
// genuinely needs a non-obvious normal_balance (Credit, even though the
// account is still type Asset) to actually work as a contra account —
// nudges it automatically instead of leaving it to be discovered the
// hard way (see FinancialReportService::contraAdjustedBalance()).
document.getElementById('add-account-category').addEventListener('change', function () {
    if (this.value === 'Contra-Asset') {
        document.getElementById('add-account-balance').value = 'credit';
    }
});

function openEditAccount(id, code, name, nameAr, type, balance, isSystem, parentId, category) {
    const form = document.getElementById('edit-account-form');
    form.action = '{{ url('app/accounting/accounts') }}/' + id;
    document.getElementById('edit-account-code').value = code;
    document.getElementById('edit-account-name').value = name;
    document.getElementById('edit-account-name-ar').value = nameAr;
    document.getElementById('edit-account-type').value = type;
    document.getElementById('edit-account-type').disabled = isSystem;
    document.getElementById('edit-account-type-hidden').value = type;
    document.getElementById('edit-account-balance').value = balance;
    document.getElementById('edit-account-balance').disabled = isSystem;
    document.getElementById('edit-account-balance-hidden').value = balance;
    document.getElementById('edit-account-system-note').classList.toggle('hidden', !isSystem);
    document.getElementById('edit-account-category').value = category ?? '';
    document.getElementById('edit-account-category').readOnly = isSystem;
    document.getElementById('edit-account-category-system-note').classList.toggle('hidden', !isSystem);
    const parentSelect = document.getElementById('edit-account-parent');
    parentSelect.value = parentId ?? '';
    Array.from(parentSelect.options).forEach((opt) => { opt.disabled = Number(opt.value) === Number(id); });
    document.getElementById('edit-account-modal').showModal();
}
</script>
@endsection
