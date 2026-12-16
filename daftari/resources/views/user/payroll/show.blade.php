@extends('layouts.app')

@section('title', __('Payroll run :number', ['number' => $payrollRun->run_number]))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-lg font-semibold text-slate-900">{{ $payrollRun->run_number }}</h1>
        <p class="text-sm text-slate-500">{{ \Carbon\Carbon::create($payrollRun->period_year, $payrollRun->period_month, 1)->translatedFormat('F Y') }} · {{ __('Pay date') }}: {{ $payrollRun->pay_date->format('Y-m-d') }}</p>
    </div>
    <div class="flex gap-2">
        @if ($payrollRun->status === 'draft' && auth()->user()->hasPermission('approvals'))
            <form method="POST" action="{{ route('app.payroll.approve', $payrollRun) }}" data-confirm="{{ __('Approve and post this payroll run to the ledger? Salary components can no longer be edited afterward.') }}">
                @csrf
                <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Approve & post') }}</button>
            </form>
        @endif
        @if ($payrollRun->status === 'approved')
            @if (auth()->user()->hasPermission('approvals'))
                <form method="POST" action="{{ route('app.payroll.mark-paid', $payrollRun) }}" class="flex items-center gap-2">
                    @csrf
                    <select name="bank_account_id" required class="rounded-lg border border-slate-200 text-sm py-2 px-2">
                        <option value="">{{ __('Paid from...') }}</option>
                        @foreach ($bankAccounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">{{ __('Mark as paid') }}</button>
                </form>
            @endif
            <form method="POST" action="{{ route('app.payroll.email-payslips', $payrollRun) }}" data-confirm="{{ __('Email every employee on this run their payslip?') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Email all payslips') }}</button>
            </form>
            <a href="{{ route('app.payroll.wps', $payrollRun) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download WPS file') }}</a>
        @endif
        @if (in_array($payrollRun->status, ['draft', 'approved']))
            <form method="POST" action="{{ route('app.payroll.cancel', $payrollRun) }}" data-confirm="{{ __('Cancel this payroll run?') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-red-200 bg-white px-4 py-2 text-sm font-semibold text-red-600 hover:border-red-300">{{ __('Cancel run') }}</button>
            </form>
        @endif
    </div>
</div>

<div class="grid grid-cols-2 sm:grid-cols-5 gap-4 mb-6">
    <div class="bg-white rounded-xl border border-slate-100 p-4">
        <p class="text-xs font-semibold uppercase text-slate-400">{{ __('Gross') }}</p>
        <p class="mt-1 text-lg font-semibold text-slate-900 tabular-nums">{{ number_format($payrollRun->total_gross, 2) }}</p>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-4">
        <p class="text-xs font-semibold uppercase text-slate-400">{{ __('GOSI (employee)') }}</p>
        <p class="mt-1 text-lg font-semibold text-slate-900 tabular-nums">{{ number_format($payrollRun->total_gosi_employee, 2) }}</p>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-4">
        <p class="text-xs font-semibold uppercase text-slate-400">{{ __('GOSI (employer)') }}</p>
        <p class="mt-1 text-lg font-semibold text-slate-900 tabular-nums">{{ number_format($payrollRun->total_gosi_employer, 2) }}</p>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-4">
        <p class="text-xs font-semibold uppercase text-slate-400">{{ __('Other deductions') }}</p>
        <p class="mt-1 text-lg font-semibold text-slate-900 tabular-nums">{{ number_format($payrollRun->total_other_deductions, 2) }}</p>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-4">
        <p class="text-xs font-semibold uppercase text-slate-400">{{ __('Net pay') }}</p>
        <p class="mt-1 text-lg font-semibold text-brand-700 tabular-nums">{{ number_format($payrollRun->total_net, 2) }}</p>
    </div>
</div>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-4 py-3 font-medium">{{ __('Employee') }}</th>
                <th class="px-4 py-3 font-medium text-end">{{ __('Basic') }}</th>
                <th class="px-4 py-3 font-medium text-end">{{ __('Allowances') }}</th>
                <th class="px-4 py-3 font-medium text-end">{{ __('Gross') }}</th>
                <th class="px-4 py-3 font-medium text-end">{{ __('GOSI') }}</th>
                <th class="px-4 py-3 font-medium text-end">{{ __('Other deductions') }}</th>
                <th class="px-4 py-3 font-medium text-end">{{ __('Net') }}</th>
                <th class="px-4 py-3"></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($payrollRun->items as $item)
                <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                    <td class="px-4 py-3">
                        <p class="font-medium text-slate-800">{{ $item->employee->full_name }}</p>
                        <p class="text-xs text-slate-400">{{ $item->employee->employee_number }}</p>
                    </td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($item->basic_salary, 2) }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($item->housing_allowance + $item->transport_allowance + $item->other_allowance, 2) }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($item->gross_salary, 2) }}@if ((float) $item->overtime_pay > 0)<span class="block text-xs text-emerald-600">+ {{ number_format($item->overtime_pay, 2) }} {{ __('overtime') }}</span>@endif @if ((float) $item->bonus_amount > 0)<span class="block text-xs text-emerald-600">+ {{ number_format($item->bonus_amount, 2) }} {{ __('bonus') }}</span>@endif @if ((float) $item->absence_deduction > 0)<span class="block text-xs text-red-500">- {{ number_format($item->absence_deduction, 2) }} {{ __('absence') }}</span>@endif</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($item->gosi_employee_contribution, 2) }}</td>
                    <td class="px-4 py-3 text-end">
                        @if ($payrollRun->status === 'draft')
                            <form method="POST" action="{{ route('app.payroll.items.update', [$payrollRun, $item]) }}" class="flex items-center justify-end gap-2">
                                @csrf
                                <input type="number" step="0.01" min="0" name="bonus_amount" value="{{ $item->bonus_amount }}" title="{{ __('Bonus / one-off payment') }}" placeholder="{{ __('Bonus') }}" class="w-20 rounded-lg border border-emerald-200 text-sm text-end focus:border-brand-500 focus:ring-brand-500">
                                <input type="text" maxlength="160" name="bonus_note" value="{{ $item->bonus_note }}" placeholder="{{ __('Bonus note') }}" class="w-28 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                                <input type="number" step="0.01" min="0" name="other_deductions" value="{{ $item->other_deductions }}" class="w-24 rounded-lg border border-slate-200 text-sm text-end focus:border-brand-500 focus:ring-brand-500">
                                @if ((float) $item->loan_deduction > 0 || $item->employee->activeLoans()->exists())
                                    <input type="number" step="0.01" min="0" name="loan_deduction" value="{{ $item->loan_deduction }}" title="{{ __('Loan instalment') }}" class="w-20 rounded-lg border border-amber-200 text-sm text-end">
                                @endif
                                <input type="hidden" name="days_worked" value="{{ $item->days_worked }}">
                                <button type="submit" class="text-xs text-brand-700 hover:underline">{{ __('Save') }}</button>
                            </form>
                        @else
                            <span class="tabular-nums">{{ number_format($item->other_deductions, 2) }}@if ((float) $item->loan_deduction > 0) <span class="text-amber-600">+ {{ number_format($item->loan_deduction, 2) }} {{ __('loan') }}</span>@endif</span>
                        @endif
                    </td>
                    <td class="px-4 py-3 text-end font-semibold text-slate-900 tabular-nums">{{ number_format($item->net_salary, 2) }}</td>
                    <td class="px-4 py-3 text-end">
                        @if ($payrollRun->status !== 'draft')
                            <a href="{{ route('app.payroll.items.payslip', [$payrollRun, $item]) }}" class="text-xs text-brand-700 hover:underline">{{ __('Payslip') }}</a>
                            @if ($item->employee->email)
                                <form method="POST" action="{{ route('app.payroll.items.email-payslip', [$payrollRun, $item]) }}" class="inline">@csrf<button type="submit" class="ms-2 text-xs text-brand-700 hover:underline">{{ __('Email') }}</button></form>
                            @endif
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endsection
