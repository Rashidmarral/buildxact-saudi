{{-- Shortcut config + help overlay for resources/js/shortcuts.js. Only what this user can reach. --}}
@php $qa = $quickActions ?? ["create" => [], "go" => []]; @endphp
<script type="application/json" id="quick-actions">@json($qa)</script>
<style>#shortcut-help:not(.hidden){display:flex}</style>
<div id="shortcut-pending" class="fixed bottom-4 start-4 z-[60] hidden rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white shadow-lg print:hidden" dir="ltr"></div>
<div id="shortcut-help" class="fixed inset-0 z-[70] hidden items-center justify-center bg-slate-900/50 p-4 print:hidden" onclick="if(event.target===this)this.classList.add('hidden')">
    <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl" role="dialog" aria-label="{{ __('Keyboard shortcuts') }}">
        <div class="mb-4 flex items-center justify-between">
            <h2 class="text-base font-semibold text-slate-900">{{ __('Keyboard shortcuts') }}</h2>
            <button type="button" aria-label="{{ __('Close') }}" class="rounded p-1 text-slate-400 hover:text-slate-600" onclick="document.getElementById('shortcut-help').classList.add('hidden')">✕</button>
        </div>
        <div class="grid gap-6 sm:grid-cols-2 text-sm">
            <div>
                <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400">{{ __('General') }}</p>
                <ul class="space-y-1.5 text-slate-600">
                    <li class="flex justify-between"><span>{{ __('Search') }}</span><kbd class="rounded border border-slate-200 px-1.5 text-xs">/</kbd></li>
                    <li class="flex justify-between"><span>{{ __('This list') }}</span><kbd class="rounded border border-slate-200 px-1.5 text-xs">?</kbd></li>
                    <li class="flex justify-between"><span>{{ __('Close') }}</span><kbd class="rounded border border-slate-200 px-1.5 text-xs">Esc</kbd></li>
                </ul>
            </div>
            @if (! empty($qa['create']))
                <div>
                    <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400">{{ __('Create (press N, then…)') }}</p>
                    <ul class="space-y-1.5 text-slate-600">@foreach ($qa['create'] as $a)<li class="flex justify-between gap-3"><span>{{ $a['label'] }}</span><kbd class="rounded border border-slate-200 px-1.5 text-xs" dir="ltr">N {{ strtoupper($a['key']) }}</kbd></li>@endforeach</ul>
                </div>
            @endif
            @if (! empty($qa['go']))
                <div>
                    <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400">{{ __('Go to (press G, then…)') }}</p>
                    <ul class="space-y-1.5 text-slate-600">@foreach ($qa['go'] as $a)<li class="flex justify-between gap-3"><span>{{ $a['label'] }}</span><kbd class="rounded border border-slate-200 px-1.5 text-xs" dir="ltr">G {{ strtoupper($a['key']) }}</kbd></li>@endforeach</ul>
                </div>
            @endif
        </div>
        <p class="mt-5 text-xs text-slate-400">{{ __('Shortcuts are off while you are typing in a field.') }}</p>
    </div>
</div>
