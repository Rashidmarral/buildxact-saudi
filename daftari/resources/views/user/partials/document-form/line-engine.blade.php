{{--
    JS engine for the invoice and quotation line-items grid, @include()'d
    from inside the form's own <script> block (so, like the item picker,
    this file must never contain <script> tags).

    Params: $showLineDiscounts (bool), $showCostPrice (bool), $defaultVat.
    Expects from the page: tbody, CATALOG, wireItemPicker(), itemCellHtml(),
    populateUnitOptions(), escapeHtml() and the unit/price pickers, plus an
    optional afterRecalc(totals) hook (the invoice form uses it for retention).

    Totals mirror the server: a line's net price is its list price less the
    line discount; the overall discount comes off the net subtotal and VAT
    is reduced in the same proportion (App\Models\Concerns\ComputesDiscount).
--}}
@php
    $lineOpts = ['discounts' => (bool) $showLineDiscounts, 'costPrice' => (bool) ($showCostPrice ?? false), 'optional' => (bool) ($showOptionalLines ?? false), 'defaultVat' => (float) $defaultVat];
@endphp
const LINE_OPTS = @json($lineOpts);
const BASE_CURRENCY_SYMBOL = CURRENCY_SYMBOL;
const FIELD = 'h-9 w-full rounded-lg border border-slate-200 bg-white px-2.5 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500';
let formDirty = false;

// A client can carry a default VAT rate (e.g. 0 for exports). When the chosen
// client has one it wins over the item's own rate for lines added afterwards.
function clientVatOverride(itemRate) {
    const sel = document.getElementById('pv-client');
    const raw = sel && sel.selectedOptions[0] ? sel.selectedOptions[0].dataset.defaultVat : '';
    return (raw !== undefined && raw !== '') ? parseFloat(raw) : itemRate;
}

// Picking a client with a default VAT rate re-rates the lines already on the form.
document.addEventListener('DOMContentLoaded', function () {
    const sel = document.getElementById('pv-client');
    if (!sel) return;
    sel.addEventListener('change', function () {
        const raw = sel.selectedOptions[0] ? sel.selectedOptions[0].dataset.defaultVat : '';
        if (raw === undefined || raw === '') return;
        document.querySelectorAll('[data-role="vat_rate"]').forEach(function (el) { el.value = parseFloat(raw); });
        if (typeof recalc === 'function') recalc();
    });
});

function optionalCell(i, data) {
    if (! LINE_OPTS.optional) return '';
    return `<label class="mt-1 flex items-center gap-1.5 text-xs text-slate-500" title="${@json(__('The client may take or leave this line. It is left out of the total until accepted.'))}">
        <input type="checkbox" name="items[${i}][is_optional]" value="1" data-role="is_optional" ${data.is_optional ? 'checked' : ''} class="rounded border-slate-300 text-brand-600">
        ${@json(__('Optional extra'))}
        <input type="hidden" name="items[${i}][optional_accepted]" data-role="optional_accepted" value="${data.optional_accepted ? 1 : 0}">
    </label>`;
}

