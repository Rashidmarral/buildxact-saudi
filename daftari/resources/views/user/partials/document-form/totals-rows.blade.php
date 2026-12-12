{{-- Totals card body (before-VAT breakdown first, then VAT and total). The
     numbers are filled by the line engine's renderSummary(). $doc is the
     invoice/quotation being edited (for the saved overall discount). --}}
<div class="flex justify-between text-slate-500"><span>{{ __('Subtotal') }}</span><span id="summary-subtotal" class="font-medium tabular-nums text-slate-700">{{ \App\Support\Money::format(0) }}</span></div>
<div id="line-discount-row" class="hidden justify-between text-slate-500">
    <span>{{ __('Item discounts') }}</span>
    <span id="summary-line-discount" class="font-medium tabular-nums text-amber-700">-{{ \App\Support\Money::format(0) }}</span>
</div>
<div class="flex items-center justify-between gap-3 text-slate-500">
    <span>{{ __('Discount') }}</span>
    <div class="flex items-center gap-1.5">
        <input type="number" step="0.01" min="0" name="discount_value" id="discount_value" value="{{ old('discount_value', $doc->discount_value ?? 0) }}" class="h-9 w-24 rounded-lg border border-slate-200 bg-white text-end text-sm tabular-nums shadow-sm focus:border-brand-500 focus:ring-brand-500">
        <select name="discount_type" id="discount_type" class="h-9 rounded-lg border border-slate-200 bg-white text-xs shadow-sm focus:border-brand-500 focus:ring-brand-500">
            <option value="fixed" @selected(old('discount_type', $doc->discount_type ?? 'fixed') === 'fixed')>{{ __('Fixed') }}</option>
            <option value="percentage" @selected(old('discount_type', $doc->discount_type ?? 'fixed') === 'percentage')>%</option>
        </select>
    </div>
</div>
<div id="discount-amount-row" class="hidden justify-between text-slate-500">
    <span id="summary-discount-label" class="text-xs text-slate-400">{{ __('Discount applied') }}</span>
    <span id="summary-discount" class="font-medium tabular-nums text-amber-700">-{{ \App\Support\Money::format(0) }}</span>
</div>
<div class="flex justify-between border-t border-slate-200 pt-3 text-slate-500"><span>{{ __('Total before VAT') }}</span><span id="summary-taxable" class="font-medium tabular-nums text-slate-700">{{ \App\Support\Money::format(0) }}</span></div>
<div class="flex justify-between text-slate-500"><span>{{ __('VAT') }}</span><span id="summary-vat" class="font-medium tabular-nums text-slate-700">{{ \App\Support\Money::format(0) }}</span></div>
<div class="flex items-baseline justify-between border-t border-slate-200 pt-3 text-slate-900"><span class="text-sm font-semibold">{{ __('Total') }}</span><span id="summary-total" class="text-xl font-bold tabular-nums">{{ \App\Support\Money::format(0) }}</span></div>
