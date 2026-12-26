@component('mail::message')
# {{ __('Payment advice') }} {{ $voucher->voucher_number }}

{{ __('Dear :name,', ['name' => $payee]) }}

{{ __(':company has made the payment below to you.', ['company' => $company->name]) }}

@component('mail::table')
| | |
|:---|---:|
| {{ __('Date') }} | {{ $voucher->date->format('Y-m-d') }} |
| {{ __('Method') }} | {{ __(ucfirst(str_replace('_', ' ', (string) $voucher->method))) }} |
@if ($voucher->reference)
| {{ __('Reference') }} | {{ $voucher->reference }} |
@endif
@if ((float) $voucher->wht_amount > 0)
| {{ __('Withholding tax withheld') }} | {{ \App\Support\Money::format($voucher->wht_amount) }} |
@endif
| **{{ __('Amount paid') }}** | **{{ \App\Support\Money::format($voucher->amount) }}** |
@endcomponent

@if (! empty($bills))
**{{ __('Settles') }}**

@component('mail::table')
| {{ __('Bill') }} | {{ __('Amount') }} |
|:---|---:|
@foreach ($bills as $b)
| {{ $b['number'] }} | {{ \App\Support\Money::format($b['amount']) }} |
@endforeach
@endcomponent
@endif

{{ __('Please contact us if anything does not match your records.') }}

{{ __('Thank you.') }}<br>
{{ $company->name }}
@endcomponent
