@php
    $emailClient = $document->client;
    $emailClient?->loadMissing('contacts');
    $emailAddresses = $emailClient ? \App\Support\EmailRecipients::clientAddresses($emailClient) : [];
@endphp
@if (count($emailAddresses) > 0)
    <div x-data="{ open: false }" class="relative">
        <button type="button" @click="open = ! open" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Email to…') }}</button>
        <form x-show="open" x-cloak @click.outside="open = false" method="POST" action="{{ $action }}" class="absolute z-30 mt-2 w-80 rounded-xl border border-slate-200 bg-white p-4 shadow-xl">
            @csrf
            <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Send to') }}</p>
            <div class="mt-2 space-y-1">
                @foreach ($emailAddresses as $i => $address)
                    <label class="flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="recipients[]" value="{{ $address }}" @checked($i === 0)>
                        <span class="break-all">{{ $address }}</span>
                    </label>
                @endforeach
            </div>
            <label class="mt-3 block text-xs font-semibold uppercase text-slate-500">{{ __('Copy (CC)') }}</label>
            <input type="text" name="cc" placeholder="{{ __('Separate addresses with commas') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            <label class="mt-3 block text-xs font-semibold uppercase text-slate-500">{{ __('Personal note') }}</label>
            <textarea name="note" rows="3" maxlength="1000" class="mt-1 w-full rounded-lg border border-slate-200 text-sm"></textarea>
            <div class="mt-3 flex justify-end gap-2">
                <button type="button" @click="open = false" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs text-slate-600">{{ __('Cancel') }}</button>
                <button type="submit" class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white">{{ __('Send') }}</button>
            </div>
        </form>
    </div>
@endif
