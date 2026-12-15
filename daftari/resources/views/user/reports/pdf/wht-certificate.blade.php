@php($logoData = $embed($company->logo_path ?? null))
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
@include('documents.print.partials.report.styles')
</style>
</head>
<body>

@include('documents.print.partials.report.header', ['titleEn' => __('WITHHOLDING TAX CERTIFICATE'), 'titleAr' => 'شهادة ضريبة الاستقطاع', 'template' => $template ?? null])
@include('documents.print.partials.report.footer-banner', ['template' => $template ?? null])

@include('documents.print.partials.report.period-banner', ['period' => $period])

<table class="data-table" style="margin-top: 12px;">
    <tbody>
        <tr><td>{{ __('Certificate no.') }}</td><td><strong>{{ $reference }}</strong></td></tr>
        <tr><td>{{ __('Withheld by') }}</td><td>{{ $company->name }}@if ($company->vat_number) — {{ __('VAT') }}: {{ $company->vat_number }}@endif</td></tr>
        <tr><td>{{ __('Paid to') }}</td><td>{{ $supplier->name }}@if ($supplier->vat_number) — {{ __('VAT') }}: {{ $supplier->vat_number }}@endif @if ($supplier->country) — {{ $supplier->country }}@endif</td></tr>
    </tbody>
</table>

<p style="margin-top: 14px;">{{ __('This certifies that the tax below was withheld from payments made to the supplier named above during the period shown.') }}</p>

<table class="data-table" style="margin-top: 10px;">
    <thead>
        <tr>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Bill') }}</th>
            <th>{{ __('Category') }}</th>
            <th class="num">{{ __('Rate') }}</th>
            <th class="num">{{ __('Taxable base') }}</th>
            <th class="num">{{ __('WHT amount') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($vouchers as $v)
            <tr>
                <td>{{ $v->date->format('Y-m-d') }}</td>
                <td>{{ $v->bill?->bill_number }}</td>
                <td>{{ $v->bill?->whtRate?->name }}</td>
                <td class="num">{{ number_format((float) ($v->bill?->whtRate?->rate ?? 0), 2) }}</td>
                <td class="num">{{ number_format((float) ($v->bill?->subtotal ?? 0) - (float) ($v->bill?->discount_total ?? 0), 2) }}</td>
                <td class="num">{{ number_format((float) $v->wht_amount, 2) }}</td>
            </tr>
        @endforeach
        <tr class="total-row">
            <td colspan="5">{{ __('TOTAL WITHHELD') }}</td>
            <td class="num">{{ number_format($total, 2) }}</td>
        </tr>
    </tbody>
</table>

@include('documents.print.partials.report.footer', ['company' => $company])

</body>
</html>
