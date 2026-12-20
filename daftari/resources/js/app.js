import './bootstrap';
import './barcode-scanner';
import './app-dialog';
import './app-flash';
import './shortcuts';
import Alpine from 'alpinejs';
import { Chart, registerables } from 'chart.js';
import TomSelect from 'tom-select';
import 'tom-select/dist/css/tom-select.css';

// Registered globally on window rather than imported per-view — every
// chart on the dashboard pages is instantiated from a plain inline
// <script> block in its Blade view (the same pattern the rest of the app
// already uses for Alpine components), not from its own JS module.
Chart.register(...registerables);
Chart.defaults.font.family = "'Cairo', ui-sans-serif, system-ui, sans-serif";
Chart.defaults.color = '#64748b';
Chart.defaults.plugins.legend.labels.usePointStyle = true;
Chart.defaults.plugins.legend.labels.boxWidth = 8;
Chart.defaults.plugins.legend.labels.boxHeight = 8;
window.Chart = Chart;

// "31 blade files app-wide use a bare <select> for account_id with no
// type-ahead library anywhere in the app" — this session's own earlier
// work (per-client/supplier/bank GL sub-accounts) has substantially
// grown the real-world size of every one of these lists. Registered
// globally on window, same reasoning as Chart above: a plain inline
// <script> on whichever Blade view has an account (or similar long)
// list calls window.initSearchableSelect(el) once per <select> it wants
// upgraded, rather than every view importing its own copy.
window.TomSelect = TomSelect;

window.initSearchableSelect = function (select, options = {}) {
    if (!select || select.tomselect) {
        return select?.tomselect;
    }

    return new TomSelect(select, {
        // The native <select>'s own first disabled/blank "Choose…"
        // option already reads correctly as TomSelect's placeholder —
        // no separate copy of that string to keep in sync.
        placeholder: select.querySelector('option[value=""]')?.textContent?.trim() || undefined,
        allowEmptyOption: true,
        maxOptions: null,
        ...options,
    });
};

// Type-to-search for every client, supplier and product picker in the app.
// A plain <select> only jumps to the first option starting with the typed
// letter, so finding "Ramy Trading" among 300 clients meant scrolling.
// Instead of editing 200 views, any select whose name is a client/supplier/
// item reference is upgraded automatically — including ones that appear
// later (rows added by JS or Alpine). Add data-searchable to opt another
// select in, or data-no-search to opt one out.
const SEARCHABLE_SELECT = [
    'select[name="client_id"]', 'select[name="supplier_id"]', 'select[name="item_id"]',
    'select[name$="[item_id]"]', 'select[name="component_item_id"]', 'select[name$="[component_item_id]"]',
    'select[data-searchable]',
].join(',');
const valueDescriptor = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');

function enhanceSearchableSelect(select) {
    if (select.tomselect || select.hasAttribute('data-no-search') || select.closest('.ts-wrapper')) {
        return;
    }
    // A handful of options is quicker to scan than to search.
    if (select.options.length < 6 && ! select.hasAttribute('data-searchable')) {
        return;
    }

    const ts = window.initSearchableSelect(select, {
        // Inside a <dialog> the page-level body would sit behind it.
        dropdownParent: select.closest('dialog') ? undefined : 'body',
    });
    if (! ts) {
        return;
    }

    // Page scripts assign select.value (and append options) directly, e.g.
    // after "New client" or when a form is pre-filled. Re-read the select so
    // what the user sees always matches what will be submitted.
    Object.defineProperty(select, 'value', {
        configurable: true,
        get() { return valueDescriptor.get.call(this); },
        set(v) { valueDescriptor.set.call(this, v); ts.sync(); },
    });

    if (select.disabled) {
        ts.disable();
    }
}

function enhanceSearchableSelectsIn(root) {
    if (root.nodeType !== 1) {
        return;
    }
    if (root.matches(SEARCHABLE_SELECT)) {
        enhanceSearchableSelect(root);
    }
    root.querySelectorAll(SEARCHABLE_SELECT).forEach(enhanceSearchableSelect);
}

