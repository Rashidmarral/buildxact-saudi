@extends('layouts.app')

@section('title', __('Expenses'))

@section('content')
@include('user.partials.saved-views')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <p class="text-sm text-slate-500">{{ __('Track vendor purchases and recoverable VAT.') }}</p>
    <a href="{{ route('app.expenses.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New expense') }}</a>
</div>

<div class="bg-white rounded-xl border border-slate-100 mb-6 p-5 flex items-center justify-between">
    <div>
        <h2 class="font-semibold text-slate-900 text-sm">{{ __('Categories') }}</h2>
        <p class="text-xs text-slate-400 mt-1">{{ __('Manage categories, codes and which GL account they post to.') }}</p>
    </div>
    <a href="{{ route('app.expense-categories.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-brand-300">{{ __('Manage expense categories') }}</a>
</div>

<div x-data="bulkSelect()">
<form id="bulk-expenses-recode" method="POST" action="{{ route('app.expenses.bulk-recode') }}">
    @csrf
    <template x-for="id in selected" :key="id">
        <input type="hidden" name="ids[]" :value="id">
    </template>

    <div x-show="selected.length > 0" x-cloak class="mb-3 flex flex-wrap items-center gap-3 rounded-lg border border-brand-200 bg-brand-50 px-4 py-2 text-sm">
        <span class="font-medium text-brand-800" x-text="selected.length + ' {{ __('selected') }}'"></span>
        <span class="text-brand-400">{{ __('Recode to:') }}</span>
        <select name="account_id" class="rounded-lg border-slate-200 text-xs">
            <option value="">{{ __('Keep financial account') }}</option>
            @foreach ($glAccounts as $account)
                <option value="{{ $account->id }}">{{ $account->label() }}</option>
            @endforeach
        </select>
        <select name="expense_category_id" class="rounded-lg border-slate-200 text-xs">
            <option value="">{{ __('Keep category') }}</option>
            @foreach ($categories as $category)
                <option value="{{ $category->id }}">{{ $category->name }}</option>
            @endforeach
        </select>
        <button type="submit" class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
    </div>
</form>

<x-list-toolbar :server-search="true">
<div class="bg-white rounded-xl border border-slate-100">
    @if ($expenses->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No expenses recorded yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="w-10 px-6 py-3"><input type="checkbox" :checked="allChecked" @change="toggleAll($event.target.checked)"></th>
                    <th class="px-6 py-3 font-medium">{{ __('No.') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Date') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Expense account') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Financial account') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Gross amount') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('VAT') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Status') }}</th>
                    <th class="px-6 py-3"></th>
                </tr>
            </thead>
            <tbody x-ref="rows">
                @foreach ($expenses as $expense)
                    <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50" data-row-id="{{ $expense->id }}">
                        <td class="px-6 py-3"><input type="checkbox" :checked="selected.includes('{{ $expense->id }}')" @change="toggleOne('{{ $expense->id }}', $event.target.checked)"></td>
                        <td class="px-6 py-3 font-medium text-slate-700">{{ $expense->expense_number ?? '—' }}</td>
                        <td class="px-6 py-3">{{ $expense->expense_date->format('Y-m-d') }}</td>
                        <td class="px-6 py-3">{{ $expense->account?->label() ?? $expense->category?->name ?? '—' }}</td>
                        <td class="px-6 py-3">
                            @if ($expense->paid_by_owner)
                                <span class="inline-flex rounded-full bg-violet-50 px-2 py-0.5 text-xs text-violet-700">{{ __('Owed to owner') }}</span>
                            @elseif ($expense->employee)
                                <span class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700">{{ __(':employee\'s custody', ['employee' => $expense->employee->full_name]) }}</span>
                            @else
                                {{ $expense->bankAccount?->name ?? __('Unpaid (payable)') }}
                            @endif
                        </td>
                        <td class="px-6 py-3">{{ \App\Support\Money::format($expense->gross_amount ?? ($expense->amount + $expense->vat_amount)) }}</td>
                        <td class="px-6 py-3">{{ \App\Support\Money::format($expense->vat_amount) }}</td>
                        <td class="px-6 py-3">
                            @php
                                $statusColors = ['pending_approval' => 'bg-amber-50 text-amber-700', 'approved' => 'bg-emerald-50 text-emerald-700', 'rejected' => 'bg-red-50 text-red-600'];
                                $statusLabels = ['pending_approval' => __('Pending approval'), 'approved' => __('Approved'), 'rejected' => __('Rejected')];
                            @endphp
                            <span class="inline-block rounded-full px-2.5 py-1 text-xs font-medium {{ $statusColors[$expense->status] ?? 'bg-slate-100 text-slate-600' }}" @if($expense->status === 'rejected' && $expense->rejection_reason) title="{{ $expense->rejection_reason }}" @endif>
                                {{ $statusLabels[$expense->status] ?? $expense->status }}
                            </span>
                        </td>
                        <td class="px-6 py-3">
                            <x-row-actions>
                                @if ($expense->status === 'pending_approval' && auth()->user()->hasPermission('approvals'))
                                    <form method="POST" action="{{ route('app.expenses.approve', $expense) }}">
                                        @csrf
                                        <x-icon-button menu type="submit" icon="check-circle" color="emerald" title="{{ __('Approve') }}" />
                                    </form>
                                    <form method="POST" action="{{ route('app.expenses.reject', $expense) }}" data-confirm="{{ __('Reject this expense?') }}">
                                        @csrf
                                        <x-icon-button menu type="submit" icon="x-circle" color="red" title="{{ __('Reject') }}" />
                                    </form>
                                @endif
                                <x-icon-button menu href="{{ route('app.expenses.pdf', $expense) }}" target="_blank" icon="printer" title="{{ __('Print voucher') }}" />
                                <x-icon-button menu href="{{ route('app.expenses.create', ['duplicate' => $expense->id]) }}" icon="clipboard" title="{{ __('Duplicate') }}" />
                                <x-icon-button menu href="{{ route('app.expenses.edit', $expense) }}" icon="pencil" title="{{ __('Edit') }}" />
                                <form method="POST" action="{{ route('app.expenses.destroy', $expense) }}" data-confirm="{{ __('Delete this expense?') }}">
                                    @csrf @method('DELETE')
                                    <x-icon-button menu type="submit" icon="trash" color="red" title="{{ __('Delete') }}" />
                                </form>
                            </x-row-actions>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
</x-list-toolbar>
</div>

<div class="mt-4">@include('partials.pagination', ['paginator' => $expenses])</div>
@endsection
