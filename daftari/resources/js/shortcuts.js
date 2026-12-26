/**
 * Keyboard shortcuts. Config comes from the #quick-actions JSON blob the
 * layout renders (only pages the user can reach):
 *   /        focus the global search
 *   ?        show the shortcut list
 *   n then X create something (n i = new invoice)
 *   g then X go somewhere     (g c = clients)
 *   Esc      close the shortcut list
 * Ignored while typing in a field, or with Ctrl/Cmd/Alt held, so it never
 * fights the browser or a form.
 */
const blob = document.getElementById('quick-actions');
if (blob) {
    const cfg = JSON.parse(blob.textContent || '{}');
    const maps = { n: Object.fromEntries((cfg.create || []).map((a) => [a.key, a.url])), g: Object.fromEntries((cfg.go || []).map((a) => [a.key, a.url])) };
    let pending = null;
    let timer = null;
    const help = () => document.getElementById('shortcut-help');
    const typing = (el) => !!el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) || el.closest?.('.ts-wrapper'));
    const clear = () => { pending = null; clearTimeout(timer); document.getElementById('shortcut-pending')?.classList.add('hidden'); };

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { help()?.classList.add('hidden'); clear(); return; }
        if (e.ctrlKey || e.metaKey || e.altKey || typing(e.target)) return;
        if (document.querySelector('dialog[open]')) return; // a confirm box is open

        if (pending) {
            const url = maps[pending][e.key.toLowerCase()];
            clear();
            if (url) { e.preventDefault(); window.location.href = url; }
            return;
        }
        if (e.key === '/') {
            const s = document.querySelector('[data-global-search]');
            if (s && s.offsetParent !== null) { e.preventDefault(); s.focus(); s.select?.(); }
        } else if (e.key === '?') {
            e.preventDefault();
            help()?.classList.toggle('hidden');
        } else if ((e.key === 'n' || e.key === 'g') && Object.keys(maps[e.key]).length) {
            pending = e.key;
            const hint = document.getElementById('shortcut-pending');
            if (hint) { hint.textContent = e.key.toUpperCase() + ' …'; hint.classList.remove('hidden'); }
            timer = setTimeout(clear, 1500);
        }
    });
    document.addEventListener('click', (e) => { if (e.target.closest('[data-shortcut-help-open]')) help()?.classList.remove('hidden'); });
}
