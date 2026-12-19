@php
    $__tags = \App\Models\Tag::forRecord($model);
    $__type = \App\Models\Tag::typeOf($model);
    $__colors = ['slate' => 'bg-slate-100 text-slate-700', 'emerald' => 'bg-emerald-100 text-emerald-700', 'sky' => 'bg-sky-100 text-sky-700', 'amber' => 'bg-amber-100 text-amber-700', 'rose' => 'bg-rose-100 text-rose-700', 'violet' => 'bg-violet-100 text-violet-700'];
@endphp
<div class="flex flex-wrap items-center gap-2">
    @foreach ($__tags as $t)
        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $__colors[$t->color] ?? $__colors['slate'] }}">{{ $t->name }}</span>
    @endforeach
    <form method="POST" action="{{ route('app.tags.sync', [$__type, $model->getKey()]) }}" class="flex items-center gap-2">
        @csrf
        <input type="text" name="tags" value="{{ $__tags->pluck('name')->implode(', ') }}" placeholder="{{ __('Tags, comma separated') }}" class="w-56 rounded-lg border border-slate-200 text-xs focus:border-brand-500 focus:ring-brand-500">
        <button class="rounded-lg border border-slate-200 bg-white px-3 py-1 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Save tags') }}</button>
    </form>
</div>
