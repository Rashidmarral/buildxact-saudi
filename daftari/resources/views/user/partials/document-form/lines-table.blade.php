{{-- The line-items grid shared by the invoice and quotation forms: header,
     (empty-state) and the "add another line" footer. Rows are rendered by
     the line engine (line-engine.blade.php). Flags: $showLineDiscounts,
     $showCostPrice. --}}
@php
    $thBase = 'whitespace-nowrap px-2 py-3 text-[11px] font-semibold uppercase tracking-wide text-slate-400';
@endphp
<div class="px-6 pb-6 pt-2">
    <div id="items-empty" class="hidden mt-4 rounded-xl border border-dashed border-slate-300 bg-slate-50/60 px-6 py-10 text-center">
        <span class="mx-auto inline-flex h-11 w-11 items-center justify-center rounded-full bg-white text-slate-400 shadow-sm ring-1 ring-slate-200">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path d="M3.5 4.5A1.5 1.5 0 0 1 5 3h10a1.5 1.5 0 0 1 1.5 1.5v11A1.5 1.5 0 0 1 15 17H5a1.5 1.5 0 0 1-1.5-1.5v-11ZM6 7a.75.75 0 0 0 0 1.5h8A.75.75 0 0 0 14 7H6Zm0 3.5a.75.75 0 0 0 0 1.5h8a.75.75 0 0 0 0-1.5H6Z"/></svg>
        </span>
        <p class="mt-3 text-sm font-semibold text-slate-700">{{ __('No items yet') }}</p>
        <p class="mt-1 text-sm text-slate-400">{{ __('Add a line, or scan a barcode to add an item.') }}</p>
        <button type="button" data-add-row class="mt-4 inline-flex items-center gap-2 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z"/></svg>
            {{ __('Add line') }}
        </button>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-sm" id="items-table">
            <thead>
                <tr class="border-b border-slate-100 text-start">
                    <th class="w-6 px-1 py-3"></th>
                    <th class="{{ $thBase }} w-1/5 text-start">{{ __('Item') }}</th>
                    <th class="{{ $thBase }} text-start">{{ __('Description') }}</th>
                    <th class="{{ $thBase }} w-20 text-end">{{ __('Qty') }}</th>
                    <th class="{{ $thBase }} w-28 text-start">{{ __('Unit') }}</th>
                    <th class="{{ $thBase }} w-28 text-end">{{ __('Unit price') }}</th>
                    @if ($showLineDiscounts)
                        <th class="{{ $thBase }} w-32 text-start">{{ __('Discount / unit') }}</th>
                    @endif
                    @if ($showCostPrice ?? false)
                        <th class="{{ $thBase }} w-28 text-end">{{ __('Cost price') }}</th>
                    @endif
                    <th class="{{ $thBase }} w-20 text-end">{{ __('VAT %') }}</th>
                    <th class="{{ $thBase }} w-32 text-end">{{ __('Line total') }}</th>
                    <th class="w-10 px-1 py-3"></th>
                </tr>
            </thead>
            <tbody id="items-body" class="divide-y divide-slate-100"></tbody>
        </table>
    </div>

    <button type="button" data-add-row id="add-row-bottom" class="mt-3 flex w-full items-center justify-center gap-2 rounded-xl border border-dashed border-slate-300 py-2.5 text-sm font-semibold text-slate-500 transition hover:border-brand-400 hover:bg-brand-50/50 hover:text-brand-700">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z"/></svg>
        {{ __('Add another line') }}
    </button>
</div>
