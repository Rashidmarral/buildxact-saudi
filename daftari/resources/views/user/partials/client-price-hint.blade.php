{{-- Plain JavaScript, no <script> tags: it is @include()'d from inside the form's own <script> block.
     Shows under each item row what the chosen customer last paid for it. Expects #items-body rows with
     [data-role="item_id"] and [data-role="unit_price"], and the customer <select> with id "pv-client". --}}
(function () {
    const cur = @json(auth()->user()->company?->currency ?? 'SAR');
    const urlFor = (id, client) => @json(url('/app/items')) + '/' + id + '/sales-prices?client_id=' + client;
    const fmt = (n) => Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const seen = new WeakMap();

    function render(tr, data, current) {
        let el = tr.querySelector('[data-role="sales-price-hint"]');
        if (!el) {
            el = document.createElement('div');
            el.dataset.role = 'sales-price-hint';
            el.className = 'mt-1 text-xs';
            (tr.querySelector('[data-role="item-search"]')?.closest('td') || tr.firstElementChild).appendChild(el);
        }
        if (!data.last) { el.innerHTML = ''; return; }
        const diff = current > 0 ? current - data.last.price : 0;
        const arrow = Math.abs(diff) < 0.005 ? '' : (diff > 0 ? ` ▲ ${fmt(diff)}` : ` ▼ ${fmt(-diff)}`);
        const color = diff < -0.005 ? 'text-amber-600' : 'text-slate-500';
        const label = @json(__('Last sold to this customer'));
        const span = document.createElement('span');
        span.className = color;
        span.textContent = `${label}: ${data.last.currency || cur} ${fmt(data.last.price)} (${data.last.date})${arrow}`;
        el.replaceChildren(span);
    }

    async function refresh(tr, itemId, client) {
        if (!itemId || !client) { tr.querySelector('[data-role="sales-price-hint"]')?.remove(); return; }
        try {
            const res = await fetch(urlFor(itemId, client), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            if (!res.ok) return;
            render(tr, await res.json(), parseFloat(tr.querySelector('[data-role="unit_price"]')?.value) || 0);
        } catch (e) { /* the hint is optional */ }
    }

    setInterval(() => {
        const client = document.getElementById('pv-client')?.value || '';
        document.querySelectorAll('#items-body tr').forEach((tr) => {
            const itemId = tr.querySelector('[data-role="item_id"]')?.value || '';
            const key = itemId + '|' + client;
            if (seen.get(tr) !== key) { seen.set(tr, key); refresh(tr, itemId, client); }
        });
    }, 700);
})();
