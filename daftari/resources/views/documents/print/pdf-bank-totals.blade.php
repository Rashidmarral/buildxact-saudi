{{-- Bank details (left) + totals (right), shared by the bilingual_classic layout. --}}
@php $ldTotalBt = (float) ($doc['line_discount_total'] ?? 0); @endphp
<table style="margin-top: {{ $sectionGap }}px;">
    <tr>
        <td style="width: 55%; vertical-align: top; font-size: 8.5pt; line-height: 1.3;">
            @if ($bankAccounts->isNotEmpty())
                @php $ba = $bankAccounts->first(); @endphp
                <div><strong>{{ $lbl('Bank Name') }}:</strong> {{ $ba->bank_name ?: $ba->name }}</div>
                @if ($ba->account_holder_name)<div><strong>{{ $lbl('Account Name') }}:</strong> {{ $ba->account_holder_name }}</div>@endif
                @if ($ba->account_number)<div><strong>{{ $lbl('Account Number') }}:</strong> {{ $ba->account_number }}</div>@endif
                @if ($ba->iban)<div><strong>{{ $lbl('IBAN') }}:</strong> {{ $ba->iban }}</div>@endif
            @endif
        </td>
        <td style="width: 45%; vertical-align: top; font-size: 8.5pt;">
            <table>
                <tr><td style="padding: 1px 0; font-weight: bold; color: #334155;">{{ $lbl('Subtotal') }}</td><td class="text-end" style="padding: 1px 0; font-weight: bold; color: #334155;">{{ \App\Support\Money::format($doc['subtotal'] + $ldTotalBt) }}</td></tr>
                @if ($ldTotalBt > 0)
                    <tr><td style="padding: 1px 0; color: #64748b;">{{ $lbl('Item discounts') }}</td><td class="text-end" style="padding: 1px 0; color: #64748b;">-{{ \App\Support\Money::format($ldTotalBt) }}</td></tr>
                @endif
                @if (($doc['discount_total'] ?? 0) > 0)
                    <tr><td style="padding: 1px 0; color: #64748b;">{{ $lbl('Discount') }}{{ ! empty($doc['discount_percent']) ? ' ('.rtrim(rtrim(number_format($doc['discount_percent'], 2), '0'), '.').'%)' : '' }}</td><td class="text-end" style="padding: 1px 0; color: #64748b;">-{{ \App\Support\Money::format($doc['discount_total']) }}</td></tr>
                @endif
                <tr><td style="padding: 1px 0; color: #64748b;">{{ $lbl('Total VAT') }}</td><td class="text-end" style="padding: 1px 0; color: #64748b;">{{ \App\Support\Money::format($doc['vat_total']) }}</td></tr>
                <tr><td style="padding: 6px 0 1px; font-weight: bold; font-size: 10.5pt; border-top: 1.5pt solid #1e293b;">{{ $lbl('Total') }}</td><td class="text-end" style="padding: 6px 0 1px; font-weight: bold; font-size: 10.5pt; border-top: 1.5pt solid #1e293b;">{{ \App\Support\Money::format($doc['total']) }}</td></tr>
                @foreach ($doc['extra_rows'] ?? [] as $row)
                    @php
                        $rowColor = match ($row['variant'] ?? null) { 'red' => '#dc2626', 'green' => '#059669', default => '#64748b' };
                        $rowWeight = ! empty($row['emphasis']) ? 'font-weight: bold;' : '';
                    @endphp
                    <tr>
                        <td style="padding: 1px 0; color: {{ $rowColor }}; {{ $rowWeight }}">
                            {{ $primary($row['label'], $row['label_ar'] ?? null) }}
                            @if ($secondary($row['label_ar'] ?? null))<div class="ar" style="font-size: 7.5pt;">{{ $row['label_ar'] }}</div>@endif
                        </td>
                        <td class="text-end" style="padding: 1px 0; color: {{ $rowColor }}; {{ $rowWeight }}">{{ \App\Support\Money::format($row['value']) }}</td>
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
</table>