function startSearchableSelects() {
    enhanceSearchableSelectsIn(document.body);

    new MutationObserver((mutations) => {
        for (const m of mutations) {
            if (m.type === 'childList') {
                m.addedNodes.forEach(enhanceSearchableSelectsIn);
            } else if (m.target.tagName === 'SELECT') {
                // Alpine sets :name / :disabled after the node is created.
                if (m.target.tomselect) {
                    m.target.disabled ? m.target.tomselect.disable() : m.target.tomselect.enable();
                } else if (m.target.matches(SEARCHABLE_SELECT)) {
                    enhanceSearchableSelect(m.target);
                }
            }
        }
    }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['name', 'disabled'] });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', startSearchableSelects);
} else {
    startSearchableSelects();
}

document.addEventListener('alpine:init', () => {
    Alpine.directive('reveal', (el) => {
        el.classList.add('reveal-init');
        const observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('reveal-in');
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: 0.12 });
        observer.observe(el);
    });

    // Subtle mouse-tilt "3D" effect for marketing cards (feature tiles, the
    // hero mockup, pricing cards): rotates the element toward the cursor on
    // a 3D perspective and lifts it slightly, resetting smoothly on leave.
    // Skipped entirely for touch input (no hover) and for users who asked
    // the OS for reduced motion.
    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const canHover = window.matchMedia('(hover: hover)').matches;

    Alpine.directive('tilt', (el, { modifiers }) => {
        if (prefersReducedMotion || !canHover) {
            return;
        }

        const maxDeg = modifiers.includes('lg') ? 10 : 6;
        el.classList.add('tilt-card');

        el.addEventListener('mousemove', (event) => {
            const rect = el.getBoundingClientRect();
            const px = (event.clientX - rect.left) / rect.width - 0.5;
            const py = (event.clientY - rect.top) / rect.height - 0.5;
            el.style.setProperty('--tilt-x', `${(-py * maxDeg).toFixed(2)}deg`);
            el.style.setProperty('--tilt-y', `${(px * maxDeg).toFixed(2)}deg`);
        });

        el.addEventListener('mouseleave', () => {
            el.style.setProperty('--tilt-x', '0deg');
            el.style.setProperty('--tilt-y', '0deg');
        });
    });

    // Minimal rich-text editor for Website CMS body fields (Admin\CmsController
    // sanitizes on save via App\Support\RichText — this is only the input side).
    // Backed by document.execCommand: deprecated in spec but still universally
    // supported for these five basic commands in every evergreen browser, and
    // reimplementing bold/italic/list toggling against the Selection API from
    // scratch isn't worth it for an admin-only editor with this narrow a
    // command set. Works on both statically-rendered instances and ones
    // injected later by admin/cms/edit.blade.php's item-repeater JS, since
    // Alpine auto-initializes x-data elements added to the DOM after boot.
    Alpine.data('richTextEditor', (initialHtml, linkPromptText) => ({
        init() {
            this.$refs.editable.innerHTML = initialHtml || '';
        },
        exec(command) {
            this.$refs.editable.focus();
            document.execCommand(command, false, null);
            this.sync();
        },
        async link() {
            // In-app dialog rather than the browser's native prompt box.
            const selection = window.getSelection();
            const saved = selection.rangeCount ? selection.getRangeAt(0).cloneRange() : null;
            const url = await window.appDialog.prompt({ message: linkPromptText, label: 'URL', tone: 'info' });
            if (url) {
                this.$refs.editable.focus();
                if (saved) {
                    selection.removeAllRanges();
                    selection.addRange(saved);
                }
                document.execCommand('createLink', false, url);
                this.sync();
            }
        },
        sync() {
            this.$refs.textarea.value = this.$refs.editable.innerHTML;
        },
    }));

    // Row-selection state for list pages that offer bulk actions (Invoices,
    // Bills, Quotations, Clients, Items) — one shared component instead of
    // re-wiring checkbox/select-all bookkeeping per page. The selected ids
    // are rendered into the surrounding <form> as hidden ids[] inputs (see
    // the x-for template each of those index views includes), so any submit
    // button inside that form — pointed at a different action via its own
    // formaction — carries the current selection.
    Alpine.data('bulkSelect', () => ({
        selected: [],
        get allChecked() {
            return this.selected.length > 0 && this.selected.length === this.$refs.rows.querySelectorAll('[data-row-id]').length;
        },
        toggleAll(checked) {
            this.selected = checked
                ? [...this.$refs.rows.querySelectorAll('[data-row-id]')].map((el) => el.dataset.rowId)
                : [];
        },
        toggleOne(id, checked) {
            id = String(id);
            if (checked) {
                if (!this.selected.includes(id)) this.selected.push(id);
            } else {
                this.selected = this.selected.filter((existing) => existing !== id);
            }
        },
    }));
});

