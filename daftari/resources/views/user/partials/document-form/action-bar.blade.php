{{-- Sticky bottom bar of the invoice/quotation forms: live total on the left,
     Cancel / Save as draft / Save & send on the right — so saving never
     needs a scroll back to the top. Expects $cancelRoute and $sendLabel. --}}
<div class="sticky bottom-3 z-10 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white/90 px-5 py-3 shadow-lg shadow-slate-900/5 backdrop-blur">
    <p class="text-sm text-slate-500">{{ __('Total') }}: <span id="bar-total" class="text-base font-bold tabular-nums text-slate-900">{{ \App\Support\Money::format(0) }}</span></p>
    <div class="flex flex-wrap items-center gap-2">
        <a href="{{ $cancelRoute }}" class="rounded-lg px-4 py-2 text-sm font-semibold text-slate-500 hover:bg-slate-100 hover:text-slate-700">{{ __('Cancel') }}</a>
        <button type="submit" name="send_immediately" value="0" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:border-slate-300 hover:bg-slate-50">{{ __('Save as draft') }}</button>
        <button type="submit" name="send_immediately" value="1" class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700 focus:outline-none focus:ring-2 focus:ring-brand-500/40">{{ $sendLabel }}</button>
    </div>
</div>
