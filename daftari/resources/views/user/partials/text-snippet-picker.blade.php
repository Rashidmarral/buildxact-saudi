@php($__snippets = \App\Models\TextSnippet::orderBy('title')->get())
@if ($__snippets->isNotEmpty())
    <div class="mb-1 flex items-center justify-end gap-2 text-xs text-slate-500">
        <label for="pv-snippet-picker">{{ __('Insert saved text') }}</label>
        <select id="pv-snippet-picker" class="rounded-lg border border-slate-200 bg-white py-1 text-xs focus:border-brand-500 focus:ring-brand-500"
                onchange="var t=document.getElementById('pv-notes');if(this.value!==''&&t){t.value=t.value.trim()===''?this.value:t.value.replace(/\s+$/,'')+'\n'+this.value;}this.selectedIndex=0;">
            <option value="">{{ __('Choose…') }}</option>
            @foreach ($__snippets as $__s)
                <option value="{{ $__s->body }}">{{ $__s->title }}</option>
            @endforeach
        </select>
    </div>
@endif
