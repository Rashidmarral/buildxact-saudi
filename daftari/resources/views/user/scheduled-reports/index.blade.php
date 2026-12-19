@extends('layouts.app')

@section('title', __('Scheduled reports'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Scheduled reports') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Have a report emailed to you and your team every week or month, with the figures attached as a CSV. Income statements cover the week or month that just ended; the others are as of the send day.') }}</p>
</div>

<form method="POST" action="{{ route('app.scheduled-reports.store') }}" x-data="{ frequency: '{{ old('frequency', 'monthly') }}' }" class="mb-6 grid gap-4 rounded-xl border border-slate-100 bg-white p-5 sm:grid-cols-4">
    @csrf
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Report') }}</label>
        <select name="report" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            @foreach (\App\Models\ScheduledReport::REPORTS as $key => $label)
                <option value="{{ $key }}" @selected(old('report') === $key)>{{ __($label) }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('How often') }}</label>
        <select name="frequency" x-model="frequency" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            <option value="monthly">{{ __('Every month') }}</option>
            <option value="weekly">{{ __('Every week') }}</option>
        </select>
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700" x-text="frequency === 'weekly' ? '{{ __('On weekday') }}' : '{{ __('On day of month (1-28)') }}'"></label>
        <select name="send_day" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            <template x-if="frequency === 'weekly'">
                <optgroup label="{{ __('Weekday') }}">
                    @foreach ([1 => __('Monday'), 2 => __('Tuesday'), 3 => __('Wednesday'), 4 => __('Thursday'), 5 => __('Friday'), 6 => __('Saturday'), 7 => __('Sunday')] as $n => $name)
                        <option value="{{ $n }}">{{ $name }}</option>
                    @endforeach
                </optgroup>
            </template>
            <template x-if="frequency === 'monthly'">
                <optgroup label="{{ __('Day of month') }}">
                    @for ($d = 1; $d <= 28; $d++)<option value="{{ $d }}" @selected($d === 1)>{{ $d }}</option>@endfor
                </optgroup>
            </template>
        </select>
        @error('send_day')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Send to (up to :n emails)', ['n' => \App\Models\ScheduledReport::MAX_RECIPIENTS]) }}</label>
        <input type="text" name="recipients" value="{{ old('recipients') }}" required placeholder="owner@example.com, cfo@example.com" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        @error('recipients')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
    </div>
    <div class="sm:col-span-4"><button class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Schedule report') }}</button></div>
</form>

<div class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
    <table class="w-full text-sm">
        <thead><tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60">
            <th class="py-3 px-4 text-start font-medium">{{ __('Report') }}</th>
            <th class="py-3 px-4 text-start font-medium">{{ __('When') }}</th>
            <th class="py-3 px-4 text-start font-medium">{{ __('Recipients') }}</th>
            <th class="py-3 px-4 text-start font-medium">{{ __('Last sent') }}</th>
            <th class="py-3 px-4 text-start font-medium">{{ __('Status') }}</th>
            <th class="py-3 px-4"></th>
        </tr></thead>
        <tbody>
        @forelse ($schedules as $s)
            <tr class="border-b border-slate-50">
                <td class="py-3 px-4 font-medium">{{ __(\App\Models\ScheduledReport::REPORTS[$s->report] ?? $s->report) }}</td>
                <td class="py-3 px-4">{{ $s->frequency === 'weekly' ? __('Every :day', ['day' => [1 => __('Monday'), 2 => __('Tuesday'), 3 => __('Wednesday'), 4 => __('Thursday'), 5 => __('Friday'), 6 => __('Saturday'), 7 => __('Sunday')][$s->send_day] ?? $s->send_day]) : __('Day :d of each month', ['d' => $s->send_day]) }}</td>
                <td class="py-3 px-4">{{ $s->recipients }}</td>
                <td class="py-3 px-4">{{ $s->last_sent_at?->format('Y-m-d') ?? '—' }}</td>
                <td class="py-3 px-4">{{ $s->is_active ? __('Active') : __('Paused') }}</td>
                <td class="py-3 px-4 text-end whitespace-nowrap">
                    <form method="POST" action="{{ route('app.scheduled-reports.send-now', $s) }}" class="inline" data-confirm="{{ __('Send this report now to :list?', ['list' => $s->recipients]) }}">@csrf<button class="text-xs font-semibold text-brand-700 hover:underline">{{ __('Send now') }}</button></form>
                    <form method="POST" action="{{ route('app.scheduled-reports.toggle', $s) }}" class="inline ms-3">@csrf<button class="text-xs font-semibold text-slate-600 hover:underline">{{ $s->is_active ? __('Pause') : __('Resume') }}</button></form>
                    <form method="POST" action="{{ route('app.scheduled-reports.destroy', $s) }}" class="inline ms-3" data-confirm="{{ __('Delete this schedule?') }}">@csrf @method('DELETE')<button class="text-xs font-semibold text-red-600 hover:underline">{{ __('Delete') }}</button></form>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="py-10 text-center text-slate-400">{{ __('No scheduled reports yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
