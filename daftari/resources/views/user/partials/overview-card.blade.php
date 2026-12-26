<div class="rounded-2xl border border-slate-200/70 bg-white p-4 shadow-sm">
    <p class="text-xs font-semibold uppercase text-slate-500">{{ $label }}</p>
    <p class="mt-1 text-xl font-semibold {{ $tone ?? 'text-slate-900' }}">{{ $value }}</p>
    @isset($hint)<p class="mt-0.5 text-xs text-slate-400">{{ $hint }}</p>@endisset
</div>
