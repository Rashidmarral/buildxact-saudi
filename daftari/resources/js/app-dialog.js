/**
 * In-app confirm / prompt / alert dialogs, replacing the browser's native
 * boxes. Declarative use in Blade:
 *
 *   <form data-confirm="Delete this?" ...>            (also on a <button>/<a>)
 *   <form data-confirm="Retire?" data-prompt-field="reason"
 *         data-prompt-label="Reason" ...>             (asks for text first, writes it to input[name=reason])
 *
 * Programmatic: await window.appDialog.confirm({message}) / .prompt({...}) / .alert(msg).
 * Legacy inline `onsubmit/onclick="return confirm('…')"` is converted on the
 * fly so nothing falls back to the native box.
 */

const DANGER = /delet|remov|void|cancel|reset|revers|retire|suspend|reject|clear|discard|حذف|إلغاء|إزالة|إلغاء|رفض|تعليق/i;

function labels() {
    try {
        return JSON.parse(document.getElementById('app-dialog-labels')?.textContent || '{}');
    } catch {
        return {};
    }
}

let dialog;
let pending;

function build() {
    if (dialog) return dialog;

    dialog = document.createElement('dialog');
    dialog.className = 'app-dialog m-auto w-[min(92vw,26rem)] rounded-2xl border border-slate-200 bg-white p-0 text-slate-800 shadow-2xl backdrop:bg-slate-900/50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100';
    dialog.innerHTML = `
        <form method="dialog" class="p-6" data-dialog-form novalidate>
            <div class="flex items-start gap-4">
                <span data-dialog-icon class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-lg font-bold"></span>
                <div class="min-w-0 flex-1">
                    <h3 data-dialog-title class="text-base font-semibold"></h3>
                    <p data-dialog-message class="mt-1 whitespace-pre-line break-words text-sm text-slate-500 dark:text-slate-300"></p>
                    <div data-dialog-input-wrap class="mt-4 hidden">
                        <label data-dialog-input-label class="block text-xs font-semibold uppercase text-slate-500"></label>
                        <textarea data-dialog-input rows="3" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500 dark:border-slate-600 dark:bg-slate-900"></textarea>
                        <p data-dialog-error class="mt-1 hidden text-xs text-red-600"></p>
                    </div>
                </div>
            </div>
            <div class="mt-6 flex flex-row-reverse flex-wrap gap-2">
                <button type="submit" value="ok" data-dialog-ok class="rounded-lg px-4 py-2 text-sm font-semibold text-white"></button>
                <button type="button" data-dialog-cancel class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300 dark:border-slate-600 dark:text-slate-200"></button>
            </div>
        </form>`;
    document.body.appendChild(dialog);

    const q = (s) => dialog.querySelector(s);
    q('[data-dialog-cancel]').addEventListener('click', () => finish(false));
    dialog.addEventListener('cancel', (e) => { e.preventDefault(); finish(false); });
    dialog.addEventListener('click', (e) => { if (e.target === dialog) finish(false); });
    q('[data-dialog-form]').addEventListener('submit', (e) => {
        e.preventDefault();
        const wrap = q('[data-dialog-input-wrap]');
        if (!wrap.classList.contains('hidden')) {
            const value = q('[data-dialog-input]').value.trim();
            if (pending.input.required && !value) {
                const err = q('[data-dialog-error]');
                err.textContent = labels().required || 'Required';
                err.classList.remove('hidden');
                q('[data-dialog-input]').focus();
                return;
            }
            return finish(true, value);
        }
        finish(true);
    });

    return dialog;
}

function finish(ok, value = '') {
    if (!pending) return;
    const { resolve } = pending;
    pending = null;
    dialog.close();
    resolve({ ok, value });
}