function addRow(data, focus) {
    data = data || { item_id: '', description: '', quantity: 1, unit_price: 0, vat_rate: LINE_OPTS.defaultVat };
    const i = rowIndex++;
    const tr = document.createElement('tr');
    tr.className = 'group transition-colors hover:bg-slate-50/70';
    const discountCell = LINE_OPTS.discounts ? `
        <td class="px-2 py-2.5"><div class="flex items-center gap-1">
            <input type="number" step="0.01" min="0" name="items[${i}][discount_value]" data-role="discount_value" value="${data.discount_value || ''}" placeholder="0" class="${FIELD} min-w-0 text-end tabular-nums">
            <select name="items[${i}][discount_type]" data-role="discount_type" class="h-9 shrink-0 rounded-lg border border-slate-200 bg-white px-1.5 text-xs shadow-sm focus:border-brand-500 focus:ring-brand-500">
                <option value="fixed" ${data.discount_type === 'percent' ? '' : 'selected'}>${escapeHtml(CURRENCY_SYMBOL)}</option>
                <option value="percent" ${data.discount_type === 'percent' ? 'selected' : ''}>%</option>
            </select>
        </div></td>` : '';
    const costCell = LINE_OPTS.costPrice ? `
        <td class="px-2 py-2.5"><input type="number" step="0.01" min="0" name="items[${i}][cost_price]" data-role="cost_price" value="${data.cost_price ?? ''}" placeholder="${@json(__('Optional'))}" class="${FIELD} text-end tabular-nums"></td>` : '';

    tr.innerHTML = `
        <td class="px-1 py-2.5 text-center align-middle">
            <span draggable="true" data-role="drag-handle" class="inline-flex cursor-grab select-none rounded p-1 text-slate-300 transition hover:bg-slate-100 hover:text-slate-500 active:cursor-grabbing" title="${@json(__('Drag to reorder'))}">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M7 4a1.25 1.25 0 1 1-2.5 0A1.25 1.25 0 0 1 7 4Zm0 6a1.25 1.25 0 1 1-2.5 0A1.25 1.25 0 0 1 7 10Zm-1.25 7.25a1.25 1.25 0 1 0 0-2.5 1.25 1.25 0 0 0 0 2.5ZM15.5 4a1.25 1.25 0 1 1-2.5 0 1.25 1.25 0 0 1 2.5 0ZM14.25 11.25a1.25 1.25 0 1 0 0-2.5 1.25 1.25 0 0 0 0 2.5Zm1.25 4.5a1.25 1.25 0 1 1-2.5 0 1.25 1.25 0 0 1 2.5 0Z"/></svg>
            </span>
        </td>
        <td class="px-2 py-2.5">${itemCellHtml(i, data)}</td>
        <td class="px-2 py-2.5"><input type="text" name="items[${i}][description]" data-role="description" value="${escapeHtml(data.description || '')}" required class="${FIELD}">${optionalCell(i, data)}</td>
        <td class="px-2 py-2.5"><input type="number" step="0.01" min="0.01" name="items[${i}][quantity]" data-role="quantity" value="${data.quantity}" required class="${FIELD} text-end tabular-nums"></td>
        <td class="px-2 py-2.5"><select name="items[${i}][unit_id]" data-role="unit" disabled class="${FIELD}"></select></td>
        <td class="px-2 py-2.5"><input type="number" step="0.01" min="0" name="items[${i}][unit_price]" data-role="unit_price" value="${data.unit_price}" required class="${FIELD} text-end tabular-nums"></td>
        ${discountCell}
        ${costCell}
        <td class="px-2 py-2.5"><input type="number" step="0.01" min="0" max="100" name="items[${i}][vat_rate]" data-role="vat_rate" value="${data.vat_rate}" required class="${FIELD} text-end tabular-nums"></td>
        <td class="whitespace-nowrap px-2 py-2.5 text-end text-sm font-semibold tabular-nums text-slate-900" data-role="line_total">${fmt(0)}</td>
        <td class="px-1 py-2.5 text-center">
            <button type="button" data-role="remove" title="${@json(__('Remove line'))}" class="inline-flex rounded-lg p-1.5 text-slate-300 transition hover:bg-red-50 hover:text-red-600 focus:outline-none focus:ring-2 focus:ring-red-200">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M8.75 1A2.75 2.75 0 0 0 6 3.75v.443c-.795.077-1.584.176-2.365.298a.75.75 0 1 0 .23 1.482l.149-.022.841 10.518A2.75 2.75 0 0 0 7.596 19h4.807a2.75 2.75 0 0 0 2.742-2.53l.841-10.52.149.023a.75.75 0 0 0 .23-1.482A41.03 41.03 0 0 0 14 4.193V3.75A2.75 2.75 0 0 0 11.25 1h-2.5ZM10 4c.84 0 1.673.025 2.5.075V3.75c0-.69-.56-1.25-1.25-1.25h-2.5c-.69 0-1.25.56-1.25 1.25v.325C8.327 4.025 9.16 4 10 4ZM8.58 7.72a.75.75 0 0 0-1.5.06l.3 7.5a.75.75 0 1 0 1.5-.06l-.3-7.5Zm4.34.06a.75.75 0 1 0-1.5-.06l-.3 7.5a.75.75 0 1 0 1.5.06l.3-7.5Z" clip-rule="evenodd"/></svg>
            </button>
        </td>
    `;
    tbody.appendChild(tr);

    wireItemPicker(tr, data);
    populateUnitOptions(tr, data.item_id, data.unit_id);

    tr.querySelector('[data-role="unit"]').addEventListener('change', () => {
        const opt = tr.querySelector('[data-role="unit"]').selectedOptions[0];
        if (opt && opt.dataset.price !== undefined) {
            tr.querySelector('[data-role="unit_price"]').value = opt.dataset.price;
        }
        recalc();
    });

    tr.querySelector('[data-role="unit_price"]').addEventListener('input', () => { tr.dataset.manualPrice = '1'; });
    tr.querySelector('[data-role="quantity"]').addEventListener('input', () => { if (typeof applyBreakPrice === 'function') applyBreakPrice(tr); });
    tr.querySelectorAll('input[type="number"]').forEach(el => el.addEventListener('input', recalc));
    tr.querySelector('[data-role="discount_type"]')?.addEventListener('change', recalc);
    tr.querySelector('[data-role="is_optional"]')?.addEventListener('change', recalc);
    tr.querySelector('[data-role="remove"]').addEventListener('click', () => { tr.remove(); recalc(); });

    recalc();
    if (focus === true) tr.querySelector('[data-role="item-search"]')?.focus();
}

