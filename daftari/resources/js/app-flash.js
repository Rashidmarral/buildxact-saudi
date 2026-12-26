/**
 * Toasts and validation-error highlighting. The server renders the first
 * toasts and the error summary (resources/views/partials/flash.blade.php);
 * this file wires them up and exposes window.appToast for scripts.
 */

const LIFETIME = { success: 6000, warning: 9000, error: 0 };
const STYLE = {
    success: { border: 'border-emerald-200', badge: 'bg-emerald-500', icon: '✓' },
    warning: { border: 'border-amber-200', badge: 'bg-amber-500', icon: '!' },
    error: { border: 'border-red-200', badge: 'bg-red-500', icon: '×' },
};

function container() {
    let el = document.getElementById('app-toasts');
    if (!el) {
        el = document.createElement('div');
        el.id = 'app-toasts';
        el.className = 'pointer-events-none fixed end-4 top-4 z-[90] flex w-[min(92vw,24rem)] flex-col gap-2 print:hidden';
        el.setAttribute('aria-live', 'polite');
        document.body.appendChild(el);
    }
    return el;
}

function dismiss(toast) {
    if (!toast || toast.dataset.closing) return;
    toast.dataset.closing = '1';
    toast.style.transition = 'opacity .2s, transform .2s';
    toast.style.opacity = '0';
    toast.style.transform = 'translateY(-6px)';
    setTimeout(() => toast.remove(), 220);
}

function arm(toast) {
    const type = toast.dataset.type || 'success';
    toast.querySelector('[data-toast-close]')?.addEventListener('click', () => dismiss(toast));
    const ms = LIFETIME[type] ?? 6000;
    if (!ms) return;
    let timer = setTimeout(() => dismiss(toast), ms);
    // Hovering (reading) a toast keeps it on screen.
    toast.addEventListener('mouseenter', () => clearTimeout(timer));
    toast.addEventListener('mouseleave', () => { timer = setTimeout(() => dismiss(toast), 2500); });
}

window.appToast = (message, type = 'success') => {
    const s = STYLE[type] || STYLE.success;
    const toast = document.createElement('div');
    toast.dataset.toast = '';
    toast.dataset.type = type;
    toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
    toast.className = `app-toast pointer-events-auto flex items-start gap-3 rounded-xl border bg-white p-3 text-sm shadow-lg ring-1 ring-black/5 ${s.border}`;

    const badge = document.createElement('span');
    badge.className = `mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold text-white ${s.badge}`;
    badge.textContent = s.icon;
    const text = document.createElement('p');
    text.className = 'min-w-0 flex-1 break-words text-slate-700';
    text.textContent = String(message);
    const close = document.createElement('button');
    close.type = 'button';
    close.dataset.toastClose = '';
    close.className = 'shrink-0 rounded p-0.5 text-slate-400 hover:text-slate-700';
    close.setAttribute('aria-label', 'Close');
    close.innerHTML = '&times;';

    toast.append(badge, text, close);
    container().appendChild(toast);
    arm(toast);
};

/** `items.0.quantity` -> `items[0][quantity]` (how the form names it). */
function inputsFor(field) {
    const bracket = field.replace(/\.(\w+)/g, '[$1]');
    const base = field.split('.')[0];
    const escape = (s) => (window.CSS && CSS.escape ? CSS.escape(s) : s);
    const found = document.querySelectorAll(`[name="${escape(bracket)}"], [name="${escape(bracket)}[]"], [name="${escape(base)}"]`);
    return [...found].filter((el) => el.type !== 'hidden');
}

function flag(el) {
    el.classList.add('!border-red-400', 'ring-2', 'ring-red-200');
    const clear = () => el.classList.remove('!border-red-400', 'ring-2', 'ring-red-200');
    el.addEventListener('input', clear, { once: true });
    el.addEventListener('change', clear, { once: true });
}

function focusField(field) {
    const [el] = inputsFor(field);
    if (!el) return false;
    el.scrollIntoView({ block: 'center', behavior: 'smooth' });
    setTimeout(() => el.focus({ preventScroll: true }), 250);
    return true;
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-toast]').forEach(arm);

    const summary = document.querySelector('[data-error-summary]');
    if (!summary) return;

    summary.querySelectorAll('[data-error-field]').forEach((link) => {
        const field = link.dataset.errorField;
        inputsFor(field).forEach(flag);
        link.addEventListener('click', (e) => {
            e.preventDefault();
            focusField(field);
        });
    });

    summary.scrollIntoView({ block: 'center', behavior: 'smooth' });
});
