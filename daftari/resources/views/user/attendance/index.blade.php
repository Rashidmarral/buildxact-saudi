@extends('layouts.app')

@section('title', __('Attendance & Overtime'))

@section('content')
<div class="space-y-6">
    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Month') }}</label>
            <select name="month" class="mt-1 rounded-lg border border-slate-200">
                @for ($m = 1; $m <= 12; $m++)
                    <option value="{{ $m }}" @selected($m === $month)>{{ \Carbon\Carbon::create(2000, $m, 1)->translatedFormat('F') }}</option>
                @endfor
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Year') }}</label>
            <input type="number" name="year" value="{{ $year }}" min="2000" max="2100" class="mt-1 w-28 rounded-lg border border-slate-200">
        </div>
        <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Show') }}</button>
    </form>

    <p class="text-sm text-slate-500">
        {{ __('Enter each employee\'s unpaid absence days and overtime hours for the month. Payroll deducts unpaid absence at 1/30 of the monthly pay per day and pays overtime at the hourly basic rate × :multiplier (change the multiplier in Settings).', ['multiplier' => rtrim(rtrim(number_format($multiplier, 2), '0'), '.')]) }}
    </p>

    @if ($locked)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">{{ __('Payroll for this month is already approved, so attendance can no longer be changed.') }}</div>
    @endif

    @error('rows')
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $message }}</div>
    @enderror

    <form method="POST" action="{{ route('app.attendance.store') }}" class="bg-white rounded-xl border border-slate-100 overflow-hidden">
        @csrf
        <input type="hidden" name="month" value="{{ $month }}">
        <input type="hidden" name="year" value="{{ $year }}">
        <table class="min-w-full text-sm">
            <thead>
                <tr class="text-xs uppercase text-slate-400 text-start border-b border-slate-100">
                    <th class="px-4 py-3 text-start">{{ __('Employee') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('Unpaid absence (days)') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('Overtime (hours)') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('Notes') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($employees as $employee)
                    @php($entry = $entries->get($employee->id))
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-4 py-2">
                            <p class="font-medium text-slate-800">{{ $employee->full_name }}</p>
                            <p class="text-xs text-slate-400">{{ $employee->employee_number }}</p>
                        </td>
                        <td class="px-4 py-2 text-end"><input type="number" step="0.5" min="0" max="31" name="rows[{{ $employee->id }}][absence_days]" value="{{ $entry ? (float) $entry->absence_days : '' }}" @disabled($locked) class="w-24 rounded-lg border border-slate-200 text-end text-sm"></td>
                        <td class="px-4 py-2 text-end"><input type="number" step="0.25" min="0" max="400" name="rows[{{ $employee->id }}][overtime_hours]" value="{{ $entry ? (float) $entry->overtime_hours : '' }}" @disabled($locked) class="w-24 rounded-lg border border-slate-200 text-end text-sm"></td>
                        <td class="px-4 py-2"><input type="text" maxlength="255" name="rows[{{ $employee->id }}][notes]" value="{{ $entry?->notes }}" @disabled($locked) class="w-full rounded-lg border border-slate-200 text-sm"></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-slate-400">{{ __('There are no active employees.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        @unless ($locked)
            <div class="border-t border-slate-100 p-4">
                <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 font-semibold text-white hover:bg-brand-700">{{ __('Save attendance') }}</button>
            </div>
        @endunless
    </form>
</div>
@endsection
