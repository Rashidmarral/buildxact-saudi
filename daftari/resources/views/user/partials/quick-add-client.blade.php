@if (auth()->user()->hasPermission('clients'))
<div x-data="quickClient()" class="mt-1">
    <button type="button" @click="open = true" class="text-xs font-medium text-brand-600 hover:underline">+ {{ __('New client') }}</button>
    <div x-show="open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @keydown.escape.window="open = false">
        <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl" @click.outside="open = false">
            <h3 class="text-base font-semibold text-slate-800">{{ __('New client') }}</h3>
            <p class="mt-1 text-xs text-slate-500">{{ __('Just the basics — you can complete the rest later from the Clients page.') }}</p>
            <div class="mt-4 space-y-3">
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Type') }}</label>
                    <select x-model="form.type" class="mt-1 w-full rounded-lg border border-slate-200">
                        <option value="company">{{ __('Company') }}</option>
                        <option value="individual">{{ __('Individual') }}</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Name') }}</label>
                    <input type="text" x-model="form.name" class="mt-1 w-full rounded-lg border border-slate-200">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('VAT number') }}</label>
                    <input type="text" x-model="form.vat_number" class="mt-1 w-full rounded-lg border border-slate-200">
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Email') }}</label>
                        <input type="email" x-model="form.email" class="mt-1 w-full rounded-lg border border-slate-200">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Phone') }}</label>
                        <input type="text" x-model="form.phone" class="mt-1 w-full rounded-lg border border-slate-200">
                    </div>
                </div>
                <p x-show="error" x-text="error" class="text-sm text-rose-600"></p>
            </div>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" @click="open = false" class="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-600">{{ __('Cancel') }}</button>
                <button type="button" @click="save()" :disabled="busy" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">{{ __('Save client') }}</button>
            </div>
        </div>
    </div>
</div>
<script>
    function quickClient() {
        return {
            open: false, busy: false, error: '',
            form: { type: 'company', name: '', vat_number: '', email: '', phone: '' },
            async save() {
                this.busy = true; this.error = '';
                try {
                    const res = await fetch(@json(route('app.clients.quick')), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || @json(csrf_token()) },
                        body: JSON.stringify(this.form),
                    });
                    const json = await res.json();
                    if (! res.ok) {
                        this.error = json.message || Object.values(json.errors || {}).flat()[0] || @json(__('Could not save the client.'));
                        return;
                    }
                    const select = document.getElementById('pv-client');
                    const opt = document.createElement('option');
                    opt.value = json.id; opt.textContent = json.name;
                    opt.dataset.termsDays = json.terms_days ?? '';
                    opt.dataset.vatRegistered = json.vat_registered ? '1' : '0';
                    opt.dataset.defaultVat = '';
                    select.appendChild(opt);
                    select.value = String(json.id);
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                    this.form = { type: 'company', name: '', vat_number: '', email: '', phone: '' };
                    this.open = false;
                } catch (e) {
                    this.error = @json(__('Could not save the client.'));
                } finally { this.busy = false; }
            },
        };
    }
</script>
@endif
