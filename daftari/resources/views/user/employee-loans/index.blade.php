@extends('layouts.app')

@section('title', __('Employee Loans'))

@section('content')
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
<p class="text-sm text-slate-500 mb-6">{{ __('Lend an employee money and recover it in monthly instalments withheld automatically from their pay on each payroll run.') }}</p>

<form method="POST" action="{{ route('app.employee-loans.store') }}" class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-3 gap-3 mb-6 items-end">@csrf
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Employee') }}</label><select name="employee_id" required class="mt-1 w-full rounded-lg border border-slate-200">@foreach ($employees as $e)<option value="{{ $e->id }}" @selected(old('employee_id') == $e->id)>{{ $e->full_name }}</option>@endforeach</select></div>
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Paid from') }}</label><select name="bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200">@foreach ($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select></div>
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Date') }}</label><input type="date" name="issued_on" value="{{ old('issued_on', now()->toDateString()) }}" required class="mt-1 w-full rounded-lg border border-slate-200"></div>
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Loan amount') }}</label><input type="number" step="0.01" min="1" name="principal" value="{{ old('principal') }}" required class="mt-1 w-full rounded-lg border border-slate-200"></div>
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Monthly instalment') }}</label><input type="number" step="0.01" min="0.01" name="instalment" value="{{ old('instalment') }}" required class="mt-1 w-full rounded-lg border border-slate-200"></div>
    <div><input name="notes" maxlength="500" placeholder="{{ __('Notes (optional)') }}" value="{{ old('notes') }}" class="w-full rounded-lg border border-slate-200 mb-2"><button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Issue loan') }}</button></div>
</form>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($loans->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No loans yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100"><th class="px-4 py-3 font-medium">{{ __('Loan') }}</th><th class="px-4 py-3 font-medium">{{ __('Employee') }}</th><th class="px-4 py-3 font-medium">{{ __('Date') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Amount') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Instalment') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Repaid') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Remaining') }}</th><th class="px-4 py-3 font-medium">{{ __('Status') }}</th><th></th></tr></thead>
            <tbody>
            @foreach ($loans as $l)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-4 py-3 font-medium">{{ $l->loan_number }}</td><td class="px-4 py-3">{{ $l->employee->full_name }}</td><td class="px-4 py-3">{{ $l->issued_on->format('Y-m-d') }}</td>
                    <td class="px-4 py-3 text-right">{{ \App\Support\Money::format($l->principal) }}</td><td class="px-4 py-3 text-right">{{ \App\Support\Money::format($l->instalment) }}</td>
                    <td class="px-4 py-3 text-right">{{ \App\Support\Money::format($l->repaid()) }}</td><td class="px-4 py-3 text-right font-medium">{{ \App\Support\Money::format($l->remaining()) }}</td>
                    <td class="px-4 py-3">{{ __(ucfirst($l->status)) }}</td>
                    <td class="px-4 py-3">@if ($l->status === 'active' && $l->repayments_count === 0)<form method="POST" action="{{ route('app.employee-loans.cancel', $l) }}" data-confirm="{{ __('Cancel this loan and reverse the payout?') }}">@csrf<button class="text-xs text-red-600">{{ __('Cancel') }}</button></form>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
