{{--
    Flash messages + validation errors, shared by every authenticated layout.

    - status / warning / error flashes become toasts pinned to the top corner
      of the viewport, so they are seen even when the page is scrolled down a
      long form. Success and warning toasts dismiss themselves; an error toast
      stays until it is closed.
    - Validation errors become a summary card at the top of the page. Each
      line links to its field, and the fields themselves are outlined in red
      (resources/js/app-flash.js). The summary is scrolled into view on load.
    - window.appToast(message, type) shows the same toast from JavaScript.
--}}
@php
    $flashToasts = [];
    foreach (($skipToasts ?? false) ? [] : ['status' => 'success', 'warning' => 'warning', 'error' => 'error'] as $flashKey => $flashType) {
        if (session()->has($flashKey) && is_string(session($flashKey)) && session($flashKey) !== '') {
            $flashToasts[] = ['type' => $flashType, 'message' => session($flashKey)];
        }
    }
    $flashErrorBag = collect($errors->getMessages())->except(['plan_limit', 'feature']);
    $flashErrorCount = $flashErrorBag->flatten()->count();
@endphp

<div id="app-toasts" class="pointer-events-none fixed end-4 top-4 z-[90] flex w-[min(92vw,24rem)] flex-col gap-2 print:hidden" aria-live="polite">
    @foreach ($flashToasts as $toast)
        <div data-toast data-type="{{ $toast['type'] }}" role="{{ $toast['type'] === 'error' ? 'alert' : 'status' }}"
             class="app-toast pointer-events-auto flex items-start gap-3 rounded-xl border bg-white p-3 text-sm shadow-lg ring-1 ring-black/5 {{ ['success' => 'border-emerald-200', 'warning' => 'border-amber-200', 'error' => 'border-red-200'][$toast['type']] }}">
            <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold text-white {{ ['success' => 'bg-emerald-500', 'warning' => 'bg-amber-500', 'error' => 'bg-red-500'][$toast['type']] }}">{{ ['success' => '✓', 'warning' => '!', 'error' => '×'][$toast['type']] }}</span>
            <p class="min-w-0 flex-1 break-words text-slate-700">{{ $toast['message'] }}</p>
            <button type="button" data-toast-close class="shrink-0 rounded p-0.5 text-slate-400 hover:text-slate-700" aria-label="{{ __('Close') }}">&times;</button>
        </div>
    @endforeach
</div>

@if ($flashErrorCount > 0)
    <div data-error-summary role="alert" class="mb-6 animate-fade-up rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 shadow-soft print:hidden">
        <div class="flex items-center gap-2 font-semibold">
            <span class="flex h-6 w-6 items-center justify-center rounded-full bg-red-500 text-xs font-bold text-white">!</span>
            {{ __('Please fix the following') }}
            <span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-bold text-red-700">{{ $flashErrorCount }}</span>
        </div>
        <ul class="mt-2 space-y-1 ps-8">
            @foreach ($flashErrorBag as $field => $messages)
                @foreach ($messages as $message)
                    <li class="list-disc">
                        <a href="#" data-error-field="{{ $field }}" class="underline decoration-red-300 underline-offset-2 hover:decoration-red-600">{{ $message }}</a>
                    </li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif
