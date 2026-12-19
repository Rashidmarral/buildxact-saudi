@php
    $svRoute = request()->route()?->getName();
    $svQuery = collect(request()->query())->except(\App\Models\SavedView::IGNORED_PARAMS)->filter(fn ($v) => is_scalar($v) ? (string) $v !== '' : ! empty($v))->all();
    $svViews = $svRoute && auth()->check()
        ? \App\Models\SavedView::where('user_id', auth()->id())->where('route_name', $svRoute)->orderBy('name')->get()
        : collect();
@endphp
@if ($svRoute && ($svViews->isNotEmpty() || $svQuery))
    <div class="mb-4 flex flex-wrap items-center gap-2 text-sm" x-data="{ saving: false }">
        <span class="text-slate-400">{{ __('Saved views') }}:</span>
        @foreach ($svViews as $sv)
            <span class="inline-flex items-center rounded-full border {{ $sv->query == $svQuery ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-slate-200 bg-white text-slate-600' }}">
                <a href="{{ $sv->url() }}" class="ps-3 pe-2 py-1 font-medium hover:underline">{{ $sv->name }}</a>
                <form method="POST" action="{{ route('app.saved-views.destroy', $sv) }}" data-confirm="{{ __('Delete this saved view?') }}">
                    @csrf @method('DELETE')
                    <button type="submit" class="pe-2 py-1 text-slate-400 hover:text-red-600" aria-label="{{ __('Delete') }}">&times;</button>
                </form>
            </span>
        @endforeach
        @if ($svQuery)
            <button type="button" x-show="!saving" @click="saving = true" class="rounded-full border border-dashed border-slate-300 px-3 py-1 text-slate-500 hover:border-brand-400 hover:text-brand-700">+ {{ __('Save current filters') }}</button>
            <form x-show="saving" x-cloak method="POST" action="{{ route('app.saved-views.store') }}" class="inline-flex items-center gap-2">
                @csrf
                <input type="hidden" name="route_name" value="{{ $svRoute }}">
                @foreach ($svQuery as $k => $v)
                    @if (is_scalar($v))
                        <input type="hidden" name="query[{{ $k }}]" value="{{ $v }}">
                    @endif
                @endforeach
                <input type="text" name="name" required maxlength="80" placeholder="{{ __('View name') }}" class="rounded-lg border border-slate-200 px-3 py-1 text-sm focus:border-brand-500 focus:ring-brand-500">
                <button type="submit" class="rounded-lg bg-brand-600 px-3 py-1 text-xs font-semibold text-white hover:bg-brand-700">{{ __('Save') }}</button>
                <button type="button" @click="saving = false" class="text-xs text-slate-400 hover:text-slate-600">{{ __('Cancel') }}</button>
            </form>
        @endif
    </div>
@endif