window.Alpine = Alpine;
Alpine.start();

// Show/hide toggle for every password field in the app — applied globally
// so login, register, reset-password, settings, and admin forms all get it
// without editing each form individually.
(function () {
    const EYE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-[18px] w-[18px]"><path d="M2.5 12S6 5 12 5s9.5 7 9.5 7-3.5 7-9.5 7-9.5-7-9.5-7z"/><circle cx="12" cy="12" r="3"/></svg>';
    const EYE_OFF = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-[18px] w-[18px]"><path d="M3 3l18 18"/><path d="M10.6 5.1A9.7 9.7 0 0112 5c6 0 9.5 7 9.5 7a15.6 15.6 0 01-3.1 3.9M6.5 6.6C4 8.3 2.5 12 2.5 12s3.5 7 9.5 7a9.6 9.6 0 004.6-1.2"/><path d="M9.9 9.9a3 3 0 004.2 4.2"/></svg>';

    function wrap(input) {
        if (input.dataset.eyeWrapped || input.closest('[data-eye-wrap]')) {
            return;
        }
        input.dataset.eyeWrapped = '1';

        const wrapper = document.createElement('div');
        wrapper.className = 'relative';
        wrapper.setAttribute('data-eye-wrap', '');
        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);
        input.style.paddingInlineEnd = '2.75rem';

        const button = document.createElement('button');
        button.type = 'button';
        button.tabIndex = -1;
        button.setAttribute('aria-label', 'Toggle password visibility');
        button.className = 'absolute inset-y-0 end-0 flex items-center pe-3 text-slate-400 transition-colors hover:text-slate-600';
        button.innerHTML = EYE;
        button.addEventListener('click', () => {
            const showing = input.type === 'text';
            input.type = showing ? 'password' : 'text';
            button.innerHTML = showing ? EYE : EYE_OFF;
        });
        wrapper.appendChild(button);
    }

    function scan(root) {
        root.querySelectorAll('input[type="password"]').forEach(wrap);
    }

    document.addEventListener('DOMContentLoaded', () => scan(document));

    new MutationObserver((mutations) => {
        mutations.forEach((m) => {
            m.addedNodes.forEach((node) => {
                if (node.nodeType !== 1) return;
                if (node.matches?.('input[type="password"]')) wrap(node);
                scan(node);
            });
        });
    }).observe(document.documentElement, { childList: true, subtree: true });
})();

