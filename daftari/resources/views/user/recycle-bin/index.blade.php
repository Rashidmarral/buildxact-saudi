@extends('layouts.app')

@section('title', __('Recycle bin'))

@section('content')
<div class="max-w-5xl">
    <div class="mb-5">
        <h2 class="text-xl font-bold text-slate-900">{{ __('Recycle bin') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Records deleted by mistake. Drafts and voided vouchers can be restored. Anything that had already been posted to the books when it was deleted stays here for reference only.') }}</p>
    </div>

    @if ($errors->any())<div class="mb-4 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">{{ $errors->first() }}</div>@endif

    <div class="mb-4 flex gap-1 overflow-x-auto border-b border-slate-200">
        @foreach ($types as $key => $t)
            <a href="{{ route('app.recycle-bin.index', ['type' => $key]) }}" class="whitespace-nowrap border-b-2 -mb-px px-4 py-2.5 text-sm font-semibold {{ $current === $key ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700' }}">
                {{ $t['label'] }} @if ($counts[$key] > 0)<span class="ms-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">{{ $counts[$key] }}</span>@endif
            </a>
        @endforeach
    </div>

    <div class="bg-white rounded-xl border border-slate-100 overflow-hidden">
        @if ($rows->isEmpty())
            <p class="px-6 py-10 text-center text-sm text-slate-500">{{ __('Nothing here.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60">
                        <th class="py-3 px-5 font-medium text-start">{{ __('Reference') }}</th>
                        <th class="py-3 px-5 font-medium text-start">{{ __('Date') }}</th>
                        <th class="py-3 px-5 font-medium text-start">{{ __('Amount') }}</th>
                        <th class="py-3 px-5 font-medium text-start">{{ __('Status when deleted') }}</th>
                        <th class="py-3 px-5 font-medium text-start">{{ __('Deleted') }}</th>
                        <th class="py-3 px-5"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="border-b border-slate-50 last:border-0">
                            <td class="py-3 px-5 font-medium text-slate-900">{{ $row->{$def['number']} }}</td>
                            <td class="py-3 px-5 text-slate-500">{{ $row->{$def['date']}?->format('Y-m-d') }}</td>
                            <td class="py-3 px-5">{{ \App\Support\Money::format($row->{$def['amount']}) }}</td>
                            <td class="py-3 px-5 text-slate-500">{{ ucfirst(str_replace('_', ' ', (string) $row->status)) }}</td>
                            <td class="py-3 px-5 text-slate-500 whitespace-nowrap">{{ $row->deleted_at->format('Y-m-d H:i') }}</td>
                            <td class="py-3 px-5 text-end">
                                @if (($def['restorable'])($row))
                                    <form method="POST" action="{{ route('app.recycle-bin.restore', [$current, $row->id]) }}" data-confirm="{{ __('Restore this record?') }}">
                                        @csrf
                                        <button type="submit" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-brand-700 hover:border-brand-300">{{ __('Restore') }}</button>
                                    </form>
                                @else
                                    <span class="text-xs text-slate-400">{{ __('Cannot restore') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    <div class="mt-4">{{ $rows->links() }}</div>
</div>
@endsection
