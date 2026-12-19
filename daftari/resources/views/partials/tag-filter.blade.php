@php($__all = \App\Models\Tag::orderBy('name')->get())
@if ($__all->isNotEmpty())
    <select name="tag" onchange="this.form.submit()" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        <option value="">{{ __('All tags') }}</option>
        @foreach ($__all as $t)
            <option value="{{ $t->id }}" @selected((string) request('tag') === (string) $t->id)>{{ $t->name }}</option>
        @endforeach
    </select>
@endif
