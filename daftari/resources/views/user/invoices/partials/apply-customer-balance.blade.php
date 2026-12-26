@if (($customerCredits ?? collect())->isNotEmpty())
    <div id="apply-customer-balance-panel" class="mt-6 rounded-lg border border-slate-100 p-4">
        <h4 class="text-sm font-semibold text-slate-800">{{ __('Apply customer balance') }}</h4>
        <p class="text-xs text-slate-400 mt-1 mb-3">{{ __('Credits on :client\'s account from manual journal entries — for example a prepayment booked before this invoice was issued. Applying one marks this invoice as paid by it without posting a second ledger entry: the credit is already on the customer\'s account, so it nets against this invoice there. A credit that came from a receipt voucher deposit is applied under "Customer deposits" instead.', ['client' => $invoice->client->name]) }}</p>

        <form method="POST" action="{{ route('app.invoices.apply-customer-balance', $invoice) }}">
            @csrf
            <div class="overflow-x-auto border border-slate-100 rounded-lg">
                <table class="w-full text-sm" id="apply-customer-balance-table">
                    <thead>
                        <tr class="text-left text-slate-500 border-b border-slate-100 bg-slate-50">
                            <th class="px-3 py-2 w-8"></th>
                            <th class="px-3 py-2 font-medium">{{ __('Date') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('Journal entry') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('Description') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Credit') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Already applied') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Remaining') }}</th>
                            <th class="px-3 py-2 font-medium text-end w-36">{{ __('Apply amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($customerCredits as $row)
                            @php $suggest = min($row->remaining, $invoice->balanceDue()); @endphp
                            <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                                <td class="px-3 py-2">
                                    <input type="checkbox" class="apply-customer-balance-checkbox" data-amount-input="apply-customer-balance-amount-{{ $row->line->id }}" data-remaining="{{ number_format($suggest, 2, '.', '') }}">
                                </td>
                                <td class="px-3 py-2 text-slate-600">{{ $row->entry->entry_date->format('Y-m-d') }}</td>
                                <td class="px-3 py-2 font-medium text-slate-900">
                                    <a href="{{ route('app.journals.show', $row->entry) }}" class="text-brand-700 hover:underline">{{ $row->entry->entry_number }}</a>
                                </td>
                                <td class="px-3 py-2 text-slate-600">{{ $row->entry->description }}</td>
                                <td class="px-3 py-2 text-end">{{ \App\Support\Money::format($row->line->credit) }}</td>
                                <td class="px-3 py-2 text-end text-slate-400">{{ $row->applied > 0.004 ? \App\Support\Money::format($row->applied) : '—' }}</td>
                                <td class="px-3 py-2 text-end font-semibold text-slate-900">{{ \App\Support\Money::format($row->remaining) }}</td>
                                <td class="px-3 py-2">
                                    <input type="number" step="0.01" min="0.01" max="{{ $row->remaining }}"
                                        id="apply-customer-balance-amount-{{ $row->line->id }}" name="journal_lines[{{ $row->line->id }}][amount]"
                                        value="{{ number_format($suggest, 2, '.', '') }}" disabled
                                        class="apply-customer-balance-amount w-32 rounded-lg border border-slate-200 text-end text-sm focus:border-brand-500 focus:ring-brand-500 disabled:bg-slate-50 disabled:text-slate-400">
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 bg-slate-50 border border-slate-100 rounded-lg px-4 py-3 text-sm">
                <span class="text-slate-600">{{ __('Balance due on this invoice') }}: <span class="font-semibold text-slate-900">{{ \App\Support\Money::format($invoice->balanceDue()) }}</span></span>
                <span class="text-slate-600">{{ __('Total selected') }}: <span id="apply-customer-balance-selected" class="font-semibold text-slate-900">{{ \App\Support\Money::format(0) }}</span></span>
                <span class="text-slate-600">{{ __('Left to pay') }}: <span id="apply-customer-balance-left" class="font-semibold text-slate-900">{{ \App\Support\Money::format($invoice->balanceDue()) }}</span></span>
            </div>

            @error('journal_lines')<p class="text-xs text-red-600 mt-2">{{ $message }}</p>@enderror

            <button type="submit" class="mt-4 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply selected credit(s)') }}</button>
        </form>
    </div>

    <script>
    (function () {
        const table = document.getElementById('apply-customer-balance-table');
        const balanceDue = {{ (float) $invoice->balanceDue() }};
        const currencySymbol = '{{ \App\Support\Money::symbol() }}';

        function fmt(n) {
            return currencySymbol + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function recalc() {
            let total = 0;
            table.querySelectorAll('.apply-customer-balance-checkbox:checked').forEach((cb) => {
                total += parseFloat(document.getElementById(cb.dataset.amountInput).value) || 0;
            });
            document.getElementById('apply-customer-balance-selected').textContent = fmt(total);
            document.getElementById('apply-customer-balance-left').textContent = fmt(Math.max(balanceDue - total, 0));
        }

        table.querySelectorAll('.apply-customer-balance-checkbox').forEach((checkbox) => {
            checkbox.addEventListener('change', () => {
                const input = document.getElementById(checkbox.dataset.amountInput);
                input.disabled = ! checkbox.checked;
                if (checkbox.checked && (! input.value || parseFloat(input.value) <= 0)) {
                    input.value = checkbox.dataset.remaining;
                }
                recalc();
            });
        });

        table.querySelectorAll('.apply-customer-balance-amount').forEach((input) => input.addEventListener('input', recalc));
    })();
    </script>
@endif