function open(opts) {
    const l = labels();
    build();
    if (pending) finish(false);

    const q = (s) => dialog.querySelector(s);
    const danger = opts.tone ? opts.tone === 'danger' : DANGER.test(opts.message || '');
    const icon = q('[data-dialog-icon]');
    icon.textContent = opts.kind === 'alert' ? 'i' : (danger ? '!' : '?');
    icon.className = 'flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-lg font-bold '
        + (danger ? 'bg-red-50 text-red-600' : 'bg-brand-50 text-brand-700');

    q('[data-dialog-title]').textContent = opts.title || (opts.kind === 'alert' ? (l.notice || 'Notice') : (l.title || 'Please confirm'));
    q('[data-dialog-message]').textContent = opts.message || '';

    const ok = q('[data-dialog-ok]');
    ok.textContent = opts.confirmText || (opts.kind === 'alert' ? (l.ok || 'OK') : (l.yes || 'Yes, continue'));
    ok.className = 'rounded-lg px-4 py-2 text-sm font-semibold text-white ' + (danger ? 'bg-red-600 hover:bg-red-700' : 'bg-brand-600 hover:bg-brand-700');

    const cancel = q('[data-dialog-cancel]');
    cancel.textContent = opts.cancelText || (l.cancel || 'Cancel');
    cancel.classList.toggle('hidden', opts.kind === 'alert');

    const wrap = q('[data-dialog-input-wrap]');
    const input = q('[data-dialog-input]');
    q('[data-dialog-error]').classList.add('hidden');
    if (opts.input) {
        wrap.classList.remove('hidden');
        q('[data-dialog-input-label]').textContent = opts.input.label || '';
        input.value = '';
    } else {
        wrap.classList.add('hidden');
    }

    return new Promise((resolve) => {
        pending = { resolve, input: opts.input };
        dialog.showModal();
        (opts.input ? input : (danger && opts.kind !== 'alert' ? cancel : ok)).focus();
    });
}

window.appDialog = {
    confirm: (opts) => open({ ...opts, kind: 'confirm' }).then((r) => r.ok),
    prompt: (opts) => open({ ...opts, kind: 'prompt', input: { label: opts.label, required: opts.required !== false } }).then((r) => (r.ok ? r.value : null)),
    alert: (message) => { open({ message: typeof message === 'string' ? message : String(message), kind: 'alert', tone: 'info' }); },
};

// Non-blocking drop-in for the handful of plain alert() calls in form scripts.
window.alert = (message) => window.appDialog.alert(message);

/** Reads `return confirm('…')` out of a legacy inline handler. */
function legacyMessage(code) {
    const m = (code || '').match(/^\s*return\s+confirm\(([\s\S]*)\)\s*;?\s*$/);
    if (!m) return null;
    const inner = m[1].trim();
    const quote = inner[0];
    if (!['"', "'"].includes(quote) || inner[inner.length - 1] !== quote) return null;
    return inner.slice(1, -1).replace(/\\(['"\\])/g, '$1');
}

/** What (if anything) must be asked before this form/button/link proceeds. */
function specFor(source, form) {
    for (const el of [source, form]) {
        if (!el) continue;
        let message = el.dataset?.confirm;
        if (!message) {
            for (const attr of ['onsubmit', 'onclick']) {
                const legacy = legacyMessage(el.getAttribute?.(attr));
                if (legacy) { message = legacy; el.removeAttribute(attr); el.dataset.confirm = legacy; break; }
            }
        }
        if (message) {
            const field = el.dataset.promptField || form?.dataset.promptField;
            return {
                message,
                tone: el.dataset.confirmTone,
                promptField: field,
                promptLabel: el.dataset.promptLabel || form?.dataset.promptLabel,
            };
        }
    }
    return null;
}

async function ask(spec, form) {
    if (spec.promptField && form) {
        const value = await window.appDialog.prompt({ message: spec.message, label: spec.promptLabel, tone: spec.tone });
        if (value === null) return false;
        const field = form.elements[spec.promptField];
        if (field) field.value = value;
        return true;
    }
    return window.appDialog.confirm({ message: spec.message, tone: spec.tone });
}

const approved = new WeakSet();

// Capture phase: runs before any inline/Alpine handler, so nothing proceeds unasked.
document.addEventListener('submit', async (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement) || approved.has(form)) return;
    const spec = specFor(e.submitter, form);
    if (!spec) return;

    e.preventDefault();
    e.stopImmediatePropagation();
    const submitter = e.submitter;
    if (await ask(spec, form)) {
        approved.add(form);
        try { form.requestSubmit(submitter || undefined); } finally { approved.delete(form); }
    }
}, true);

document.addEventListener('click', async (e) => {
    const el = e.target.closest?.('[data-confirm], [onclick*="confirm("]');
    if (!el || approved.has(el)) return;
    // A submit button's confirmation is handled by the submit listener above.
    if (el.matches('button[type=submit], input[type=submit]') && el.form && !el.dataset.confirm && !legacyMessage(el.getAttribute('onclick'))) return;
    if (el.matches('form')) return;

    const spec = specFor(el, null);
    if (!spec) return;

    e.preventDefault();
    e.stopImmediatePropagation();
    if (await ask(spec, el.form)) {
        approved.add(el);
        try { el.click(); } finally { approved.delete(el); }
    }
}, true);
