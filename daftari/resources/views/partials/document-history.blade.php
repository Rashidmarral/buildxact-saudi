@php
    $historyRows = \App\Models\AuditLog::forCompany((int) auth()->user()->company_id)
        ->where('subject_type', $model->getMorphClass())
        ->where('subject_id', $model->getKey())
        ->with('admin:id,name')
        ->orderByDesc('created_at')->orderByDesc('id')
        ->limit(50)->get();
@endphp
@if ($historyRows->isNotEmpty())
    <details class="mt-4 rounded-2xl border border-slate-200/70 bg-white p-4 shadow-sm">
        <summary class="cursor-pointer text-sm font-semibold text-slate-700">{{ __('History') }} <span class="font-normal text-slate-400">({{ $historyRows->count() }})</span></summary>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
            @foreach ($historyRows as $row)
                <li class="flex flex-wrap items-baseline justify-between gap-2 py-2">
                    <span class="text-slate-700">{{ $row->description ?: $row->action }}</span>
                    <span class="text-xs text-slate-400">{{ $row->admin?->name ?? __('System') }} · {{ $row->created_at?->format('Y-m-d H:i') }}</span>
                </li>
            @endforeach
        </ul>
    </details>
@endif
