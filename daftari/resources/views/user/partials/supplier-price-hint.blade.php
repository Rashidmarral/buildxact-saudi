{{-- Plain JavaScript, no <script> tags: it is @include()'d from inside the form's own <script> block.
     Shows under each item row what the chosen supplier last charged and the cheapest price from
     anyone else in the last year. Expects #items-body rows with [data-role="item_id"] and
     [data-role="unit_price"], and the supplier <select> with id "pv-supplier". --}}
(function () {
    const cur = @json(auth()->user()->company?->currency ?? 'SAR');
    const urlFor = (id, supplier) => @json(url('/app/items')) + '/' + id + '/purchase-prices' + (supplier ? '?supplier_id=' + supplier : '');
    const fmt = (n) => Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const seen = new WeakMap();

    function render(tr, data, current) {
        let el = tr.querySelector('[data-role="price-hint"]');
        if (!el) {
            el = document.createElement('div');
            el.dataset.role = 'price-hint';
            el.className = 'mt-1 text-xs';
            (tr.querySelector('[data-role="item-search"]')?.closest('td') || tr.firstElementChild).appendChild(el);
        }
        const parts = [];
        if (data.last) {
            const diff = current > 0 ? current - data.last.price : 0;
            const arrow = Math.abs(diff) < 0.005 ? '' : (diff > 0 ? ` ▲ ${fmt(diff)}` : ` ▼ ${fmt(-diff)}`);
            const color = diff > 0.005 ? 'text-amber-600' : 'text-slate-500';
            parts.push(`<span class="${color}">{{ __('Last paid this supplier') }}: ${cur} ${fmt(data.last.price)} (${data.last.date})${arrow}</span>`);
        }
        if (data.cheapest_other && (!data.last || data.cheapest_other.price < data.last.price - 0.005)) {
            parts.push(`<span class="text-emerald-600">{{ __('Cheapest elsewhere (12 months)') }}: ${cur} ${fmt(data.cheapest_other.price)} — ${data.cheapest_other.supplier || '—'}</span>`);
        }
        el.innerHTML = parts.join(' · ');
    }

    async function refresh(tr, itemId, supplier) {
        if (!itemId) { tr.querySelector('[data-role="price-hint"]')?.remove(); return; }
        try {
            const res = await fetch(urlFor(itemId, supplier), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            if (!res.ok) return;
            render(tr, await res.json(), parseFloat(tr.querySelector('[data-role="unit_price"]')?.value) || 0);
        } catch (e) { /* the hint is optional */ }
    }

    setInterval(() => {
        const supplier = document.getElementById('pv-supplier')?.value || '';
        document.querySelectorAll('#items-body tr').forEach((tr) => {
            const itemId = tr.querySelector('[data-role="item_id"]')?.value || '';
            const key = itemId + '|' + supplier;
            if (seen.get(tr) !== key) { seen.set(tr, key); refresh(tr, itemId, supplier); }
        });
    }, 700);
})();
