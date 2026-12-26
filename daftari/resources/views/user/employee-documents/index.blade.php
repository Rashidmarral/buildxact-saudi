@extends('layouts.app')

@section('title', __('Document expiry'))

@section('content')
<div class="mb-6 flex flex-wrap items-center justify-between gap-3">
    <p class="text-sm text-slate-500">{{ __('Active employees whose iqama, passport, work permit, health card, licence or contract has expired or is about to.') }}</p>
    <div class="flex items-center gap-1 text-sm">
        @foreach ($windows as $w)
            <a href="{{ route('app.employee-documents.index', ['days' => $w]) }}" class="rounded-lg px-3 py-1.5 font-semibold {{ $days === $w ? 'bg-brand-600 text-white' : 'border border-slate-200 text-slate-600 hover:border-slate-300' }}">{{ trans_choice(':count day|:count days', $w, ['count' => $w]) }}</a>
        @endforeach
    </div>
</div>

<div class="rounded-xl border border-slate-100 bg-white">
    @if (empty($rows))
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('Nothing expires in this window.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-6 py-3 text-start font-medium">{{ __('Employee') }}</th>
                <th class="px-6 py-3 text-start font-medium">{{ __('Document') }}</th>
                <th class="px-6 py-3 text-start font-medium">{{ __('Expires') }}</th>
                <th class="px-6 py-3 text-start font-medium">{{ __('Status') }}</th>
                <th class="px-6 py-3"></th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-6 py-3">{{ $r['employee']->full_name }}</td>
                    <td class="px-6 py-3">{{ $r['document'] }}</td>
                    <td class="px-6 py-3 tabular-nums">{{ $r['date']->format('Y-m-d') }}</td>
                    <td class="px-6 py-3">
                        @if ($r['days_left'] < 0)
                            <span class="rounded-full bg-red-50 px-2 py-0.5 text-xs font-semibold text-red-700">{{ __('Expired :n days ago', ['n' => abs($r['days_left'])]) }}</span>
                        @else
                            <span class="rounded-full {{ $r['days_left'] <= 30 ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-600' }} px-2 py-0.5 text-xs font-semibold">{{ __('In :n days', ['n' => $r['days_left']]) }}</span>
                        @endif
                    </td>
                    <td class="px-6 py-3 text-end"><a href="{{ route('app.employees.edit', $r['employee']) }}" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('Update') }}</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