function netPrice(tr) {
    // Price after the line discount (fixed amount per unit, or percent) —
    // mirrors App\Support\LineDiscount on the server.
    const list = parseFloat(tr.querySelector('[data-role="unit_price"]').value) || 0;
    const dvEl = tr.querySelector('[data-role="discount_value"]');
    const dv = dvEl ? parseFloat(dvEl.value) || 0 : 0;
    if (dv <= 0 || list <= 0) return list;
    const type = tr.querySelector('[data-role="discount_type"]').value;
    const net = type === 'percent' ? list * (1 - Math.min(dv, 100) / 100) : list - Math.min(dv, list);
    return Math.round(net * 100) / 100;
}

function discountAmount(subtotal) {
    // Same clamping as the server: percentage 0-100, fixed never above the subtotal.
    const value = Math.max(0, parseFloat(document.getElementById('discount_value').value) || 0);
    const amount = document.getElementById('discount_type').value === 'percentage'
        ? subtotal * Math.min(value, 100) / 100
        : Math.min(value, subtotal);
    return Math.max(0, amount);
}

function computeTotals() {
    let gross = 0, subtotal = 0, vatBefore = 0;
    tbody.querySelectorAll('tr').forEach(tr => {
        const q = parseFloat(tr.querySelector('[data-role="quantity"]').value) || 0;
        const list = parseFloat(tr.querySelector('[data-role="unit_price"]').value) || 0;
        const v = parseFloat(tr.querySelector('[data-role="vat_rate"]').value) || 0;
        const lineNet = q * netPrice(tr);
        const lineVat = lineNet * (v / 100);
        const optionalBox = tr.querySelector('[data-role="is_optional"]');
        const leftOut = optionalBox && optionalBox.checked && tr.querySelector('[data-role="optional_accepted"]').value !== '1';
        tr.querySelector('[data-role="line_total"]').textContent = fmt(lineNet + lineVat);
        tr.classList.toggle('opacity-60', !! leftOut);
        if (leftOut) return;
        gross += q * list;
        subtotal += lineNet;
        vatBefore += lineVat;
    });
    const discount = discountAmount(subtotal);
    const taxable = subtotal - discount;
    // A document-level discount lowers VAT in the same proportion.
    const vat = subtotal > 0 ? vatBefore * taxable / subtotal : 0;

    return { gross, lineDiscount: Math.max(0, gross - subtotal), subtotal, discount, taxable, vat, total: taxable + vat };
}

function renderSummary(t) {
    const set = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
    const toggle = (id, show) => { const el = document.getElementById(id); if (el) { el.classList.toggle('hidden', ! show); el.classList.toggle('flex', show); } };

    set('summary-subtotal', fmt(t.gross));
    set('summary-line-discount', '-' + fmt(t.lineDiscount));
    toggle('line-discount-row', t.lineDiscount > 0.004);
    set('summary-discount', '-' + fmt(t.discount));
    toggle('discount-amount-row', t.discount > 0.004);
    set('summary-taxable', fmt(t.taxable));
    set('summary-vat', fmt(t.vat));
    set('summary-total', fmt(t.total));
    set('bar-total', fmt(t.total));
}

function refreshEmpty() {
    const n = tbody.querySelectorAll('tr').length;
    document.getElementById('items-empty')?.classList.toggle('hidden', n > 0);
    document.getElementById('items-table')?.parentElement.classList.toggle('hidden', n === 0);
    document.getElementById('add-row-bottom')?.classList.toggle('hidden', n === 0);
    const count = document.getElementById('items-count');
    if (count) count.textContent = n;
}

function recalc() {
    const t = computeTotals();
    renderSummary(t);
    refreshEmpty();
    if (typeof afterRecalc === 'function') afterRecalc(t);
}

document.querySelectorAll('[data-add-row]').forEach(btn => btn.addEventListener('click', () => addRow(null, true)));

// Enter in a line field moves to the next field (and adds a new line after
// the last one) instead of submitting the whole form by accident.
tbody.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter' || e.defaultPrevented || e.target.matches('button, textarea')) return;
    e.preventDefault();
    const fields = Array.from(tbody.querySelectorAll('input:not([type="hidden"]), select')).filter(el => ! el.disabled && el.offsetParent !== null);
    const next = fields[fields.indexOf(e.target) + 1];
    if (next) { next.focus(); next.select?.(); } else { addRow(null, true); }
});

// Currency: the amounts shown follow the selected document currency.
document.getElementById('currency')?.addEventListener('change', (e) => {
    const opt = e.target.selectedOptions[0];
    CURRENCY_SYMBOL = opt && opt.dataset.base === '1' ? BASE_CURRENCY_SYMBOL : (opt ? opt.value : BASE_CURRENCY_SYMBOL);
    tbody.querySelectorAll('select[data-role="discount_type"]').forEach(sel => { sel.options[0].textContent = CURRENCY_SYMBOL; });
    recalc();
});

// Unsaved-changes guard: leaving a half-filled form asks first.
document.addEventListener('input', (e) => { if (e.target.closest('form')) formDirty = true; });
document.addEventListener('submit', () => { formDirty = false; }, true);
window.addEventListener('beforeunload', (e) => { if (formDirty) { e.preventDefault(); e.returnValue = ''; } });
