@extends('layouts.app')

@section('title', $title)

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ $title }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Match each field to the column in your file. Nothing is imported until you confirm.') }}</p>
</div>

<div class="max-w-3xl bg-white rounded-xl border border-slate-100 p-6">
    @if (! empty($mappingErrors))
        <div class="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            <ul class="list-disc ps-4">@foreach ($mappingErrors as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="POST" action="{{ $action }}" class="space-y-3">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        @foreach ($columns as $column)
            @php $current = $selected[$column['key']] ?? ($guess[$column['key']] ?? ''); @endphp
            <div class="grid grid-cols-3 gap-3 items-center">
                <label class="text-sm font-medium text-slate-700">
                    {{ $column['label'] }}@if ($column['required'])<span class="text-red-600"> *</span>@endif
                </label>
                <select name="mapping[{{ $column['key'] }}]" class="col-span-2 rounded-lg border border-slate-200 px-3 py-2 text-sm">
                    <option value="">{{ __('— Not in my file —') }}</option>
                    @foreach ($headers as $index => $header)
                        <option value="{{ $index }}" @selected((string) $current === (string) $index)>{{ $header !== '' ? $header : __('Column :n', ['n' => $index + 1]) }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach

        @if (! empty($sample))
            <div class="pt-4">
                <p class="text-xs font-semibold text-slate-500 mb-2">{{ __('First rows of your file') }}</p>
                <div class="overflow-x-auto rounded-lg border border-slate-100">
                    <table class="min-w-full text-xs">
                        <thead class="bg-slate-50 text-slate-500"><tr>@foreach ($headers as $header)<th class="px-2 py-1.5 text-start font-semibold">{{ $header }}</th>@endforeach</tr></thead>
                        <tbody>@foreach ($sample as $line)<tr class="border-t border-slate-100">@foreach ($headers as $i => $_)<td class="px-2 py-1.5 text-slate-700">{{ $line[$i] ?? '' }}</td>@endforeach</tr>@endforeach</tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="flex items-center gap-3 pt-4">
            <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 font-semibold text-white hover:bg-brand-700">{{ __('Import') }}</button>
            <a href="{{ $backUrl }}" class="text-sm font-semibold text-slate-500 hover:underline">{{ __('Cancel') }}</a>
        </div>
    </form>
</div>
@endsection
