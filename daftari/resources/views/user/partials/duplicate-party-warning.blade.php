@php($dupes = session('duplicate_matches'))
@if (! empty($dupes))
    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
        <p class="font-semibold">{{ __('This looks like someone already on file:') }}</p>
        <ul class="mt-2 space-y-1">
            @foreach ($dupes as $d)
                <li>
                    <a href="{{ route($routeName, $d['id']) }}" target="_blank" class="font-medium underline">{{ $d['name'] }}</a>
                    @if ($d['code']) <span class="text-amber-700">({{ $d['code'] }})</span> @endif
                    — {{ $d['reason'] }}
                </li>
            @endforeach
        </ul>
        <label class="mt-3 flex items-center gap-2 font-medium">
            <input type="checkbox" name="confirm_duplicate" value="1" class="rounded border-amber-300 text-brand-600 focus:ring-brand-500">
            {{ __('It is a different one — save anyway') }}
        </label>
    </div>
@endif
