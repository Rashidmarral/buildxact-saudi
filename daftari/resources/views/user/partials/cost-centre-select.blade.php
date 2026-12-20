{{-- Optional cost-centre dropdown. Expects: $selected (id|null); optional: $split (int), $required (bool), $caps (bool: small uppercase label, as on the expense-style forms). --}}
@php
    $__centres = \App\Support\CostCentreChoice::available(auth()->user()?->company);
    $__split = (int) ($split ?? 0);
    $__required = (bool) ($required ?? false);
@endphp
@if ($__centres->isNotEmpty())
    <div>
        <label class="block {{ ($caps ?? false) ? 'text-xs font-semibold uppercase text-slate-500' : 'text-sm font-medium text-slate-700' }}">{{ $__required ? __('Cost centre') : __('Cost centre (optional)') }}</label>
        @if ($__split > 0)
            <p class="mt-1 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ __('Split across :n cost centres — change the split on the Cost Centres page.', ['n' => $__split]) }}</p>
        @else
            <select name="cost_center_id" @required($__required) class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('None') }}</option>
                @foreach ($__centres as $__cc)
                    <option value="{{ $__cc->id }}" @selected((string) old('cost_center_id', $selected ?? '') === (string) $__cc->id)>{{ $__cc->code ? $__cc->code.' - ' : '' }}{{ $__cc->name }}</option>
                @endforeach
            </select>
            @error('cost_center_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        @endif
    </div>
@endif
