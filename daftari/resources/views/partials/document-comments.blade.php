{{-- Internal notes thread. Expects $model (the document). Never printed or sent to the client. --}}
@php
    $notesType = \App\Models\DocumentComment::keyFor($model);
    $notes = $notesType ? \App\Models\DocumentComment::forDocument($model) : collect();
@endphp
@if ($notesType)
<div id="internal-notes" class="mt-8 rounded-xl border border-slate-100 bg-white p-6 print:hidden">
    <h3 class="font-semibold text-slate-900">{{ __('Internal notes') }}</h3>
    <p class="text-xs text-slate-400 mb-4">{{ __('Visible to your team only — never printed or sent to the customer or supplier.') }}</p>

    @forelse ($notes as $note)
        <div class="border-b border-slate-50 py-3 last:border-0">
            <div class="flex items-start justify-between gap-3">
                <p class="text-xs text-slate-400"><span class="font-medium text-slate-600">{{ $note->user?->name ?? __('Deleted user') }}</span> · {{ $note->created_at->diffForHumans() }}</p>
                @if ($note->user_id === auth()->id() || auth()->user()->isOwner())
                    <form method="POST" action="{{ route('app.document-comments.destroy', $note) }}" data-confirm="{{ __('Delete this note?') }}">
                        @csrf @method('DELETE')
                        <button class="text-xs text-slate-400 hover:text-red-600">{{ __('Delete') }}</button>
                    </form>
                @endif
            </div>
            <p class="mt-1 whitespace-pre-line text-sm text-slate-700">{{ $note->body }}</p>
        </div>
    @empty
        <p class="text-sm text-slate-400">{{ __('No notes yet.') }}</p>
    @endforelse

    <form method="POST" action="{{ route('app.document-comments.store') }}" class="mt-4">
        @csrf
        <input type="hidden" name="type" value="{{ $notesType }}">
        <input type="hidden" name="id" value="{{ $model->getKey() }}">
        @php($mentionable = \App\Models\DocumentComment::mentionable($notesType, (int) auth()->user()->company_id)->reject(fn ($u) => $u->id === auth()->id()))
        <textarea id="note-body" name="body" rows="2" maxlength="2000" required placeholder="{{ __('Add a note for your team…') }}" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></textarea>
        @error('body')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        <div class="mt-2 flex flex-wrap items-center gap-2">
        <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Add note') }}</button>
        @if ($mentionable->isNotEmpty())
            <select onchange="if (this.value) { const t = document.getElementById('note-body'); t.value += (t.value && !t.value.endsWith(' ') ? ' ' : '') + '@' + this.value + ' '; t.focus(); this.value = ''; }" class="rounded-lg border border-slate-200 text-xs text-slate-600">
                <option value="">{{ __('Mention a teammate…') }}</option>
                @foreach ($mentionable as $u)
                    <option value="{{ $u->name }}">{{ $u->name }}</option>
                @endforeach
            </select>
        @endif
        </div>
    </form>
</div>
@endif
