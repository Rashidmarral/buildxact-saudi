{{-- Header of the "Line items" card on the invoice and quotation forms:
     title + live item count on the left; stock warehouse, Scan barcode and
     Add line on the right. Optional: $warehouses, $selectedWarehouseId. --}}
@php($lhWarehouses = $warehouses ?? collect())
<div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-6 py-4">
    <div class="flex items-center gap-3">
        <span class="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-brand-50 text-brand-600">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path fill-rule="evenodd" d="M2 4.75A.75.75 0 0 1 2.75 4h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 4.75Zm0 5A.75.75 0 0 1 2.75 9h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 9.75Zm0 5a.75.75 0 0 1 .75-.75h7.5a.75.75 0 0 1 0 1.5h-7.5a.75.75 0 0 1-.75-.75Z" clip-rule="evenodd"/></svg>
        </span>
        <div>
            <h2 class="font-semibold leading-tight text-slate-900">{{ __('Line items') }}</h2>
            <p class="text-xs text-slate-400"><span id="items-count">0</span> {{ __('lines') }}</p>
        </div>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        @if ($lhWarehouses->isNotEmpty())
            {{-- min-w-0/max-w-full: a native <select> sizes to its longest option and would otherwise push the card wider than a phone viewport. --}}
            <select name="warehouse_id" title="{{ __('Warehouse to take stock from') }}" class="h-9 min-w-0 max-w-full rounded-lg border border-slate-200 bg-white text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('No stock deduction') }}</option>
                @foreach ($lhWarehouses as $warehouse)
                    <option value="{{ $warehouse->id }}" @selected(old('warehouse_id', $selectedWarehouseId ?? $warehouse->id) == $warehouse->id)>{{ $warehouse->code }} — {{ $warehouse->name }}</option>
                @endforeach
            </select>
        @endif
        <button type="button" id="scan-line-barcode" class="inline-flex h-9 items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-700 focus:outline-none focus:ring-2 focus:ring-brand-500/40">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3 4a1 1 0 0 1 2 0v12a1 1 0 1 1-2 0V4Zm4 0h1v12H7V4Zm3 0h2v12h-2V4Zm4 0h1v12h-1V4Zm3 0a1 1 0 1 1 2 0v12a1 1 0 1 1-2 0V4Z"/></svg>
            {{ __('Scan barcode') }}
        </button>
        <button type="button" id="add-row" data-add-row class="inline-flex h-9 items-center gap-2 rounded-lg bg-brand-600 px-3.5 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700 focus:outline-none focus:ring-2 focus:ring-brand-500/40">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z"/></svg>
            {{ __('Add line') }}
        </button>
    </div>
</div>
