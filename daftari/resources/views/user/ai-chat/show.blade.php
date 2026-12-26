@extends('layouts.app')

@section('title', __('AI Chat Assistant'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $conversation->title ?? __('New conversation') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Read-only — this assistant can only look things up, it cannot change your books.') }}</p>
    </div>
    <a href="{{ route('app.ai-chat.index') }}" class="text-sm text-brand-700 hover:underline">{{ __('Back to conversations') }}</a>
</div>

@if (! $configured)
    <div class="mb-6 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">
        {{ __('The AI assistant is not set up for this account yet.') }}
    </div>
@endif

<div class="bg-white rounded-xl border border-slate-100 flex flex-col h-[60vh]">
    <div id="chat-messages" class="flex-1 overflow-y-auto p-5 space-y-4">
        @foreach ($messages as $message)
            <div class="flex {{ $message->role === 'user' ? 'justify-end' : 'justify-start' }}">
                <div class="max-w-[75%] rounded-xl px-4 py-2.5 text-sm whitespace-pre-wrap {{ $message->role === 'user' ? 'bg-brand-700 text-white' : 'bg-slate-100 text-slate-800' }}">{{ $message->content }}</div>
            </div>
        @endforeach
    </div>
    <form id="chat-form" class="border-t border-slate-100 p-4 flex gap-3">
        @csrf
        <input type="text" name="message" maxlength="4000" placeholder="{{ __('Ask a question about your books…') }}"
            class="flex-1 rounded-lg border border-slate-200 px-4 py-2 text-sm focus:border-brand-500 focus:outline-none"
            @disabled(! $configured) required>
        <button type="submit" class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800 disabled:opacity-50" @disabled(! $configured)>{{ __('Send') }}</button>
    </form>
</div>

<script>
(function () {
    const form = document.getElementById('chat-form');
    const list = document.getElementById('chat-messages');
    const url = @json(route('app.ai-chat.messages.store', $conversation));

    function appendMessage(role, content) {
        const row = document.createElement('div');
        row.className = 'flex ' + (role === 'user' ? 'justify-end' : 'justify-start');
        const bubble = document.createElement('div');
        bubble.className = 'max-w-[75%] rounded-xl px-4 py-2.5 text-sm whitespace-pre-wrap ' + (role === 'user' ? 'bg-brand-700 text-white' : 'bg-slate-100 text-slate-800');
        bubble.textContent = content;
        row.appendChild(bubble);
        list.appendChild(row);
        list.scrollTop = list.scrollHeight;
    }

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const input = form.elements.message;
        const text = input.value.trim();
        if (!text) return;

        appendMessage('user', text);
        input.value = '';
        input.disabled = true;

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': form.querySelector('input[name=_token]').value,
                    Accept: 'application/json',
                },
                body: JSON.stringify({ message: text }),
            });
            const data = await response.json();
            const last = data.messages[data.messages.length - 1];
            if (last && last.role === 'assistant') {
                appendMessage('assistant', last.content);
            }
        } catch (err) {
            appendMessage('assistant', @json(__('Something went wrong sending that message.')));
        } finally {
            input.disabled = false;
            input.focus();
        }
    });
})();
</script>
@endsection
