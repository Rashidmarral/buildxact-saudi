{{-- Amber notice under the client picker showing the selected client's alert note. --}}
<p id="pv-client-alert" class="mt-2 hidden rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800"></p>
<script>
    (function () {
        const select = document.getElementById('pv-client') || document.querySelector('select[name="client_id"]');
        const box = document.getElementById('pv-client-alert');
        if (!select || !box) return;
        const refresh = () => {
            const option = select.selectedOptions && select.selectedOptions[0];
            const note = option ? (option.dataset.alert || '') : '';
            box.textContent = note ? '⚠ ' + note : '';
            box.classList.toggle('hidden', !note);
        };
        select.addEventListener('change', refresh);
        refresh();
    })();
</script>
