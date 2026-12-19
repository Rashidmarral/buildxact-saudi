@php
    $salesLabels = [
        'standard' => __('Standard-rated sales (15%)'),
        'healthcare_education' => __('Private healthcare / education to citizens'),
        'zero_domestic' => __('Zero-rated domestic sales'),
        'exports' => __('Exports'),
        'exempt' => __('Exempt sales'),
    ];
    $purchaseLabels = [
        'standard' => __('Standard-rated domestic purchases'),
        'imports_customs' => __('Imports subject to VAT paid at customs'),
        'imports_reverse_charge' => __('Imports subject to reverse charge'),
        'zero_rated' => __('Zero-rated purchases'),
        'exempt' => __('Exempt purchases'),
    ];
    $sections = [
        [__('VAT on sales'), $salesLabels, $boxes['sales'] ?? []],
        [__('VAT on purchases'), $purchaseLabels, $boxes['purchases'] ?? []],
    ];
@endphp
<div class="bg-white rounded-xl border border-slate-100 p-5 mb-6">
    <p class="text-sm font-semibold text-slate-900">{{ __('VAT return boxes') }}</p>
    <p class="mt-1 text-xs text-slate-400">{{ __('Amounts exclude VAT. Adjustments are credit and debit notes issued in the period.') }}</p>
    @foreach ($sections as [$title, $labels, $rows])
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="text-xs uppercase text-slate-400 text-left">
                        <th class="py-2 pr-4">{{ $title }}</th>
                        <th class="py-2 px-3 text-right">{{ __('Amount') }}</th>
                        <th class="py-2 px-3 text-right">{{ __('Adjustments') }}</th>
                        <th class="py-2 px-3 text-right">{{ __('VAT') }}</th>
                        <th class="py-2 pl-3 text-right">{{ __('VAT adjustments') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($labels as $key => $label)
                        @php($row = $rows[$key] ?? ['amount' => 0, 'adjustment' => 0, 'vat' => 0, 'vat_adjustment' => 0])
                        <tr>
                            <td class="py-2 pr-4 text-slate-700">{{ $label }}</td>
                            <td class="py-2 px-3 text-right">{{ \App\Support\Money::format($row['amount']) }}</td>
                            <td class="py-2 px-3 text-right">{{ \App\Support\Money::format($row['adjustment']) }}</td>
                            <td class="py-2 px-3 text-right">{{ \App\Support\Money::format($row['vat']) }}</td>
                            <td class="py-2 pl-3 text-right">{{ \App\Support\Money::format($row['vat_adjustment']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach
    @isset($boxes['totals'])
        <p class="mt-3 text-xs text-slate-500">
            {{ __('Import VAT at customs') }}: {{ \App\Support\Money::format($boxes['totals']['import_vat']) }} ·
            {{ __('Reverse-charge VAT') }}: {{ \App\Support\Money::format($boxes['totals']['reverse_charge_vat']) }} ·
            {{ __('Credit notes VAT') }}: {{ \App\Support\Money::format($boxes['totals']['credit_note_vat']) }} ·
            {{ __('Debit notes VAT') }}: {{ \App\Support\Money::format($boxes['totals']['debit_note_vat']) }}
        </p>
    @endisset
</div>