// Real-time validation for Saudi VAT/CR/phone fields — mirrors the
// server-side rules in App\Rules\SaudiVatNumber / SaudiCrNumber /
// SaudiPhoneNumber, but enforced as the user types (max length + format)
// instead of only after submit. Applied globally by field `name`, the same
// pattern as the password eye-icon above, so no individual form needs to
// opt in.
(function () {
    const isAr = document.documentElement.lang === 'ar';
    const t = (en, ar) => (isAr ? ar : en);

    const RULES = [
        {
            selector: 'input[name="vat_number"], input[name="party_vat_number"]',
            maxLength: 15,
            inputMode: 'numeric',
            sanitize: (v) => v.replace(/\D/g, '').slice(0, 15),
            check(digits) {
                if (digits.length === 0) return null;
                if (digits.length > 0 && digits[0] !== '3') {
                    return { valid: false, message: t('VAT number must start with 3.', 'يجب أن يبدأ الرقم الضريبي بالرقم 3.') };
                }
                if (digits.length < 15) {
                    return { pending: true, message: t(`${digits.length}/15 digits`, `${digits.length}/15 أرقام`) };
                }
                if (digits[14] !== '3') {
                    return { valid: false, message: t('VAT number must end with 3.', 'يجب أن ينتهي الرقم الضريبي بالرقم 3.') };
                }

                return { valid: true, message: t('Valid VAT number format', 'صيغة الرقم الضريبي صحيحة') };
            },
        },
        {
            selector: 'input[name="cr_number"]',
            maxLength: 10,
            inputMode: 'numeric',
            sanitize: (v) => v.replace(/\D/g, '').slice(0, 10),
            check(digits) {
                if (digits.length === 0) return null;
                if (digits.length < 10) {
                    return { pending: true, message: t(`${digits.length}/10 digits`, `${digits.length}/10 أرقام`) };
                }

                return { valid: true, message: t('Valid CR number format', 'صيغة رقم السجل التجاري صحيحة') };
            },
        },
        {
            selector: 'input[name="phone"], input[name="party_phone"], input[name="bank_phone"]',
            maxLength: 15,
            inputMode: 'tel',
            sanitize: (v) => v.replace(/[^\d+]/g, '').slice(0, 15),
            check(raw) {
                if (raw.length === 0) return null;

                let digits = raw.replace(/\D/g, '');
                if (digits.startsWith('00966')) digits = digits.slice(5);
                else if (digits.startsWith('966')) digits = digits.slice(3);
                else if (digits.startsWith('0')) digits = digits.slice(1);

                if (digits.length < 9) {
                    return { pending: true, message: t(`${digits.length}/9 digits`, `${digits.length}/9 أرقام`) };
                }
                if (!/^[1-9]\d{8}$/.test(digits)) {
                    return { valid: false, message: t('Enter a valid Saudi phone number, e.g. 05XXXXXXXX.', 'أدخل رقم هاتف سعودي صحيح، مثال: 05XXXXXXXX.') };
                }

                return { valid: true, message: t('Valid phone number', 'رقم الهاتف صحيح') };
            },
        },
    ];

    function hint(input) {
        if (input._saudiHint) return input._saudiHint;

        const p = document.createElement('p');
        p.className = 'text-xs mt-1';
        input.insertAdjacentElement('afterend', p);
        input._saudiHint = p;

        return p;
    }

    function applyState(input, result) {
        const p = hint(input);
        input.classList.remove('border-red-400', 'focus:border-red-500', 'focus:ring-red-500', 'border-emerald-400');

        if (! result) {
            p.textContent = '';
            p.className = 'text-xs mt-1';

            return;
        }

        if (result.pending) {
            p.textContent = result.message;
            p.className = 'text-xs mt-1 text-slate-400';

            return;
        }

        if (result.valid) {
            p.textContent = result.message;
            p.className = 'text-xs mt-1 text-emerald-600';
            input.classList.add('border-emerald-400');

            return;
        }

        p.textContent = result.message;
        p.className = 'text-xs mt-1 text-red-600';
        input.classList.add('border-red-400', 'focus:border-red-500', 'focus:ring-red-500');
    }

    function wire(input, rule) {
        if (input.dataset.saudiWired) return;
        input.dataset.saudiWired = '1';
        input.setAttribute('maxlength', String(rule.maxLength));
        input.setAttribute('inputmode', rule.inputMode);

        const run = () => {
            const clean = rule.sanitize(input.value);
            if (clean !== input.value) {
                input.value = clean;
            }
            applyState(input, rule.check(clean));
        };

        input.addEventListener('input', run);
        input.addEventListener('blur', run);

        if (input.value) run();
    }

    function scanAll(root) {
        RULES.forEach((rule) => {
            root.querySelectorAll(rule.selector).forEach((input) => wire(input, rule));
        });
    }

    document.addEventListener('DOMContentLoaded', () => scanAll(document));

    new MutationObserver((mutations) => {
        mutations.forEach((m) => {
            m.addedNodes.forEach((node) => {
                if (node.nodeType !== 1) return;
                RULES.forEach((rule) => {
                    if (node.matches?.(rule.selector)) wire(node, rule);
                });
                scanAll(node);
            });
        });
    }).observe(document.documentElement, { childList: true, subtree: true });
})();

// Registers the PWA service worker (public/sw.js) so the app is installable
// from the browser's "Add to Home Screen" / "Install app" prompt. The
// worker only cache-first's static build assets — it never touches page
// navigations or API calls, so this is safe to register everywhere the
// script loads (marketing site included) without any risk of showing stale
// invoice/balance data.
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}
